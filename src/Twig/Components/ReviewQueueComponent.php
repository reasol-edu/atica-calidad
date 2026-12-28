<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\ApprovalStep;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ReviewQueueItem;
use App\Repository\DocumentRevisionRepository;
use App\Repository\FormSubmissionRevisionRepository;
use App\Repository\WrittenRevisionRepository;
use App\Security\Voter\FolderVoter;
use App\Service\DocumentRevisionReviewer;
use App\Service\RejectionReasonProvider;
use App\Service\ReviewQueueBuilder;
use App\Service\Approval\ApprovalCircuit;
use App\Service\Writing\WritingException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use App\Security\Voter\EducationalCentreVoter;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The review queue («Pendiente de aprobar»): the revisions waiting for the current teacher, most
 * pressing first (ReviewQueueBuilder), each approvable in one click or rejectable with a reason —
 * typed or picked from the usual ones — without leaving the list. Administration and quality
 * managers can switch to the whole centre's queue.
 */
#[AsLiveComponent]
class ReviewQueueComponent extends AbstractController
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use AuthorizedOnEveryRequest;

    #[LiveProp]
    public EducationalCentre $centre;

    /** 'mine' or 'all' (the latter only honoured for whoever may review anything). */
    #[LiveProp]
    public string $scope = 'mine';

    /** The revision whose rejection form is open ('' for none). */
    #[LiveProp]
    public string $rejectingId = '';

    /** The step it was at when the form was opened. */
    #[LiveProp]
    public string $rejectingStep = '';

    #[LiveProp(writable: true)]
    public string $rejectReason = '';

    #[LiveProp]
    public string $rejectError = '';

    public function __construct(
        private readonly ReviewQueueBuilder $queue,
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentRevisionReviewer $reviewer,
        private readonly ApprovalCircuit $circuit,
        private readonly TranslatorInterface $translator,
        private readonly RejectionReasonProvider $reasonProvider,
        private readonly WrittenRevisionRepository $written,
        private readonly FormSubmissionRevisionRepository $filled,
    ) {}

    /**
     * Opens on the centre's whole queue when whoever may see it has nothing of their own to review
     * but others do: "Las mías" saying "¡Todo revisado!" while the dashboard counts pending reviews
     * read as a contradiction.
     */
    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::MEMBER, $this->centre);
    }

    public function mount(EducationalCentre $centre): void
    {
        $this->centre = $centre;
        $this->authorize();

        if ($this->canSeeAll() && $this->queue->build($this->teacher(), $centre, false) === [] && $this->getOthersCount() > 0) {
            $this->scope = 'all';
        }
    }

    /** How many reviews are pending in the whole centre, for someone who may see them all and is looking at their own queue. */
    public function getOthersCount(): int
    {
        return $this->canSeeAll() ? \count($this->queue->build($this->teacher(), $this->centre, true)) : 0;
    }

    public function canSeeAll(): bool
    {
        return $this->queue->canSeeAll($this->teacher(), $this->centre);
    }

    /** Whether the step $item is at is this teacher's to decide (in the queue of the whole centre some are not). */
    public function canDecide(ReviewQueueItem $item): bool
    {
        return $this->circuit->canDecide($this->teacher(), $item->step);
    }

    /** Whether it is a delivery filled in here, which is read — with its comments and what has changed — in a page of its own. */
    public function isFilledIn(DocumentRevision $revision): bool
    {
        return $this->filled->findByRevision($revision) !== null;
    }

    /** @return list<ReviewQueueItem> */
    public function getItems(): array
    {
        return $this->queue->build($this->teacher(), $this->centre, $this->scope === 'all');
    }

    #[LiveAction]
    public function setScope(#[LiveArg] string $scope): void
    {
        $this->scope = $scope === 'all' && $this->canSeeAll() ? 'all' : 'mine';
        $this->closeRejection();
    }

    /** Says yes to the step it is at: a review is confirmed, an approval given. */
    #[LiveAction]
    public function approve(#[LiveArg] string $id, #[LiveArg] string $step = ''): void
    {
        $revision = $this->requireDecidable($id, $step);
        if ($revision === null) {
            return;
        }
        $review = $revision->getCurrentStep()?->isReview() === true;
        try {
            $this->reviewer->approve($revision, $this->teacher(), null, $this->centre);
        } catch (WritingException $e) {
            $this->refuse($e);

            return;
        }
        $this->closeRejection();
        $this->flash('success', $review ? 'review.flash.checked' : 'review.flash.approved');
    }

    #[LiveAction]
    public function startReject(#[LiveArg] string $id, #[LiveArg] string $step = ''): void
    {
        $revision = $this->requireDecidable($id, $step);
        if ($revision === null) {
            return;
        }
        $this->rejectingId   = $id;
        $this->rejectingStep = $revision->getCurrentStep()?->getId()->toRfc4122() ?? '';
        $this->rejectReason  = '';
        $this->rejectError   = '';
    }

    #[LiveAction]
    public function cancelReject(): void
    {
        $this->closeRejection();
    }

    /**
     * The ready-made reasons for the revision being rejected: the centre's own, or the standard set for a file or for a document
     * written in the application. Picked with one click.
     *
     * @return list<string>
     */
    public function getReasons(): array
    {
        $revision = $this->revisions->findByIdAndCentre($this->rejectingId, $this->centre);

        return $this->reasonProvider->forCentre($this->centre, $revision !== null && $this->written->findByRevision($revision) !== null);
    }

    /** Fills the rejection comment with one of the ready-made reasons, by its place in the list (added after what's typed already). */
    #[LiveAction]
    public function useReason(#[LiveArg] int $index): void
    {
        $text = $this->getReasons()[$index] ?? null;
        if ($text === null) {
            return;
        }

        $this->rejectReason = trim($this->rejectReason) === '' ? $text : rtrim($this->rejectReason, " \n.") . '. ' . $text;
    }

    #[LiveAction]
    public function confirmReject(): void
    {
        $revision = $this->requireDecidable($this->rejectingId, $this->rejectingStep);
        if ($revision === null) {
            return;
        }

        // A rejection without a reason only leaves the uploader guessing.
        if (trim($this->rejectReason) === '') {
            $this->rejectError = $this->translator->trans('review.error.reason_required', [], 'dashboard');

            return;
        }

        $review = $revision->getCurrentStep()?->isReview() === true;
        try {
            $this->reviewer->reject($revision, $this->teacher(), $this->rejectReason, $this->centre);
        } catch (WritingException $e) {
            $this->refuse($e);

            return;
        }
        $this->closeRejection();
        $this->flash('success', $review ? 'review.flash.returned' : 'review.flash.rejected');
    }

    private function refuse(WritingException $e): void
    {
        $this->closeRejection();
        $this->dispatchBrowserEvent('flash:show', ['type' => 'error', 'message' => $e->trans($this->translator)]);
    }

    private function closeRejection(): void
    {
        $this->rejectingId   = '';
        $this->rejectingStep = '';
        $this->rejectReason  = '';
        $this->rejectError   = '';
    }

    /**
     * The revision, if it is at a step this teacher decides — the id is client-supplied. Null, having said so, when somebody answered
     * while they had the queue open ($stepId is the step they were looking at): deciding the next step instead would be a surprise.
     */
    private function requireDecidable(string $id, string $stepId): ?DocumentRevision
    {
        $revision = $this->revisions->findByIdAndCentre($id, $this->centre) ?? throw $this->createNotFoundException();
        $step     = $revision->getCurrentStep();
        $seen     = $stepId === '' ? $step : $revision->getSteps()->findFirst(static fn (int $i, ApprovalStep $s): bool => $s->getId()->toRfc4122() === $stepId);
        if ($seen !== null && $seen !== $step && ($this->circuit->holdsStep($this->teacher(), $seen) || $this->isGranted(FolderVoter::MANAGE, $revision->getDocument()->getFolder()))) {
            $this->refuse(new WritingException('check_settled'));

            return null;
        }
        if (!$this->circuit->canDecide($this->teacher(), $step)) {
            throw $this->createNotFoundException();
        }

        return $revision;
    }

    private function flash(string $type, string $key): void
    {
        // Only this fragment re-renders, so the flash goes out as a browser event the layout shows.
        $this->dispatchBrowserEvent('flash:show', ['type' => $type, 'message' => $this->translator->trans($key, [], 'dashboard')]);
    }

    private function teacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
