<?php

declare(strict_types=1);

namespace App\Model;

/** What one profile or subprofile has to do (ProfileDutyReportBuilder); without $row, what everybody has to. */
final readonly class ProfileDutySection
{
    /**
     * @param array<string, non-empty-list<ProfileDuty>> $months  by «2026-10», in order (ProfileDutyReportBuilder::monthOf())
     * @param list<ProfileDuty>                          $allYear what has no date
     * @param array<string, string>                      $titles  what each month is called
     */
    public function __construct(
        public ?ProfileAssignmentRow $row,
        public array $months,
        public array $allYear,
        public array $titles,
    ) {}

    public function isEmpty(): bool
    {
        return $this->months === [] && $this->allYear === [];
    }
}
