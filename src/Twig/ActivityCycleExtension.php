<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Document;
use App\Service\ActivityDeadlineChecker;
use App\Service\ActivitySubmissionSlotBuilder;
use Twig\Attribute\AsTwigFunction;

/**
 * An activity folder keeps every academic year's submissions, often under the very same name
 * («Tutor/a»): past years' ones get labelled with their academic year so they can be told apart
 * from this year's in the document tree.
 */
final class ActivityCycleExtension
{
    public function __construct(
        private readonly ActivityDeadlineChecker $deadline,
        private readonly ActivitySubmissionSlotBuilder $slotBuilder,
    ) {}

    /** "2025-2026" if $document is a submission for an earlier occurrence of its folder's activity than the current one; null otherwise. */
    #[AsTwigFunction('past_submission_academic_year')]
    public function pastSubmissionAcademicYear(Document $document): ?string
    {
        $cycleYear = $document->getActivityCycleYear();
        $activity  = $document->getFolder()->getActivity();
        if ($cycleYear === null || $activity === null) {
            return null;
        }

        $item = $this->slotBuilder->findDeadlineItemForDocument($activity, $document);
        if ($cycleYear === $this->deadline->currentCycleKey($activity, $item)) {
            return null;
        }

        return ActivityDeadlineChecker::academicYearLabel($cycleYear);
    }
}
