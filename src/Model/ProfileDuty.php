<?php

declare(strict_types=1);

namespace App\Model;

/** Something a profile has to do during the academic year (ProfileDutyReportBuilder) — never whether it is done. */
final readonly class ProfileDuty
{
    /** In the order they are listed on the same day; each is `profile_duties.kind.*` in the texts. */
    public const array KINDS = ['deliver', 'do', 'review', 'approve', 'document_review', 'action', 'indicator', 'event', 'read', 'folder'];

    public function __construct(
        /** @var value-of<self::KINDS> */
        public string $kind,
        public string $title,
        /** Which elements, period, step…; '' for nothing to add. */
        public string $detail = '',
        /** Where: category of the activity, section and folder, process. */
        public string $place = '',
        /** The day it is due; null for something of the whole year. */
        public ?\DateTimeImmutable $deadline = null,
        /** From when it can be done, if it is not the same day. */
        public ?\DateTimeImmutable $from = null,
        /** «16:00–17:00», for an event. */
        public string $time = '',
    ) {}

    /** «01/09/2026 – 30/09/2026», «12/01/2027, 16:00–17:00» or ''. */
    public function when(): string
    {
        if ($this->deadline === null) {
            return '';
        }
        $day = $this->deadline->format('d/m/Y');

        return ($this->from !== null && $this->from->format('d/m/Y') !== $day ? $this->from->format('d/m/Y') . ' – ' : '')
            . $day . ($this->time === '' ? '' : ', ' . $this->time);
    }

    public static function compare(self $a, self $b): int
    {
        return $a->deadline?->format('Y-m-d') <=> $b->deadline?->format('Y-m-d')
            ?: array_search($a->kind, self::KINDS, true) <=> array_search($b->kind, self::KINDS, true)
            ?: strnatcasecmp($a->title, $b->title)
            ?: strnatcasecmp($a->detail, $b->detail);
    }
}
