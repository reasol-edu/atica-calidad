<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApprovalStep;
use App\Entity\DocumentReviewNotificationKind;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\ApprovalStepRepository;
use App\Service\Approval\ApprovalCircuit;
use App\Service\Approval\PriorReviewers;
use App\Service\Form\DeliveredPdf;
use App\Service\Form\FormModelService;
use App\Service\Form\FormModelUse;
use App\Service\Writing\WritingException;
use App\Service\Writing\WrittenDocumentService;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The one way in for everything that is decided about a pending revision, whatever the document and the screen: it decides the step of
 * its circuit whose turn it is, so nothing can be approved around a step. The last approval puts the version in force and a rejection
 * at any step ends it — always with the same effects: the revision's state, the document's version in force, the PDF with the names of
 * who decided, the activity log and the e-mails. Of two people answering at once the first counts and the other gets `check_settled`.
 */
final class DocumentRevisionReviewer
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApprovalStepRepository $steps,
        private readonly ApprovalCircuit $circuit,
        private readonly ActivityLogger $activityLogger,
        private readonly DocumentReviewNotifier $notifier,
        private readonly DocumentReviewOutcomeNotifier $outcomeNotifier,
        private readonly FormModelService $models,
        private readonly WrittenDocumentService $written,
        private readonly DeliveredPdf $delivered,
        private readonly FormModelUse $modelUse,
    ) {}

    /**
     * Says yes to the current step: on to the next one, whose people are e-mailed — unless the caller says it will
     * (FormSubmissionService approves the steps of whoever delivers in a row and tells only the last one's people) —, or into force.
     *
     * @throws WritingException      `check_settled` | `not_the_model` (a file uploaded as a version of a model)
     * @throws AccessDeniedException when it is not $reviewer's to decide
     */
    public function approve(DocumentRevision $revision, Teacher $reviewer, ?string $result, EducationalCentre $centre, bool $notifyNextStep = true): void
    {
        $step = $this->stepFor($revision, $reviewer);
        if ($this->modelUse->isLooseFile($revision)) {
            throw new WritingException('not_the_model');
        }
        $this->claim($step, function () use ($revision, $step, $reviewer, $result): void {
            $step->decide(true, $reviewer, $this->normalise($result));
            $this->goOn($revision, $step->isReview() ? null : $reviewer, $this->normalise($result));
        });

        if ($revision->isPendingReview()) {
            $this->log($step->isReview() ? 'document.check_confirm' : 'document.step_approve', $revision, $centre);
            if ($notifyNextStep) {
                $this->notifier->notifyReviewers($revision, $reviewer);
            }

            return;
        }
        $this->log($step->isReview() ? 'document.check_confirm' : 'document.revision_approve', $revision, $centre);
        $this->outcomeNotifier->notifyOutcome($revision, DocumentReviewNotificationKind::Approved);
    }

    /**
     * Sends it back at the current step: the revision is rejected and the steps left are not decided.
     *
     * @throws WritingException      `check_settled`
     * @throws AccessDeniedException when it is not $reviewer's to decide
     */
    public function reject(DocumentRevision $revision, Teacher $reviewer, ?string $result, EducationalCentre $centre): void
    {
        $step = $this->stepFor($revision, $reviewer);
        $this->claim($step, function () use ($revision, $step, $reviewer, $result): void {
            $step->decide(false, $reviewer, $this->normalise($result));
            while (($next = $revision->getNextStep()) !== null) {
                $next->cancel();
            }
            $revision->reject($reviewer, $this->normalise($result));
            $this->em->flush();
        });
        $this->log($step->isReview() ? 'document.check_return' : 'document.revision_reject', $revision, $centre);
        $this->outcomeNotifier->notifyOutcome($revision, DocumentReviewNotificationKind::Rejected);
    }

    /**
     * «Revisado por»: asks another profile, or — with null — nobody: then the revision goes on without it. Whether it may be changed is
     * the caller's to check (ApprovalCircuit::canChange()).
     *
     * @throws WritingException `check_settled`
     */
    public function changeReviewer(DocumentRevision $revision, ?ProfileAssignmentRow $row, Teacher $by): void
    {
        $step = $revision->getCurrentStep();
        if ($step === null || !$step->isAdded()) {
            throw new WritingException('check_settled');
        }
        if ($row !== null && $row->key() === PriorReviewers::keyOf($revision)) {
            return;
        }
        $this->claim($step, function () use ($revision, $step, $row): void {
            if ($row !== null) {
                $step->ask($row->profile, $row->listItem);
                $this->em->flush();

                return;
            }
            $revision->removeStep($step);
            $this->goOn($revision, null, null);
        });
        $this->log('document.check_change', $revision, $revision->getDocument()->getFolder()->getEducationalCentre());
        if ($revision->isPendingReview()) {
            $this->notifier->notifyReviewers($revision, $by);
        }
    }

    /** The step whose turn it is, when it is $teacher's. */
    private function stepFor(DocumentRevision $revision, Teacher $teacher): ApprovalStep
    {
        $step = $revision->getCurrentStep() ?? throw new WritingException('check_settled');
        if (!$this->circuit->canDecide($teacher, $step)) {
            throw new AccessDeniedException('Only the people of the current step can decide it.');
        }

        return $step;
    }

    /**
     * On to the next step or, after the last one, into force: approved by $by, or by nobody when all it had was a review. Flushes.
     */
    private function goOn(DocumentRevision $revision, ?Teacher $by, ?string $result): void
    {
        $next = $revision->getNextStep();
        if ($next !== null) {
            $next->activate();
        } else {
            $by === null ? $revision->release() : $revision->approve($by, $result);
            $revision->getDocument()->setActiveRevision($revision);
            $this->models->refreshBlankPdf($revision);
        }
        // The names and dates of the header and footer have changed. In the same flush that puts it in force: the integrity chain seals
        // the file it finds then (RevisionSealListener), and replacing it afterwards would look like tampering.
        $this->written->refreshPdf($revision);
        $this->delivered->refresh($revision);
        $this->em->flush();
    }

    /**
     * Does $then only if nobody has done anything with $step since it was read: in the same transaction, so that whoever comes second
     * finds everything done.
     *
     * @param \Closure(): void $then
     *
     * @throws WritingException `check_settled`
     */
    private function claim(ApprovalStep $step, \Closure $then): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            if (!$this->steps->claim($step)) {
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

    private function log(string $action, DocumentRevision $revision, EducationalCentre $centre): void
    {
        $document = $revision->getDocument();
        $this->activityLogger->record($action, [
            'folder'   => $document->getFolder()->getName(),
            'document' => $document->getName(),
            'version'  => $revision->getVersion(),
        ], $centre);
    }

    private function normalise(?string $result): ?string
    {
        $result = trim((string) $result);

        return $result !== '' ? $result : null;
    }
}
