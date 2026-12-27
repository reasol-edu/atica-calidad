<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Service\AcademicYearActivator;
use App\Tests\Integration\RepositoryTestCase;

final class AcademicYearActivatorTest extends RepositoryTestCase
{
    public function testItDoesNothingIfAnotherYearWasActivatedMeanwhile(): void
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        [$first, $second, $third] = array_map(
            static fn (string $name): AcademicYear => (new AcademicYear())->setName($name)->setEducationalCentre($centre),
            ['2025-2026', '2026-2027', '2027-2028'],
        );
        $centre->setActiveAcademicYear($first);
        $this->persist($centre, $first, $second, $third);
        $activator = self::getContainer()->get(AcademicYearActivator::class);
        self::assertInstanceOf(AcademicYearActivator::class, $activator);

        // Someone else, in another request: the object in memory still says the first one.
        $this->em->createQuery('UPDATE ' . EducationalCentre::class . ' c SET c.activeAcademicYear = :year')->setParameter('year', $second->getId(), 'uuid')->execute();

        self::assertNull($activator->activate($centre, $third));
        $this->em->refresh($centre);
        self::assertSame($second, $centre->getActiveAcademicYear());
        self::assertSame(0, $activator->activate($centre, $third));
        self::assertSame($third, $centre->getActiveAcademicYear());
    }
}
