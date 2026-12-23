<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\EducationalCentre;
use App\Model\ActivityStatusReportRow;
use App\Repository\ActivityCompletionRepository;
use App\Repository\ActivityRepository;
use App\Repository\TeacherRepository;

/**
 * How every activity of the centre stands in its current occurrence, for the Informes section:
 * one row per activity, in category order. An activity with a folder is measured by its expected
 * submissions (ActivitySubmissionProgressCalculator — sent, accepted, waiting for approval,
 * rejected); one without, by how many of the active academic year's teachers marked it completed
 * (such an activity applies to every teacher individually).
 */
final class ActivityStatusReportBuilder
{
    public function __construct(
        private readonly ActivityRepository $activities,
        private readonly ActivitySubmissionProgressCalculator $progress,
        private readonly ActivityDeadlineChecker $deadline,
        private readonly ActivityCompletionRepository $completions,
        private readonly TeacherRepository $teachers,
        private readonly ActivityDeadlineSummaryBuilder $summaries,
        private readonly \Symfony\Component\Clock\ClockInterface $clock,
    ) {}

    /** @return list<ActivityStatusReportRow> */
    public function build(EducationalCentre $centre): array
    {
        $year     = $centre->getActiveAcademicYear();
        $teachers = $year === null ? 0 : $this->teachers->countByAcademicYear($year);

        $activities  = $this->activities->findAllByCentre($centre);
        // How many have completed each one's current occurrence, for all of them in one query.
        $occurrences = [];
        $keys        = [];
        foreach ($activities as $activity) {
            $cycleKey                              = $this->deadline->currentCycleKey($activity);
            $keys[$activity->getId()->toRfc4122()] = $activity->getId()->toRfc4122() . '|' . $cycleKey;
            $occurrences[]                         = [$activity, $cycleKey];
        }
        $done = $this->completions->countByOccurrences($occurrences);

        // The submissions of every activity's folder in one query, not one per activity.
        $this->progress->preload($activities);
        $rows = [];
        try {
            foreach ($activities as $activity) {
                $rows[] = $this->row($activity, $teachers, $done[$keys[$activity->getId()->toRfc4122()]] ?? 0);
            }
        } finally {
            $this->progress->forget();
        }

        usort($rows, static fn (ActivityStatusReportRow $a, ActivityStatusReportRow $b): int => strcmp($a->categoryPath, $b->categoryPath));

        return $rows;
    }

    /** @param int $done how many owners have completed the activity's current occurrence */
    private function row(Activity $activity, int $teachers, int $done): ActivityStatusReportRow
    {
        $path     = $this->categoryPath($activity->getCategory());
        $summary  = $this->summaries->for($activity);
        // With a deadline of its own for every element the general one is unused: show their span.
        $startsAt = $summary->coversAll && $summary->firstStart !== null ? $summary->firstStart : $this->deadline->currentCycleStartDate($activity);
        $deadline = $summary->coversAll && $summary->lastEnd !== null ? $summary->lastEnd : $this->deadline->currentCycleEndDate($activity);

        $progress = $this->progress->forActivity($activity);
        if ($progress !== null) {
            return new ActivityStatusReportRow($path, $activity->getTitle(), $startsAt, $deadline, true, $progress->total, $progress->delivered, $progress->accepted, $progress->inReview, $progress->rejected, $progress->overdue, $summary->ownCount, $activity);
        }

        $overdue = $this->clock->now() > $deadline ? max(0, $teachers - $done) : 0;

        return new ActivityStatusReportRow($path, $activity->getTitle(), $startsAt, $deadline, false, $teachers, $done, $done, 0, 0, $overdue, 0, $activity);
    }

    private function categoryPath(ActivityCategory $category): string
    {
        $trail = [];
        for ($c = $category; $c !== null; $c = $c->getParent()) {
            array_unshift($trail, $c->getName());
        }

        return implode(' › ', $trail);
    }
}
