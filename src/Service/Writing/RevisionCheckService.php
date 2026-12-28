<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\DocumentReviewNotificationKind;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentRevisionCheckRepository;
use App\Service\ActivityLogger;
use App\Service\DocumentReviewNotifier;
use App\Service\DocumentReviewOutcomeNotifier;
use App\Service\DocumentTreeAccessChecker;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * «Revisado por»: the one way in for everything that happens to a DocumentRevisionCheck — confirming, sending back, and changing or
 * taking away the profile that is asked (RevisionCheckers says who holds it). Until it is settled the folder's reviewers cannot decide
 * (DocumentRevisionReviewer refuses); then the revision goes on as if it had just been sent. Of two people answering at once the first
 * counts and the other gets `check_settled`. Permission checks are the caller's: canDecide() and canChange().
 */
final class RevisionCheckService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly RevisionCheckers $checkers,
        private readonly DocumentTreeAccessChecker $access,
        private readonly WrittenDocumentService $written,
        private readonly DocumentReviewNotifier $notifier,
        private readonly DocumentReviewOutcomeNotifier $outcomeNotifier,
        private readonly ActivityLogger $logger,
        private readonly ClockInterface $clock,
    ) {}

    /** Whether it is $teacher's to confirm or send back: it still waits, and they are one of the people of its profile. */
    public function canDecide(Teacher $teacher, DocumentRevisionCheck $check): bool
    {
        return $check->isOpen() && $this->checkers->includes($check, $teacher);
    }

    /**
     * Whether $teacher may change or take away the profile: whoever may manage the document, or who sent the revision while they may still
     * upload. One of the people asked does not take it away just for sharing the document's profile: they confirm it or send it back.
     */
    public function canChange(Teacher $teacher, DocumentRevisionCheck $check): bool
    {
        $revision = $check->getRevision();
        $document = $revision->getDocument();
        if ($this->canDecide($teacher, $check)) {
            return $this->access->canManageFolder($teacher, $document->getFolder());
        }

        return $this->access->canManageDocumentAsUploader($teacher, $document)
            || ($revision->getUploadedBy()->getId()->equals($teacher->getId()) && $this->access->canUploadToFolder($teacher, $document->getFolder()));
    }

    /**
     * $by says it is right: on to the folder's approval, or into force when it asks for none.
     *
     * @throws WritingException `check_settled`
     */
    public function confirm(DocumentRevisionCheck $check, Teacher $by): void
    {
        $revision = $check->getRevision();
        $this->settle($check, fn (): bool => $this->checks->claim($check, $by), function () use ($check, $by, $revision): void {
            $check->settle($by, $this->clock->now());
            $this->goOn($revision);
        });
        $this->log('document.check_confirm', $revision);
        $this->notifyNext($revision);
        if ($revision->isApproved()) {
            $this->outcomeNotifier->notifyOutcome($revision, DocumentReviewNotificationKind::Approved);
        }
    }

    /**
     * $by sends it back, saying why: the revision is rejected, as if the folder's reviewers had done it.
     *
     * @throws WritingException `check_settled`
     */
    public function sendBack(DocumentRevisionCheck $check, Teacher $by, string $reason): void
    {
        $revision = $check->getRevision();
        $this->settle($check, fn (): bool => $this->checks->claim($check, $by), function () use ($check, $by, $revision, $reason): void {
            $check->settle($by, null);
            $revision->reject($by, $reason);
            $this->em->flush();
        });
        $this->log('document.check_return', $revision);
        $this->outcomeNotifier->notifyOutcome($revision, DocumentReviewNotificationKind::Rejected);
    }

    /**
     * Asks another profile, or — with null — nobody: then the revision goes on without it.
     *
     * @throws WritingException `check_settled`
     */
    public function change(DocumentRevisionCheck $check, ?ProfileAssignmentRow $row): void
    {
        $revision = $check->getRevision();
        if ($row !== null && $row->key() === RevisionCheckers::keyOf($check)) {
            return;
        }
        if ($row !== null) {
            $this->settle($check, fn (): bool => $this->checks->redirect($check, $row->profile, $row->listItem), function () use ($check, $row): void {
                $check->ask($row->profile, $row->listItem);
                $this->em->flush();
            });
        } else {
            $this->settle($check, fn (): bool => $this->checks->withdraw($check), function () use ($check, $revision): void {
                $this->em->detach($check);
                $this->goOn($revision);
            });
        }
        $this->log('document.check_change', $revision);
        $this->notifyNext($revision);
    }

    /**
     * Does $then only if $claim gets the check, which it does for one person at a time: in the same transaction, so that whoever comes
     * second finds everything done.
     *
     * @param \Closure(): bool $claim
     * @param \Closure(): void $then
     *
     * @throws WritingException `check_settled`
     */
    private function settle(DocumentRevisionCheck $check, \Closure $claim, \Closure $then): void
    {
        if (!$check->isOpen()) {
            throw new WritingException('check_settled');
        }
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            if (!$claim()) {
                throw new WritingException('check_settled');
            }
            $then();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            // SQLite does not always wait for the other one to finish: it gives up, which here means the same.
            throw $e instanceof RetryableException ? new WritingException('check_settled') : $e;
        }
    }

    /** Tells whoever has the turn now, when it still waits for somebody. */
    private function notifyNext(DocumentRevision $revision): void
    {
        if ($revision->isPendingReview()) {
            $this->notifier->notifyReviewers($revision);
        }
    }

    private function goOn(DocumentRevision $revision): void
    {
        $document = $revision->getDocument();
        if (!$document->getFolder()->requiresReview()) {
            $revision->release();
            $document->setActiveRevision($revision);
        }
        // The names and dates of the header and footer have changed. In the same flush that puts it in force: the integrity chain seals
        // the file it finds then (RevisionSealListener), and replacing it afterwards would look like tampering.
        $this->written->refreshPdf($revision);
        $this->em->flush();
    }

    private function log(string $action, DocumentRevision $revision): void
    {
        $document = $revision->getDocument();
        $folder   = $document->getFolder();
        $this->logger->record($action, ['folder' => $folder->getName(), 'document' => $document->getName(), 'version' => $revision->getVersion()], $folder->getEducationalCentre());
    }
}
