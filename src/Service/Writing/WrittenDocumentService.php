<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\Document;
use App\Entity\DocumentDraft;
use App\Entity\DocumentOutline;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Entity\WrittenRevision;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentDraftRepository;
use App\Repository\DocumentRepository;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\WrittenRevisionRepository;
use App\Service\ActivityLogger;
use App\Service\DocumentCreationService;
use App\Service\DocumentReviewNotifier;
use App\Service\DocumentVersioning;
use App\Service\Form\FormLayoutResolver;
use App\Service\TrashService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * The life of a document written in the application: started in a folder as a draft (blank or from an outline), saved as it is written,
 * and published as a revision like any other — pending when the folder requires review, with the usual screens and e-mails — whose
 * file is the PDF and whose text stays frozen in a WrittenRevision. Editing it again starts a draft from the version in force.
 *
 * Who may do each thing is the caller's to check: WrittenDocumentAccess.
 */
final class WrittenDocumentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentRepository $documents,
        private readonly DocumentDraftRepository $drafts,
        private readonly WrittenRevisionRepository $writtenRevisions,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly WrittenContent $content,
        private readonly WrittenImages $images,
        private readonly WrittenPdfBuilder $pdf,
        private readonly FormLayoutResolver $layouts,
        private readonly DocumentCreationService $creation,
        private readonly DocumentVersioning $versioning,
        private readonly DocumentReviewNotifier $notifier,
        private readonly TrashService $trash,
        private readonly ActivityLogger $logger,
        private readonly ClockInterface $clock,
    ) {}

    /** A new document of $folder, without any revision until it is published. The outline is copied: nothing links the two afterwards. */
    public function create(Folder $folder, string $name, ?string $code, ?DocumentOutline $outline, ?SpecificProfile $profile, ?ListItem $listItem, Teacher $by): DocumentDraft
    {
        $document = new Document($folder, mb_substr(trim($name), 0, 255));
        $document->setUploadProfile($profile, $listItem);
        $document->setPosition($this->documents->nextPositionInFolder($folder));
        $this->em->persist($document);

        $draft = new DocumentDraft($document, $this->content->clean($outline?->getContent() ?? ''), $code, $by);
        $this->em->persist($draft);
        $this->em->flush();
        $this->logger->record('document.write_start', ['folder' => $folder->getName(), 'document' => $document->getName()], $folder->getEducationalCentre());

        return $draft;
    }

    /**
     * The revisions editing $document may start from, the preferred one first: the latest when it was rejected or sent back — whoever
     * corrects it does not lose their work —, then the one in force.
     *
     * @return list<DocumentRevision>
     */
    public static function startingPoints(Document $document): array
    {
        return array_values(array_filter([$document->getReturnedRevision(), $document->getActiveRevision()]));
    }

    /**
     * What editing $document starts from: the first of startingPoints() written in the application. Null when there is none: an uploaded
     * file is not edited here.
     */
    public function source(Document $document): ?WrittenRevision
    {
        foreach (self::startingPoints($document) as $revision) {
            $written = $this->writtenRevisions->findByRevision($revision);
            if ($written !== null) {
                return $written;
            }
        }

        return null;
    }

    /** The text in force, when $draft was started from another version and can start again from it; null otherwise. */
    public function inForceInstead(DocumentDraft $draft): ?WrittenRevision
    {
        $active = $draft->getDocument()->getActiveRevision();

        return $active === null || $draft->getSource() === null || $draft->getSource() === $active ? null : $this->writtenRevisions->findByRevision($active);
    }

    /**
     * Starts $draft again from the version in force: what was written, and the text of the version sent back, are left aside.
     *
     * @throws WritingException `not_written`
     */
    public function restartFromInForce(DocumentDraft $draft, Teacher $by): void
    {
        $draft->restart($this->inForceInstead($draft) ?? throw new WritingException('not_written'), $by);
        $this->em->flush();
        $this->images->prune($draft->getDocument());
    }

    /**
     * The draft to edit $document with: the one there is, or a new one from source().
     *
     * @throws WritingException `not_written`, `pending_revision` (what is waiting for approval has to be decided first)
     */
    public function startEdit(Document $document, Teacher $by): DocumentDraft
    {
        $draft = $this->drafts->findByDocument($document);
        if ($draft !== null) {
            return $draft;
        }
        if ($document->isPendingApproval()) {
            throw new WritingException('pending_revision');
        }
        $source = $this->source($document) ?? throw new WritingException('not_written');

        $draft = new DocumentDraft($document, $source->getContent(), $source->getCode(), $by, $source->getRevision());
        $this->em->persist($draft);
        $this->em->flush();

        return $draft;
    }

    /**
     * Saves what is written, when $baseVersion is the version the page started from.
     *
     * @param ?string $name the document's new name; only while it has never been published (then it is renamed in the tree)
     *
     * @throws WritingException `stale` when somebody saved in between, `too_long`
     */
    public function save(DocumentDraft $draft, string $html, ?string $code, ?string $name, int $baseVersion, Teacher $by): void
    {
        if ($baseVersion !== $draft->getVersion()) {
            throw new WritingException('stale');
        }
        $document = $draft->getDocument();
        $draft->save($this->content->clean($html, $this->images->idsOf($document)), $code, $by);
        $name = mb_substr(trim((string) $name), 0, 255);
        if ($name !== '' && $document->getRevisions()->isEmpty()) {
            $document->setName($name);
        }
        $this->em->flush();
    }

    /** The draft as the PDF it will give, with the «draft» watermark. */
    public function preview(DocumentDraft $draft, Teacher $by): string
    {
        $document = $draft->getDocument();

        return $this->build($document, $draft->getContent(), $draft->getCode(), $this->nextVersion($document), $this->clock->now(), null, true, FormLayoutResolver::people($by), true);
    }

    /**
     * Turns the draft into the next revision of its document and deletes it.
     *
     * @param ?int $version the number of the revision, for whoever may choose it (already checked); by default, the next one
     * @param ?ProfileAssignmentRow $checker the profile that has to confirm it before it goes on (RevisionCheckers::chosen()); null for nobody
     *
     * @throws WritingException `stale`, `empty`, `folder` (it no longer takes written documents), `pending_revision`
     */
    public function publish(DocumentDraft $draft, int $baseVersion, ?string $description, Teacher $by, ?int $version = null, ?ProfileAssignmentRow $checker = null): DocumentRevision
    {
        $document = $draft->getDocument();
        $folder   = $document->getFolder();
        $centre   = $folder->getEducationalCentre();
        if ($baseVersion !== $draft->getVersion()) {
            throw new WritingException('stale');
        }
        if (WrittenContent::isEmpty($draft->getContent())) {
            throw new WritingException('empty');
        }
        if (!WrittenDocumentAccess::isOfferedIn($folder)) {
            throw new WritingException('folder');
        }
        if ($document->isPendingApproval()) {
            throw new WritingException('pending_revision');
        }

        $version ??= $this->nextVersion($document);
        $pdf      = $this->build($document, $draft->getContent(), $draft->getCode(), $version, $this->clock->now(), null, $checker !== null || $folder->requiresReview(), FormLayoutResolver::people($by));
        $revision = $this->creation->addRevision($document, $this->creation->storeFile($pdf, 'application/pdf', $document->getName() . '.pdf'), $by, $description, $checker !== null, $version);
        if ($checker !== null) {
            $this->em->persist(new DocumentRevisionCheck($revision, $checker->profile, $checker->listItem));
        }
        $this->em->persist(new WrittenRevision($revision, $draft->getContent(), $draft->getCode()));
        $this->em->remove($draft);
        $this->em->flush();
        $this->images->prune($document);

        $this->logger->record('document.write_publish', ['folder' => $folder->getName(), 'document' => $document->getName(), 'version' => $version], $centre);
        if ($revision->isPendingReview()) {
            $this->notifier->notifyReviewers($revision);
        }

        return $revision;
    }

    /**
     * Gives the draft up. A document that was never published goes to the trash with it, where it can be got back; one that was stays as
     * it is, and what was written since is lost.
     */
    public function discard(DocumentDraft $draft, Teacher $by): void
    {
        $document = $draft->getDocument();
        if ($document->getRevisions()->isEmpty()) {
            $this->trash->trashDocument($document, $by);
        } else {
            $this->em->remove($draft);
            $this->em->flush();
            $this->images->prune($document);
        }
        $this->logger->record('document.write_discard', ['folder' => $document->getFolder()->getName(), 'document' => $document->getName()], $document->getFolder()->getEducationalCentre());
    }

    /**
     * Makes the PDF of a revision again, now that somebody has checked or approved it. Does nothing for a rejected one, nor for a
     * revision that was not written in the application. The caller flushes.
     */
    public function refreshPdf(DocumentRevision $revision): void
    {
        $written = $this->writtenRevisions->findByRevision($revision);
        if ($written === null || $revision->isRejected()) {
            return;
        }
        $document = $revision->getDocument();
        $pdf      = $this->build($document, $written->getContent(), $written->getCode(), $revision->getVersion(), $revision->getRevisedAt(), $revision->getApprovedAt(), $revision->isPendingReview(), FormLayoutResolver::peopleOf($revision, $this->checks->findByRevision($revision)));
        $revision->replaceFile($this->creation->storeFile($pdf, 'application/pdf', $document->getName() . '.pdf'));
    }

    /** The first one is the lowest the centre allows, as in an upload. */
    public function nextVersion(Document $document): int
    {
        return $document->getRevisions()->isEmpty() ? $this->versioning->minimum($document->getFolder()->getEducationalCentre()) : $document->getNextVersion();
    }

    /** @param array<string, string> $people */
    private function build(Document $document, string $html, ?string $code, int $version, \DateTimeImmutable $revisedAt, ?\DateTimeImmutable $approvedAt, bool $pending, array $people, bool $draft = false): string
    {
        $centre = $document->getFolder()->getEducationalCentre();

        return $this->pdf->build(
            $centre,
            $document->getName(),
            $code,
            $html,
            $this->images->contentsFor($document, $html),
            $this->layouts->values($centre, $document->getName(), $code, $version, $revisedAt, $approvedAt, $pending, $people),
            $draft,
        );
    }
}
