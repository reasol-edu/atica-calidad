<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AcademicYear;
use App\Entity\NonWorkingDay;
use App\Repository\NonWorkingDayRepository;
use Doctrine\ORM\EntityManagerInterface;
use ICal\Event;
use ICal\ICal;

class NonWorkingDayIcsImporter
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly NonWorkingDayRepository $nonWorkingDays,
    ) {}

    /** @return array{new: int, existing: int} */
    public function import(string $filePath, AcademicYear $year): array
    {
        $iCal = new ICal($filePath);

        $new      = 0;
        $existing = 0;
        $seen     = [];

        foreach ($iCal->events() as $event) {
            if (!$event instanceof Event) {
                continue;
            }

            $eventDesc   = $event->description ?? '';
            $description = trim($eventDesc !== '' ? $eventDesc : $event->summary);

            foreach ($this->daysOf($iCal, $event) as $date) {
                $dateKey = $date->format('Y-m-d');

                if (isset($seen[$dateKey]) || $this->nonWorkingDays->findByAcademicYearAndDate($year, $date) !== null) {
                    $existing++;
                    continue;
                }

                $seen[$dateKey] = true;

                $nonWorkingDay = (new NonWorkingDay())
                    ->setDate($date)
                    ->setDescription($description !== '' ? $description : null)
                    ->setAcademicYear($year);

                $this->em->persist($nonWorkingDay);
                $new++;
            }
        }

        $this->em->flush();

        return ['new' => $new, 'existing' => $existing];
    }

    /**
     * The days an event takes. In iCalendar the end is not included: «from the 23rd to the 7th» ends on the 8th (or at midnight). Of one of
     * several days the weekends are left out: they are non-working already.
     *
     * @return list<\DateTimeImmutable>
     */
    private function daysOf(ICal $iCal, Event $event): array
    {
        // An event without a readable start date has no day to add.
        $startsAt = $this->read($iCal, $event->dtstart);
        if ($startsAt === null) {
            return [];
        }

        $first  = $startsAt->setTime(0, 0);
        $endsAt = $this->read($iCal, $event->dtend) ?? $startsAt;
        $last   = $endsAt > $startsAt ? $endsAt->modify('-1 second')->setTime(0, 0) : $first;
        // A course does not last more than a year: a badly closed event does not fill the database.
        $last = min($last, $first->modify('+1 year'));

        $days = [];
        for ($day = $first; $day <= $last; $day = $day->modify('+1 day')) {
            if ($first == $last || (int) $day->format('N') < 6) {
                $days[] = $day;
            }
        }

        return $days;
    }

    private function read(ICal $iCal, mixed $value): ?\DateTimeImmutable
    {
        // The parser answers false for a date it cannot read.
        $read = \is_string($value) && $value !== '' ? $iCal->iCalDateToDateTime($value) : false;
        if ($read === false) {
            return null;
        }
        $timezone = new \DateTimeZone(date_default_timezone_get());

        // A day without a time is not an instant: its time zone is not converted.
        return preg_match('/\d{8}T\d{6}/', $value) === 1
            ? \DateTimeImmutable::createFromMutable($read)->setTimezone($timezone)
            : new \DateTimeImmutable($read->format('Y-m-d'), $timezone);
    }
}
