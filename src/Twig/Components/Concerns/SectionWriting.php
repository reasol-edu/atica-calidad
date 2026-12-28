<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\Document;
use App\Entity\DocumentDraft;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\Folder;
use App\Entity\FormModel;
use App\Service\Writing\WrittenDocumentService;

/**
 * The documents written in the application, in the folders' listings: which ones are only a draft (shown to nobody but whoever may edit
 * them), which can be edited here, and whether the folder offers writing one. The writing itself has its own pages
 * (WrittenDocumentController).
 */
trait SectionWriting
{
    /** Never published: only a draft. */
    public const string WRITING_UNPUBLISHED = 'unpublished';

    /** In force, with changes not published yet. */
    public const string WRITING_CHANGED = 'changed';

    /** Written here, without a draft now: «Editar» starts one. */
    public const string WRITING_EDITABLE = 'editable';

    /** @var array<string, ?DocumentDraft> document id => its draft, for the documents listed in this render */
    private array $draftByDocument = [];

    /** @var array<string, true> ids of the revisions written here, among those of the documents listed in this render */
    private array $writtenRevisionIds = [];

    /** @var array<string, DocumentRevisionCheck> revision id => who checks it («Revisado por»), for the documents listed in this render */
    private array $checkByRevision = [];

    /** Who checks $revision, or checked it; null when nobody was asked. */
    public function getRevisionCheck(DocumentRevision $revision): ?DocumentRevisionCheck
    {
        $this->loadWriting([$revision->getDocument()]);

        return $this->checkByRevision[$revision->getId()->toRfc4122()] ?? null;
    }

    /** The check somebody still has to make in $document; null when there is none. */
    public function getOpenCheck(Document $document): ?DocumentRevisionCheck
    {
        foreach ($document->getRevisions() as $revision) {
            $check = $this->getRevisionCheck($revision);
            if ($check?->isOpen() === true) {
                return $check;
            }
        }

        return null;
    }

    public function canChangeChecker(DocumentRevisionCheck $check): bool
    {
        return $this->checking->canChange($this->teacher(), $check);
    }

    public function canWriteInFolder(Folder $folder): bool
    {
        return $this->writing->canCreateIn($this->teacher(), $folder);
    }

    /** What the teacher may do with it here, one of the WRITING_* states; null when it is not a written document or not theirs to edit. */
    public function getWritingState(Document $document): ?string
    {
        $draft = $this->draftOf($document);
        if (!$this->writing->canEdit($this->teacher(), $document, $draft)) {
            return null;
        }
        if ($draft !== null) {
            return $document->getRevisions()->isEmpty() ? self::WRITING_UNPUBLISHED : self::WRITING_CHANGED;
        }

        return !$document->isPendingApproval()
            && array_any(WrittenDocumentService::startingPoints($document), fn (DocumentRevision $r): bool => isset($this->writtenRevisionIds[$r->getId()->toRfc4122()]))
            ? self::WRITING_EDITABLE
            : null;
    }

    /** Whether a file cannot be uploaded as a new revision now: somebody is writing it (FolderController::uploadRevision() refuses it too). */
    public function isBeingWritten(Document $document): bool
    {
        return $this->draftOf($document) !== null;
    }

    /** The model that $document is, which is changed in its own editor and not with a file. */
    public function modelOf(Document $document): ?FormModel
    {
        return $this->modelUse->modelOf($document);
    }

    /**
     * $documents without the drafts of other people, reading the drafts of all of them at once.
     *
     * @param list<Document> $documents
     *
     * @return list<Document>
     */
    private function withoutOthersDrafts(array $documents): array
    {
        $this->loadWriting($documents);
        $teacher = $this->teacher();

        return array_values(array_filter($documents, fn (Document $d): bool => $this->writing->canSeeInFolder($teacher, $d, $this->draftOf($d))));
    }

    /** A document being written stays where it can be published. */
    private function canHoldDraftOf(Document $document, Folder $destination): bool
    {
        return $this->draftOf($document) === null || $this->writing::isOfferedIn($destination);
    }

    private function draftOf(Document $document): ?DocumentDraft
    {
        $id = $document->getId()->toRfc4122();
        if (!\array_key_exists($id, $this->draftByDocument)) {
            $this->loadWriting([$document]);
        }

        return $this->draftByDocument[$id] ?? null;
    }

    /** @param list<Document> $documents */
    private function loadWriting(array $documents): void
    {
        $documents = array_values(array_filter($documents, fn (Document $d): bool => !\array_key_exists($d->getId()->toRfc4122(), $this->draftByDocument)));
        if ($documents === []) {
            return;
        }
        $drafts = $this->drafts->findByDocuments($documents);
        foreach ($documents as $document) {
            $id                         = $document->getId()->toRfc4122();
            $this->draftByDocument[$id] = $drafts[$id] ?? null;
        }
        $this->writtenRevisionIds += $this->writtenRevisions->revisionIdsOf($documents);
        $this->checkByRevision += $this->checks->findByDocuments($documents);
    }
}
