<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\NonWorkingDay;
use App\Repository\AcademicYearRepository;
use App\Repository\NonWorkingDayRepository;
use App\Service\NonWorkingDayIcsImporter;
use App\Tests\Integration\RepositoryTestCase;

final class NonWorkingDayIcsImporterTest extends RepositoryTestCase
{
    private NonWorkingDayIcsImporter $importer;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var NonWorkingDayIcsImporter $importer */
        $importer       = self::getContainer()->get(NonWorkingDayIcsImporter::class);
        $this->importer = $importer;
    }

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function icsFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'holidays_ics_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        return $path;
    }

    /** A minimal, valid single-event VCALENDAR body. */
    private function icsWithOneEvent(string $date, string $summary): string
    {
        return "BEGIN:VCALENDAR\r\n"
            . "VERSION:2.0\r\n"
            . "PRODID:-//Test//Test//EN\r\n"
            . "BEGIN:VEVENT\r\n"
            . "UID:1@example.com\r\n"
            . "DTSTAMP:20250101T000000Z\r\n"
            . "DTSTART;VALUE=DATE:{$date}\r\n"
            . "SUMMARY:{$summary}\r\n"
            . "END:VEVENT\r\n"
            . "END:VCALENDAR\r\n";
    }

    public function testImportsAnEventAsANonWorkingDay(): void
    {
        $centre = $this->centre();
        $year   = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $this->persist($centre, $year);

        $path  = $this->icsFile($this->icsWithOneEvent('20251012', 'Fiesta nacional'));
        $stats = $this->importer->import($path, $year);

        self::assertSame(1, $stats['new']);
        self::assertSame(0, $stats['existing']);

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years        = self::getContainer()->get(AcademicYearRepository::class);
        $reloadedYear = $years->findById($year->getId()->toRfc4122());
        self::assertNotNull($reloadedYear);
        /** @var NonWorkingDayRepository $days */
        $days = self::getContainer()->get(NonWorkingDayRepository::class);
        $all  = $days->findByAcademicYearOrdered($reloadedYear);
        self::assertCount(1, $all);
        self::assertSame('2025-10-12', $all[0]->getDate()->format('Y-m-d'));
        self::assertSame('Fiesta nacional', $all[0]->getDescription());
    }

    /** @return iterable<string, array{string, string, list<string>}> DTSTART, DTEND → the days saved */
    public static function severalDays(): iterable
    {
        // 23 December 2026 is a Wednesday; the end is not included.
        yield 'whole days, without the weekend' => ['DTSTART;VALUE=DATE:20261223', 'DTEND;VALUE=DATE:20261230', ['2026-12-23', '2026-12-24', '2026-12-25', '2026-12-28', '2026-12-29']];
        yield 'one day'                         => ['DTSTART;VALUE=DATE:20261208', 'DTEND;VALUE=DATE:20261209', ['2026-12-08']];
        yield 'one day, a Saturday'             => ['DTSTART;VALUE=DATE:20270501', 'DTEND;VALUE=DATE:20270502', ['2027-05-01']];
        yield 'with times'                      => ['DTSTART:20261208T000000', 'DTEND:20261210T000000', ['2026-12-08', '2026-12-09']];
        yield 'an end before the start'         => ['DTSTART;VALUE=DATE:20261208', 'DTEND;VALUE=DATE:20261201', ['2026-12-08']];
    }

    /** @param list<string> $expected */
    #[\PHPUnit\Framework\Attributes\DataProvider('severalDays')]
    public function testImportsEveryDayOfAnEvent(string $start, string $end, array $expected): void
    {
        $centre = $this->centre();
        $year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $this->persist($centre, $year);

        $ics   = str_replace('DTSTART;VALUE=DATE:20261223', $start . "\r\n" . $end, $this->icsWithOneEvent('20261223', 'Vacaciones'));
        $stats = $this->importer->import($this->icsFile($ics), $year);

        self::assertSame(\count($expected), $stats['new']);
        /** @var NonWorkingDayRepository $days */
        $days = self::getContainer()->get(NonWorkingDayRepository::class);
        self::assertSame($expected, array_map(static fn (NonWorkingDay $d): string => $d->getDate()->format('Y-m-d'), $days->findByAcademicYearOrdered($year)));
    }

    public function testDoesNotDuplicateAnAlreadyRegisteredDate(): void
    {
        $centre   = $this->centre();
        $year     = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $existing = (new NonWorkingDay())->setDate(new \DateTimeImmutable('2025-10-12'))->setAcademicYear($year);
        $this->persist($centre, $year, $existing);

        $path  = $this->icsFile($this->icsWithOneEvent('20251012', 'Fiesta nacional'));
        $stats = $this->importer->import($path, $year);

        self::assertSame(0, $stats['new']);
        self::assertSame(1, $stats['existing']);
    }
}
