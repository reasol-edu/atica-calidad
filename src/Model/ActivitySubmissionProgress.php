<?php

declare(strict_types=1);

namespace App\Model;

/**
 * How an activity's expected submissions stand overall, for this academic year: every slot
 * counted once, however many teachers or profiles it belongs to. Built by
 * ActivitySubmissionProgressCalculator for the "Todas" cards of whoever manages or reviews the
 * activity's folder.
 */
final readonly class ActivitySubmissionProgress
{
    public function __construct(
        /** Expected submissions (slots). */
        public int $total,
        /** Slots with a document, whatever its state. */
        public int $delivered,
        /** Of those, the ones with an accepted (active) revision. */
        public int $accepted,
        /** Of those, the ones waiting for someone's approval. */
        public int $inReview,
        /** Of those, the ones rejected and not submitted again yet. */
        public int $rejected,
        /** Slots still to hand in (nothing sent, or rejected) whose own deadline has already passed. */
        public int $overdue = 0,
        /** With a dimension with dates, the period these counts are of («1ª»: the one open, else the next); null otherwise. */
        public ?string $period = null,
    ) {}

    public function deliveredPercentage(): int
    {
        return $this->total === 0 ? 0 : (int) round($this->delivered / $this->total * 100);
    }

    public function acceptedPercentage(): int
    {
        return $this->total === 0 ? 0 : (int) round($this->accepted / $this->total * 100);
    }
}
