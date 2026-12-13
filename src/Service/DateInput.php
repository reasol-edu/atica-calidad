<?php

declare(strict_types=1);

namespace App\Service;

/**
 * The dates typed by whoever uses the application in filters and ranges: only the formats of the browser's own fields
 * (`date` → «2026-12-10», `datetime-local` → «2026-12-10T09:30», with optional seconds), in the application's time zone. Any other
 * text («tomorrow», «+1 week»…) is discarded instead of interpreted.
 *
 * For the «until» of a filter on a date and time, {@see exclusiveEnd()} gives the first instant that is already outside, to compare
 * with `<`: so «until the 10th» includes the whole 10th and «until 10:30» that whole minute (with `<=` its seconds were lost).
 */
final class DateInput
{
    /** Format => span that a value written like that covers (for the exclusive end). */
    private const array FORMATS = [
        '!Y-m-d'        => '+1 day',
        '!Y-m-d\TH:i'   => '+1 minute',
        '!Y-m-d\TH:i:s' => '+1 second',
        '!Y-m-d H:i'    => '+1 minute',
        '!Y-m-d H:i:s'  => '+1 second',
    ];

    /** The instant the text gives (the start of the day or minute written), or null if it is not a valid date. */
    public static function parse(?string $raw): ?\DateTimeImmutable
    {
        return self::read($raw)[0] ?? null;
    }

    /** The first instant after what was written (the next day, the next minute…), or null if it is not a valid date. */
    public static function exclusiveEnd(?string $raw): ?\DateTimeImmutable
    {
        $read = self::read($raw);

        return $read === null ? null : $read[0]->modify($read[1]);
    }

    /** @return array{0: \DateTimeImmutable, 1: string}|null */
    private static function read(?string $raw): ?array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        foreach (self::FORMATS as $format => $span) {
            $date = \DateTimeImmutable::createFromFormat($format, $raw);
            // createFromFormat accepts overflows («2026-02-31» → 3 March): it only counts if writing it back gives the same text.
            if ($date !== false && $date->format(substr($format, 1)) === $raw) {
                return [$date, $span];
            }
        }

        return null;
    }
}
