<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Model\DayMonth;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Computes whether an Activity's day/month deadline (no year — it repeats every academic year)
 * has already passed for the current cycle, anchoring it to a real calendar date. AcademicYear
 * only stores a name like "2025-2026", not real dates, so the cycle boundary comes instead from
 * the centre's "start of the academic year" setting (academic_year.start_date, Sep 15 by
 * default).
 *
 * A cycle is the academic year the reference date falls in, not its calendar year: on
 * 2026-10-01 a Jan 10 – Feb 28 activity is the one opening on 2027-01-10 (this academic year's),
 * not the one that closed on 2026-02-28 (last academic year's). Only a range straddling the
 * start of the academic year itself (e.g. Sep 1 – Sep 30 with a Sep 15 start) can't fit inside
 * one academic year; those keep being anchored to the reference's calendar year instead. A range
 * entirely before the start day belongs to the academic year that is ending, even within the same
 * month: with a Sep 15 start, Sep 1–10 is the tail of the previous academic year.
 *
 * Each occurrence is identified by its cycle key: the first calendar year of the academic year it
 * belongs to (2026 for 2026-2027). Completions and submissions are stored against that key, so
 * last year's don't count for this year's occurrence of the same activity.
 */
final class ActivityDeadlineChecker implements ResetInterface
{
    public const string START_DATE_SETTING = 'academic_year.start_date';

    /** Used when the setting is missing (e.g. not migrated yet) or somehow holds an invalid value. */
    public const string DEFAULT_START_DATE = '09-15';

    /** @var array<int, DayMonth> the date the academic year starts on, by centre object id (cleared on reset()) */
    private array $academicYearStarts = [];

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly AppSettingsInterface $settings,
    ) {}

    public function reset(): void
    {
        $this->academicYearStarts = [];
    }

    /**
     * The real calendar date the activity's deadline falls on for the cycle "now" belongs to.
     * $leaf, when given, is the specific list-item leaf whose own override (if it has one — see
     * Activity::getDeadlineOverride()) takes precedence over the activity's own day/month pair.
     */
    public function currentCycleEndDate(Activity $activity, ?ListItem $leaf = null): \DateTimeImmutable
    {
        return $this->cycleEndDateNear($activity, $this->clock->now(), $leaf);
    }

    /**
     * The real calendar date the activity's deadline falls on for the cycle $reference belongs
     * to — same anchoring as currentCycleEndDate(), just anchored to an arbitrary date instead of
     * "now". Used by the calendar, which can be browsed to any month.
     */
    public function cycleEndDateNear(Activity $activity, \DateTimeImmutable $reference, ?ListItem $leaf = null): \DateTimeImmutable
    {
        return $this->cycleNear($activity, $reference, $leaf)[1];
    }

    public function isOverdue(Activity $activity, ?ListItem $leaf = null): bool
    {
        return $this->clock->now() > $this->currentCycleEndDate($activity, $leaf);
    }

    /** The real calendar date the activity's period opens on for the cycle "now" belongs to. */
    public function currentCycleStartDate(Activity $activity, ?ListItem $leaf = null): \DateTimeImmutable
    {
        return $this->cycleStartDateNear($activity, $this->clock->now(), $leaf);
    }

    /**
     * The real calendar date the activity's period opens on for the cycle $reference belongs to —
     * same anchoring as cycleEndDateNear(), mirrored for the start side.
     */
    public function cycleStartDateNear(Activity $activity, \DateTimeImmutable $reference, ?ListItem $leaf = null): \DateTimeImmutable
    {
        return $this->cycleNear($activity, $reference, $leaf)[0];
    }

    /** Whether the activity's current cycle has already opened — false while still waiting for its yearly start date. */
    public function hasStarted(Activity $activity, ?ListItem $leaf = null): bool
    {
        return $this->clock->now() >= $this->currentCycleStartDate($activity, $leaf);
    }

    /** Whole days remaining until the current cycle's deadline. Meaningful only when not overdue — see isOverdue(). */
    public function daysUntilDeadline(Activity $activity, ?ListItem $leaf = null): int
    {
        return (int) $this->clock->now()->diff($this->currentCycleEndDate($activity, $leaf))->days;
    }

    /** The academic year a cycle key stands for, as shown to users: 2026 → "2026-2027". */
    public static function academicYearLabel(int $cycleYear): string
    {
        return \sprintf('%d-%d', $cycleYear, $cycleYear + 1);
    }

    /** Cycle key (first calendar year of its academic year, e.g. 2026 for 2026-2027) of the occurrence "now" belongs to. */
    public function currentCycleKey(Activity $activity, ?ListItem $leaf = null): int
    {
        return $this->cycleKeyNear($activity, $this->clock->now(), $leaf);
    }

    /** Cycle key of the occurrence $reference belongs to — see currentCycleKey(). */
    public function cycleKeyNear(Activity $activity, \DateTimeImmutable $reference, ?ListItem $leaf = null): int
    {
        return $this->cycleNear($activity, $reference, $leaf)[2];
    }

    /** @return array{\DateTimeImmutable, \DateTimeImmutable} first and last day of the academic year "now" falls in, by the centre's setting */
    public function currentCourse(EducationalCentre $centre): array
    {
        $start = $this->academicYearStart($centre);
        [$from] = self::cycleOf($start->month, $start->day, $start->month, $start->day, $start, $this->clock->now());

        return [$from, $from->modify('+1 year -1 day')];
    }

    /**
     * First and last day of an academic year of the centre: the calendar year in its name, from the day of the centre's setting. The one
     * today falls in (currentCourse()) for a name with no year in it, or no academic year at all.
     *
     * @return array{\DateTimeImmutable, \DateTimeImmutable}
     */
    public function courseOf(EducationalCentre $centre, ?AcademicYear $year): array
    {
        $first = $year?->getFirstYear();
        if ($first === null) {
            return $this->currentCourse($centre);
        }
        $start = $this->academicYearStart($centre);
        $from  = self::startOf($start->month, $start->day, $first);

        return [$from, $from->modify('+1 year -1 day')];
    }

    /** Whether $activity's (or $leaf's own override) start and end day/month are the same pair — a single-date deadline rather than a real range. */
    public function isSingleDate(Activity $activity, ?ListItem $leaf = null): bool
    {
        $range = $this->effectiveRange($activity, $leaf);

        return $range['startDay'] === $range['endDay'] && $range['startMonth'] === $range['endMonth'];
    }

    /**
     * The day/month range spanning all of $ranges — the earliest start and the latest end, ordered
     * by where each falls in the centre's academic year (so Sep–Dec come before Jan–Jun). Used to
     * give an activity whose every list element has its own deadline a meaningful general one.
     *
     * @param  non-empty-list<array{startDay: int, startMonth: int, endDay: int, endMonth: int}> $ranges
     * @return array{startDay: int, startMonth: int, endDay: int, endMonth: int}
     */
    public function envelopeOf(EducationalCentre $centre, array $ranges): array
    {
        $order = $this->orderIn($centre);

        $first = $last = $ranges[0];
        foreach ($ranges as $range) {
            if ($order($range['startMonth'], $range['startDay']) < $order($first['startMonth'], $first['startDay'])) {
                $first = $range;
            }
            if ($order($range['endMonth'], $range['endDay']) > $order($last['endMonth'], $last['endDay'])) {
                $last = $range;
            }
        }

        return ['startDay' => $first['startDay'], 'startMonth' => $first['startMonth'], 'endDay' => $last['endDay'], 'endMonth' => $last['endMonth']];
    }

    /**
     * Whether a deadline (day and month) comes after another one in the centre's academic year, by the day it starts: with a Sep 15 start,
     * Sep 10 is at the end of the year and Sep 20 at the beginning.
     */
    public function endsAfter(EducationalCentre $centre, int $day, int $month, int $otherDay, int $otherMonth): bool
    {
        $order = $this->orderIn($centre);

        return $order($month, $day) > $order($otherMonth, $otherDay);
    }

    /** @return \Closure(int, int): int the place of a month and day in the academic year of $centre, the same side of its start as cycleOf() */
    private function orderIn(EducationalCentre $centre): \Closure
    {
        $start    = $this->academicYearStart($centre);
        $boundary = $start->month * 100 + $start->day;

        return static fn (int $month, int $day): int => $month * 100 + $day < $boundary ? $month * 100 + $day + 1200 : $month * 100 + $day;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: int} the [start, end, cycle key] of the cycle $reference belongs to. */
    private function cycleNear(Activity $activity, \DateTimeImmutable $reference, ?ListItem $leaf = null): array
    {
        $range = $this->effectiveRange($activity, $leaf);

        return self::cycleOf(
            $range['startMonth'],
            $range['startDay'],
            $range['endMonth'],
            $range['endDay'],
            $this->academicYearStart($activity->getCategory()->getEducationalCentre()),
            $reference,
        );
    }

    /**
     * $leaf's own override day/month pair when it has one, otherwise $activity's own — the single
     * point every cycle computation resolves its range through.
     *
     * @return array{startDay: int, startMonth: int, endDay: int, endMonth: int}
     */
    private function effectiveRange(Activity $activity, ?ListItem $leaf): array
    {
        $override = $leaf !== null ? $activity->getDeadlineOverride($leaf) : null;
        if ($override !== null) {
            return [
                'startDay'   => $override->getStartDay(),
                'startMonth' => $override->getStartMonth(),
                'endDay'     => $override->getEndDay(),
                'endMonth'   => $override->getEndMonth(),
            ];
        }

        return [
            'startDay'   => $activity->getStartDay(),
            'startMonth' => $activity->getStartMonth(),
            'endDay'     => $activity->getEndDay(),
            'endMonth'   => $activity->getEndMonth(),
        ];
    }

    /**
     * The [start, end, cycle key] of the occurrence $reference belongs to, of an activity running
     * from $startMonth/$startDay to $endMonth/$endDay in a centre whose academic year starts on
     * $academicYearStart. Pure, so that a migration can stamp past submissions exactly as the
     * application would have (see Version20260929090000).
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: int}
     */
    public static function cycleOf(int $startMonth, int $startDay, int $endMonth, int $endDay, DayMonth $academicYearStart, \DateTimeImmutable $reference): array
    {
        $boundary = $academicYearStart->month * 100 + $academicYearStart->day;

        // First calendar year of the academic year $reference falls in (2026 for 2026-2027).
        $referenceYear = (int) $reference->format('Y');
        $academicYear  = (int) $reference->format('nd') < $boundary ? $referenceYear - 1 : $referenceYear;

        $start = self::startOf($startMonth, $startDay, self::calendarYearWithin($academicYear, $boundary, $startMonth, $startDay));
        $end   = self::endOf($endMonth, $endDay, self::calendarYearWithin($academicYear, $boundary, $endMonth, $endDay));

        if ($start <= $end) {
            return [$start, $end, $academicYear];
        }

        [$start, $end] = self::calendarYearCycleNear($startMonth, $startDay, $endMonth, $endDay, $reference);

        // A straddling occurrence is keyed by the academic year its end falls in: a whole-year
        // Sep 1 – Jun 30 activity with a Sep 15 start is 2026-2027's when it runs Sep 2026 – Jun
        // 2027, even though its first two weeks come before that academic year starts.
        $endYear = (int) $end->format('Y');

        return [$start, $end, (int) $end->format('nd') < $boundary ? $endYear - 1 : $endYear];
    }

    /** Calendar year that $month/$day falls in within the academic year starting on $boundary (month * 100 + day) of $academicYear. */
    private static function calendarYearWithin(int $academicYear, int $boundary, int $month, int $day): int
    {
        return $month * 100 + $day >= $boundary ? $academicYear : $academicYear + 1;
    }

    /**
     * Fallback for a range straddling the start of the academic year (e.g. Sep 1 – Sep 30 with a
     * Sep 15 start), which no single academic year contains: anchored to $reference's calendar
     * year, moving the end forward (or the start back) a year only for a range that also wraps
     * the calendar year.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function calendarYearCycleNear(int $startMonth, int $startDay, int $endMonth, int $endDay, \DateTimeImmutable $reference): array
    {
        $year  = (int) $reference->format('Y');
        $start = self::startOf($startMonth, $startDay, $year);
        $end   = self::endOf($endMonth, $endDay, $year);

        if ($startMonth > $endMonth) {
            if ((int) $reference->format('n') >= $startMonth) {
                $end = $end->modify('+1 year');
            } else {
                $start = $start->modify('-1 year');
            }
        }

        return [$start, $end];
    }

    private function academicYearStart(EducationalCentre $centre): DayMonth
    {
        $centreKey = spl_object_id($centre);

        return $this->academicYearStarts[$centreKey] ??= DayMonth::tryParse($this->settings->getForCentre(self::START_DATE_SETTING, $centre))
            ?? DayMonth::tryParse(self::DEFAULT_START_DATE)
            ?? throw new \LogicException('Invalid default academic year start date.');
    }

    private static function startOf(int $month, int $day, int $year): \DateTimeImmutable
    {
        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day));
    }

    private static function endOf(int $month, int $day, int $year): \DateTimeImmutable
    {
        return new \DateTimeImmutable(\sprintf('%04d-%02d-%02d 23:59:59', $year, $month, $day));
    }
}
