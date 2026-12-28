<?php

declare(strict_types=1);

namespace App\Model;

/** What one profile or subprofile has to do (ProfileDutyReportBuilder); without $row, what everybody has to. */
final readonly class ProfileDutySection
{
    /**
     * @param array<string, non-empty-list<ProfileDuty>> $months  by «2026-09», in order
     * @param list<ProfileDuty>                          $allYear what has no date
     */
    public function __construct(
        public ?ProfileAssignmentRow $row,
        public array $months,
        public array $allYear,
    ) {}

    public function isEmpty(): bool
    {
        return $this->months === [] && $this->allYear === [];
    }
}
