<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\DocumentReviewNotificationKind;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Repository\TeacherRepository;
use App\Service\ActivityLogger;
use App\Service\DocumentReviewNotifier;
use App\Service\DocumentReviewOutcomeNotifier;
use App\Service\DocumentTreeAccessChecker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * «Revisado por»: the one way in for everything that happens to a DocumentRevisionCheck — who can be asked, confirming, sending back, and
 * changing or taking away the person. Until it is settled the folder's reviewers cannot decide (DocumentRevisionReviewer refuses);
 * then the revision goes on as if it had just been sent. Permission checks are the caller's: canDecide() and canChange().
 */
final class RevisionCheckService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TeacherRepository $teachers,
        private readonly DocumentTreeAccessChecker $access,
        private readonly WrittenDocumentService $written,
        private readonly DocumentReviewNotifier $notifier,
        private readonly DocumentReviewOutcomeNotifier $outcomeNotifier,
        private readonly ActivityLogger $logger,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * Who can be asked to look at something in $folder: the active teachers of the centre's current course who can get to the folder,
     * except $sender.
     *
     * @return list<Teacher>
     */
    public function candidates(Folder $folder, Teacher $sender): array
    {
        $year = $folder->getEducationalCentre()->getActiveAcademicYear();
        if ($year === null) {
            return [];
        }

        return array_values(array_filter(
            $this->teachers->findByAcademicYearOrderedByName($year),
            fn (Teacher $t): bool => $t->isActive() && !$t->getId()->equals($sender->getId()) && $this->access->canReachFolder($t, $folder),
        ));
    }

    /**
     * The candidate with $id, or null when none was chosen.
     *
     * @throws WritingException `checker` when that person cannot be asked
     */
    public function candidate(string $id, Folder $folder, Teacher $sender): ?Teacher
    {
        if ($id === '') {
            return null;
        }

        return array_find($this->candidates($folder, $sender), static fn (Teacher $t): bool => $t->getId()->toRfc4122() === $id)
            ?? throw new WritingException('checker');
    }

    /** Whether it is $teacher's to confirm or send back: they were asked, nobody has settled it, and they can still get to the folder. */
    public function canDecide(Teacher $teacher, DocumentRevisionCheck $check): bool
    {
        return $check->isOpen()
            && $check->getTeacher()->getId()->equals($teacher->getId())
            && $this->access->canReachFolder($teacher, $check->getRevision()->getDocument()->getFolder());
    }

    /**
     * Whether $teacher may change or take away the person: whoever may manage the document, or who sent the revision while they may still upload. The person
     * asked does not take themselves away just for sharing the document's profile: they confirm it or send it back.
     */
    public function canChange(Teacher $teacher, DocumentRevisionCheck $check): bool
    {
        $revision = $check->getRevision();
        $document = $revision->getDocument();
        if ($check->getTeacher()->getId()->equals($teacher->getId())) {
            return $this->access->canManageFolder($teacher, $document->getFolder());
        }

        return $this->access->canManageDocumentAsUploader($teacher, $document)
            || ($revision->getUploadedBy()->getId()->equals($teacher->getId()) && $this->access->canUploadToFolder($teacher, $document->getFolder()));
    }

    /** The person says it is right: on to the folder's approval, or into force when it asks for none. */
    public function confirm(DocumentRevisionCheck $check): void
    {
        $this->requireOpen($check);
        $check->confirm($this->clock->now());
        $this->goOn($check->getRevision());
        $this->log('document.check_confirm', $check->getRevision());
        if ($check->getRevision()->isApproved()) {
            $this->outcomeNotifier->notifyOutcome($check->getRevision(), DocumentReviewNotificationKind::Approved);
        }
    }

    /** The person sends it back, saying why: the revision is rejected, as if the folder's reviewers had done it. */
    public function sendBack(DocumentRevisionCheck $check, string $reason): void
    {
        $this->requireOpen($check);
        $revision = $check->getRevision();
        $revision->reject($check->getTeacher(), $reason);
        $this->em->flush();
        $this->log('document.check_return', $revision);
        $this->outcomeNotifier->notifyOutcome($revision, DocumentReviewNotificationKind::Rejected);
    }

    /** Asks somebody else, or — with null — nobody: then the revision goes on without it. */
    public function change(DocumentRevisionCheck $check, ?Teacher $teacher): void
    {
        $this->requireOpen($check);
        $revision = $check->getRevision();
        if ($teacher !== null) {
            if ($teacher->getId()->equals($check->getTeacher()->getId())) {
                return;
            }
            $check->setTeacher($teacher);
            $this->em->flush();
            $this->notifier->notifyReviewers($revision);
        } else {
            $this->em->remove($check);
            $this->em->flush();
            $this->goOn($revision);
        }
        $this->log('document.check_change', $revision);
    }

    private function goOn(DocumentRevision $revision): void
    {
        $document = $revision->getDocument();
        $waits    = $document->getFolder()->requiresReview();
        if (!$waits) {
            $revision->release();
            $document->setActiveRevision($revision);
        }
        // The names and dates of the header and footer have changed. In the same flush that puts it in force: the integrity chain seals
        // the file it finds then (RevisionSealListener), and replacing it afterwards would look like tampering.
        $this->written->refreshPdf($revision);
        $this->em->flush();
        if ($waits) {
            $this->notifier->notifyReviewers($revision);
        }
    }

    /** @throws WritingException `check_settled` */
    private function requireOpen(DocumentRevisionCheck $check): void
    {
        if (!$check->isOpen()) {
            throw new WritingException('check_settled');
        }
    }

    private function log(string $action, DocumentRevision $revision): void
    {
        $document = $revision->getDocument();
        $folder   = $document->getFolder();
        $this->logger->record($action, ['folder' => $folder->getName(), 'document' => $document->getName(), 'version' => $revision->getVersion()], $folder->getEducationalCentre());
    }
}
