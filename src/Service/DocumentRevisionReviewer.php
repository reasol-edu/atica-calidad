<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\DocumentReviewNotificationKind;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Repository\DocumentRevisionCheckRepository;
use App\Service\Form\FormApprovalChain;
use App\Service\Form\FormModelService;
use App\Service\Form\FormModelUse;
use App\Service\Form\FormStepNotifier;
use App\Service\Writing\WrittenDocumentService;
use App\Service\Writing\WritingException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Approves or rejects a revision pending review — one at a time from a folder or an activity
 * submission (FolderController), or several of an activity's submissions at once
 * (ActivityController::bulkReview()) — always with the same effects: the revision's state, the
 * document's version in force, the activity log entry and the email to whoever uploaded it.
 * Permission checks are the caller's (FolderVoter::REVIEW on the revision's folder). What somebody has to check first («Revisado por»,
 * RevisionCheckService) cannot be decided here, whatever screen asks.
 */
final class DocumentRevisionReviewer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogger $activityLogger,
        private readonly DocumentReviewOutcomeNotifier $outcomeNotifier,
        private readonly FormApprovalChain $chain,
        private readonly FormModelService $models,
        private readonly FormStepNotifier $stepNotifier,
        private readonly WrittenDocumentService $written,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly FormModelUse $modelUse,
    ) {}

    /**
     * A revision delivered through a model with an approval chain is approved step by step: this decides the current step (for
     * whoever may) and only the last approval approves the revision. The people of the next step are e-mailed, unless the caller
     * says it will (FormSubmissionService approves the steps of whoever delivers in a row and tells only the last one's people).
     *
     * @throws WritingException `awaiting_check` | `not_the_model` (a file uploaded as a version of a model)
     */
    public function approve(DocumentRevision $revision, Teacher $reviewer, ?string $result, EducationalCentre $centre, bool $notifyNextStep = true): void
    {
        $this->refuseIfAwaitingCheck($revision);
        if ($this->modelUse->isLooseFile($revision)) {
            throw new WritingException('not_the_model');
        }
        if ($this->chain->hasOpenChain($revision)
            && $this->chain->decide($revision, $reviewer, true, $this->normalise($result)) === FormApprovalChain::NEXT
        ) {
            $this->activityLogger->record('form_submission.step_approved', [
                'folder'   => $revision->getDocument()->getFolder()->getName(),
                'document' => $revision->getDocument()->getName(),
                'version'  => $revision->getVersion(),
            ], $centre);
            if ($notifyNextStep) {
                $this->stepNotifier->notifyCurrentStep($revision, $reviewer);
            }

            return;
        }

        $document = $revision->getDocument();
        $revision->approve($reviewer, $this->normalise($result));
        $document->setActiveRevision($revision);
        $this->models->refreshBlankPdf($revision);
        $this->written->refreshPdf($revision);

        $this->finish($revision, 'document.revision_approve', DocumentReviewNotificationKind::Approved, $centre);
    }

    /** @throws WritingException `awaiting_check` */
    public function reject(DocumentRevision $revision, Teacher $reviewer, ?string $result, EducationalCentre $centre): void
    {
        $this->refuseIfAwaitingCheck($revision);
        if ($this->chain->hasOpenChain($revision)) {
            $this->chain->decide($revision, $reviewer, false, $this->normalise($result));
        }

        $document = $revision->getDocument();
        $revision->reject($reviewer, $this->normalise($result));
        if ($document->getActiveRevision() === $revision) {
            $document->setActiveRevision(null);
        }

        $this->finish($revision, 'document.revision_reject', DocumentReviewNotificationKind::Rejected, $centre);
    }

    /** Whether somebody still has to check it — or sent it back: either way it is not the reviewers' to decide. */
    public function isAwaitingCheck(DocumentRevision $revision): bool
    {
        $check = $this->checks->findByRevision($revision);

        return $check !== null && $check->getConfirmedAt() === null;
    }

    private function refuseIfAwaitingCheck(DocumentRevision $revision): void
    {
        if ($this->isAwaitingCheck($revision)) {
            throw new WritingException('awaiting_check');
        }
    }

    private function finish(DocumentRevision $revision, string $actionType, DocumentReviewNotificationKind $kind, EducationalCentre $centre): void
    {
        $this->em->flush();

        $document = $revision->getDocument();
        $this->activityLogger->record($actionType, [
            'folder'   => $document->getFolder()->getName(),
            'document' => $document->getName(),
            'version'  => $revision->getVersion(),
        ], $centre);
        $this->outcomeNotifier->notifyOutcome($revision, $kind);
    }

    private function normalise(?string $result): ?string
    {
        $result = trim((string) $result);

        return $result !== '' ? $result : null;
    }
}
