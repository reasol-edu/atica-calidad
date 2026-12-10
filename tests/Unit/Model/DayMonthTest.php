<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\DayMonth;
use PHPUnit\Framework\TestCase;

final class DayMonthTest extends TestCase
{
    public function testParsesACanonicalValue(): void
    {
        $date = DayMonth::tryParse('09-15');

        self::assertNotNull($date);
        self::assertSame(9, $date->month);
        self::assertSame(15, $date->day);
        self::assertSame('09-15', $date->toString());
    }

    public function testRejectsDatesThatDoNotExistEveryYear(): void
    {
        self::assertNull(DayMonth::tryParse('02-29'));
        self::assertNull(DayMonth::tryParse('06-31'));
    }

    /** A deadline typed in as day and month: 31 April or 29 February would otherwise move to the next month. */
    public function testTryFromAcceptsOnlyDatesEveryYearHas(): void
    {
        self::assertSame('04-30', DayMonth::tryFrom(30, 4)?->toString());
        self::assertSame('02-28', DayMonth::tryFrom(28, 2)?->toString());
        self::assertNull(DayMonth::tryFrom(31, 4));
        self::assertNull(DayMonth::tryFrom(30, 2));
        self::assertNull(DayMonth::tryFrom(29, 2));
        self::assertNull(DayMonth::tryFrom(0, 5));
        self::assertNull(DayMonth::tryFrom(1, 13));

        self::assertTrue(DayMonth::isValidRange(1, 9, 30, 6));
        self::assertFalse(DayMonth::isValidRange(1, 9, 31, 6));
    }

    public function testRejectsMalformedAndNonStringValues(): void
    {
        self::assertNull(DayMonth::tryParse('9-15'));
        self::assertNull(DayMonth::tryParse('15/09'));
        self::assertNull(DayMonth::tryParse(' 09-15'));
        self::assertNull(DayMonth::tryParse(null));
        self::assertNull(DayMonth::tryParse(915));
    }
}
