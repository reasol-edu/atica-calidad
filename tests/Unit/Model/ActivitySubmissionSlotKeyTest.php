<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Model\ActivitySubmissionSlot;
use PHPUnit\Framework\TestCase;

/**
 * What a slot key («profile:element:named after:teacher[:combination]», ActivitySubmissionSlot::key()) is read back as by
 * DeletionBlockers: the profile it is owed by, and every list item it names — what a form, a draft too, would be left without.
 */
final class ActivitySubmissionSlotKeyTest extends TestCase
{
    private const string PROFILE = '01a221f4-0000-7000-8000-000000000001';
    private const string ELEMENT = '01a221f4-0000-7000-8000-000000000002';
    private const string LEAF    = '01a221f4-0000-7000-8000-000000000003';
    private const string TEACHER = '01a221f4-0000-7000-8000-000000000004';
    private const string FIRST   = '01a221f4-0000-7000-8000-000000000005';
    private const string MATHS   = '01a221f4-0000-7000-8000-000000000006';

    public function testAKeyNamesItsProfile(): void
    {
        self::assertSame(self::PROFILE, ActivitySubmissionSlot::profileOf(self::PROFILE . ':::'));
        self::assertNull(ActivitySubmissionSlot::profileOf('no es una clave'));
    }

    public function testAKeyNamesItsElementTheElementItWasNamedAfterAndItsCombination(): void
    {
        $key = implode(':', [self::PROFILE, self::ELEMENT, self::LEAF, self::TEACHER, self::FIRST . '+' . self::MATHS]);

        self::assertSame([self::ELEMENT, self::LEAF, self::FIRST, self::MATHS], ActivitySubmissionSlot::listItemsOf($key), 'never the profile nor the teacher');
        self::assertSame([self::ELEMENT], ActivitySubmissionSlot::listItemsOf(self::PROFILE . ':' . self::ELEMENT . ':' . self::ELEMENT . ':'), 'each id once');
        self::assertSame([], ActivitySubmissionSlot::listItemsOf(self::PROFILE . ':::'), 'a slot of the profile itself names none');
        self::assertSame([], ActivitySubmissionSlot::listItemsOf('slot-1'), 'nor does something that is not a key');
    }
}
