<?php

declare(strict_types=1);

namespace App\Tests\Unit\EventSubscriber;

use App\EventSubscriber\LiveUrlCleanupSubscriber;
use PHPUnit\Framework\TestCase;

/** The address of a filtered listing carries only the filters in use. */
final class LiveUrlCleanupSubscriberTest extends TestCase
{
    public function testEmptyFiltersAreDropped(): void
    {
        self::assertSame(
            '/admin/registro?userQuery=Gil&sort=createdAt',
            LiveUrlCleanupSubscriber::withoutEmptyParameters('/admin/registro?dateFrom=&dateTo=&userQuery=Gil&centreId=&actionType=&sort=createdAt'),
        );
    }

    public function testAZeroIsKeptBecauseAFilterMayMeanSomethingWithIt(): void
    {
        self::assertSame('/actividades?onlyPending=0', LiveUrlCleanupSubscriber::withoutEmptyParameters('/actividades?searchQuery=&onlyPending=0'));
    }

    public function testWithNothingLeftTheQuestionMarkGoes(): void
    {
        self::assertSame('/admin/docentes', LiveUrlCleanupSubscriber::withoutEmptyParameters('/admin/docentes?search='));
    }

    public function testOtherParametersOfThePageAreKept(): void
    {
        self::assertSame(
            '/actividades?category=c1&activity=a1&searchQuery=Ana',
            LiveUrlCleanupSubscriber::withoutEmptyParameters('/actividades?category=c1&activity=a1&searchQuery=Ana&statusFilter='),
        );
    }
}
