<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\DateInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The dates of the filters: only the formats of the browser's fields, and an «until» that covers what was written. */
final class DateInputTest extends TestCase
{
    public function testADateIsTheStartOfThatDay(): void
    {
        self::assertSame('2026-12-10 00:00:00', DateInput::parse('2026-12-10')?->format('Y-m-d H:i:s'));
    }

    public function testADateTimeFromTheBrowserIsThatMinute(): void
    {
        self::assertSame('2026-12-10 10:30:00', DateInput::parse('2026-12-10T10:30')?->format('Y-m-d H:i:s'));
    }

    public function testSecondsAndASpaceInsteadOfTheTAreAccepted(): void
    {
        self::assertSame('2026-12-10 10:30:15', DateInput::parse('2026-12-10T10:30:15')?->format('Y-m-d H:i:s'));
        self::assertSame('2026-03-01 00:00:00', DateInput::parse('2026-03-01 00:00:00')?->format('Y-m-d H:i:s'));
    }

    public function testTheExclusiveEndCoversTheWholeDayMinuteOrSecondWritten(): void
    {
        self::assertSame('2026-12-11 00:00:00', DateInput::exclusiveEnd('2026-12-10')?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-10 10:31:00', DateInput::exclusiveEnd('2026-12-10T10:30')?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-10 10:30:16', DateInput::exclusiveEnd('2026-12-10T10:30:15')?->format('Y-m-d H:i:s'));
    }

    /** @return iterable<string, array{string|null}> */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'null' => [null];
        yield 'text' => ['no es una fecha'];
        yield 'relative' => ['tomorrow'];
        yield 'offset' => ['+1 week'];
        yield 'a day that does not exist' => ['2026-02-31'];
        yield 'an hour that does not exist' => ['2026-12-10T25:00'];
        yield 'Spanish format' => ['10/12/2026'];
    }

    #[DataProvider('invalid')]
    public function testAnythingElseIsDiscarded(?string $raw): void
    {
        self::assertNull(DateInput::parse($raw));
        self::assertNull(DateInput::exclusiveEnd($raw));
    }
}
