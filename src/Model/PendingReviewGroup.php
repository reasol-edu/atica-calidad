<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Activity;
use App\Entity\ApprovalStep;
use App\Entity\DocumentRevision;

/**
 * Revisions pending review, as one line on screen: all of one activity's submissions together
 * ("Programación didáctica · 6 entregas por revisar", opened in the activity itself), or a single
 * document from a folder that backs no activity. Built by PendingReviewFinder::group().
 */
final readonly class PendingReviewGroup
{
    /**
     * @param non-empty-list<DocumentRevision> $revisions oldest pending first
     * @param bool                             $model     a revision of a document model (Gestión › Modelos de documento), not a delivery
     */
    public function __construct(
        public ?Activity $activity,
        public array $revisions,
        public bool $model = false,
    ) {}

    /** What is waiting: «submission» (an activity's deliveries), «model» (a new revision of a model) or «document» (any other). */
    public function kind(): string
    {
        return $this->activity !== null ? 'submission' : ($this->model ? 'model' : 'document');
    }

    /** The oldest pending one — the one a link to the group lands on. */
    public function first(): DocumentRevision
    {
        return $this->revisions[0];
    }

    /** The review of a single document whose turn it is, before anybody can approve it; null for the deliveries of an activity. */
    public function review(): ?ApprovalStep
    {
        $step = $this->activity === null ? $this->first()->getCurrentStep() : null;

        return $step?->isReview() === true ? $step : null;
    }

    public function count(): int
    {
        return \count($this->revisions);
    }

    public function oldestAt(): \DateTimeImmutable
    {
        return $this->first()->getRevisedAt();
    }
}
