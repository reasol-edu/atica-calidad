<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Form;

use App\Service\Form\FieldType;
use App\Service\Form\FormDeliveredRows;
use PHPUnit\Framework\TestCase;

final class FieldTypeTest extends TestCase
{
    public function testReadsTheTypeOfAFieldOrColumn(): void
    {
        self::assertSame(FieldType::Calculated, FieldType::of(['fieldType' => 'calculated']));
        self::assertSame(FieldType::MultiChoice, FieldType::of(['fieldType' => 'multichoice']));
    }

    public function testAMissingOrUnknownTypeIsNone(): void
    {
        self::assertNull(FieldType::of([]));
        self::assertNull(FieldType::of(['fieldType' => 'signature']));
        self::assertNull(FieldType::of(['fieldType' => 3]));
    }

    public function testNumericAndDeliveredTypes(): void
    {
        $numeric   = array_filter(FieldType::cases(), static fn (FieldType $t): bool => $t->isNumeric());
        $delivered = array_filter(FieldType::cases(), static fn (FieldType $t): bool => $t->isDelivered());

        self::assertSame(['number', 'calculated', 'scale'], array_values(array_map(static fn (FieldType $t): string => $t->value, $numeric)));
        self::assertSame(['short', 'long', 'number', 'date', 'time', 'bool'], array_values(array_map(static fn (FieldType $t): string => $t->value, $delivered)));
    }

    public function testTheColumnThatShowsAFieldOfADelivery(): void
    {
        self::assertSame(FieldType::Number, FormDeliveredRows::columnTypeFor(FieldType::Scale));
        self::assertSame(FieldType::Short, FormDeliveredRows::columnTypeFor(FieldType::MultiChoice));
        self::assertSame(FieldType::Date, FormDeliveredRows::columnTypeFor(FieldType::Date));
        self::assertNull(FormDeliveredRows::columnTypeFor(FieldType::Attachment));
        self::assertNull(FormDeliveredRows::columnTypeFor(null));
    }
}
