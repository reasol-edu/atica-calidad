<?php

declare(strict_types=1);

namespace App\Model;

/**
 * A yearless calendar date (day + month), as stored by a SettingType::DayMonth setting in its
 * canonical "MM-DD" form (e.g. "09-01" for September 1st). Only combinations that exist every
 * year are valid: February 29th is rejected, so the date never has to be moved around in a
 * non-leap year.
 */
final readonly class DayMonth
{
    private function __construct(
        public int $month,
        public int $day,
    ) {}

    /** Parses a canonical "MM-DD" value; null if malformed or not a date that exists every year. */
    public static function tryParse(mixed $value): ?self
    {
        if (!is_string($value) || preg_match('/^(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }

        return self::tryFrom((int) $m[2], (int) $m[1]);
    }

    /**
     * A day and a month typed in (an activity's deadline, recurring every year); null if that date does not exist every year:
     * 31 April, 30 February, or 29 February, which a non-leap year would otherwise move to 1 March.
     */
    public static function tryFrom(int $day, int $month): ?self
    {
        // 2001 is a non-leap year: checkdate() there accepts exactly the dates every year has.
        return checkdate($month, $day, 2001) ? new self($month, $day) : null;
    }

    /** Whether both ends of a day/month range are dates every year has (see tryFrom()). */
    public static function isValidRange(int $startDay, int $startMonth, int $endDay, int $endMonth): bool
    {
        return self::tryFrom($startDay, $startMonth) !== null && self::tryFrom($endDay, $endMonth) !== null;
    }

    public function toString(): string
    {
        return \sprintf('%02d-%02d', $this->month, $this->day);
    }
}
