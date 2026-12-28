<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ReviewQueueItem;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\DocumentRevisionRepository;
use App\Repository\WrittenRevisionRepository;
use App\Security\Voter\FolderVoter;
use App\Service\DocumentRevisionReviewer;
use App\Service\RejectionReasonProvider;
use App\Service\ReviewQueueBuilder;
use App\Service\Writing\RevisionCheckers;
use App\Service\Writing\RevisionCheckService;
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
 * The review queue ("Cola de revisión"): the revisions waiting for the current teacher, most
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

    #[LiveProp(writable: true)]
    public string $rejectReason = '';

    #[LiveProp]
    public string $rejectError = '';

    public function __construct(
        private readonly ReviewQueueBuilder $queue,
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentRevisionReviewer $reviewer,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly RevisionCheckService $checking,
        private readonly RevisionCheckers $checkers,
        private readonly TranslatorInterface $translator,
        private readonly RejectionReasonProvider $reasonProvider,
        private readonly WrittenRevisionRepository $written,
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

    /** Whether checking $item is this teacher's to do (in the queue of the whole centre most are somebody else's). */
    public function isMyCheck(ReviewQueueItem $item): bool
    {
        return $item->check !== null && $this->checking->canDecide($this->teacher(), $item->check);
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

    #[LiveAction]
    public function approve(#[LiveArg] string $id): void
    {
        $revision = $this->requireReviewable($id);
        try {
            $this->reviewer->approve($revision, $this->teacher(), null, $this->centre);
        } catch (WritingException $e) {
            $this->refuse($e);

            return;
        }
        $this->closeRejection();
        $this->flash('success', 'review.flash.approved');
    }

    /** «Revisado por»: one of the people of the profile that was asked says it is right. */
    #[LiveAction]
    public function confirmCheck(#[LiveArg] string $id): void
    {
        if ($this->isAnswered($id, false)) {
            return;
        }
        $check = $this->checkOf($this->requirePending($id)) ?? throw $this->createNotFoundException();
        try {
            $this->checking->confirm($check, $this->teacher());
        } catch (WritingException $e) {
            $this->refuse($e);

            return;
        }
        $this->closeRejection();
        $this->flash('success', 'review.flash.checked');
    }

    #[LiveAction]
    public function startReject(#[LiveArg] string $id): void
    {
        if ($this->isAnswered($id)) {
            return;
        }
        if ($this->checkOf($this->requirePending($id)) === null) {
            $this->requireReviewable($id);
        }
        $this->rejectingId  = $id;
        $this->rejectReason = '';
        $this->rejectError  = '';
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
        if ($this->isAnswered($this->rejectingId)) {
            return;
        }
        $check    = $this->checkOf($this->requirePending($this->rejectingId));
        $revision = $check?->getRevision() ?? $this->requireReviewable($this->rejectingId);

        // A rejection without a reason only leaves the uploader guessing.
        if (trim($this->rejectReason) === '') {
            $this->rejectError = $this->translator->trans('review.error.reason_required', [], 'dashboard');

            return;
        }

        if ($check !== null) {
            try {
                $this->checking->sendBack($check, $this->teacher(), trim($this->rejectReason));
            } catch (WritingException $e) {
                $this->refuse($e);

                return;
            }
        } else {
            $this->reviewer->reject($revision, $this->teacher(), $this->rejectReason, $this->centre);
        }
        $this->closeRejection();
        $this->flash('success', $check !== null ? 'review.flash.returned' : 'review.flash.rejected');
    }

    /**
     * Whether somebody else of the same profile answered while this person had the queue open: says so instead of failing. Anybody
     * else asking about it gets the usual «not found».
     *
     * @param bool $mayReject whether, once checked, it may be this same person's turn to reject it
     */
    private function isAnswered(string $id, bool $mayReject = true): bool
    {
        $revision = $this->revisions->findByIdAndCentre($id, $this->centre);
        $check    = $revision === null ? null : $this->checks->findByRevision($revision);
        if ($check?->getCheckedBy() === null || !$this->checkers->includes($check, $this->teacher())) {
            return false;
        }
        if ($mayReject && $check->getRevision()->isPendingReview() && $this->isGranted(FolderVoter::REVIEW, $check->getRevision()->getDocument()->getFolder())) {
            return false;
        }
        $this->refuse(new WritingException('check_settled'));

        return true;
    }

    private function refuse(WritingException $e): void
    {
        $this->closeRejection();
        $this->dispatchBrowserEvent('flash:show', ['type' => 'error', 'message' => $e->trans($this->translator)]);
    }

    private function closeRejection(): void
    {
        $this->rejectingId  = '';
        $this->rejectReason = '';
        $this->rejectError  = '';
    }

    /** The check of $revision when it is this teacher's to make now; null otherwise (nobody was asked, or somebody else). */
    private function checkOf(DocumentRevision $revision): ?DocumentRevisionCheck
    {
        $check = $this->checks->findByRevision($revision);

        return $check !== null && $this->checking->canDecide($this->teacher(), $check) ? $check : null;
    }

    /** The revision, if it is the reviewers' turn and the teacher is one of them: what somebody has to check first is not theirs yet. */
    private function requireReviewable(string $id): DocumentRevision
    {
        $revision = $this->requirePending($id);
        if ($this->reviewer->isAwaitingCheck($revision)) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted(FolderVoter::REVIEW, $revision->getDocument()->getFolder());

        return $revision;
    }

    /** The revision, if it is still waiting and belongs to this centre — the id is client-supplied. */
    private function requirePending(string $id): DocumentRevision
    {
        $revision = $this->revisions->findByIdAndCentre($id, $this->centre);
        if ($revision === null || !$revision->isPendingReview()) {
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
