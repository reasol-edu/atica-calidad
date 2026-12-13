<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\EducationalCentre;
use App\Entity\EmailNotificationLog;
use App\Repository\EmailNotificationLogRepository;
use App\Tests\Integration\RepositoryTestCase;

final class EmailNotificationLogRepositoryTest extends RepositoryTestCase
{
    private function log(EducationalCentre $centre, string $sentAt): EmailNotificationLog
    {
        return new EmailNotificationLog($centre, null, 'Ana', 'password_reset', 'Asunto', true, null, new \DateTimeImmutable($sentAt));
    }

    private function repo(): EmailNotificationLogRepository
    {
        /** @var EmailNotificationLogRepository $repo */
        $repo = self::getContainer()->get(EmailNotificationLogRepository::class);

        return $repo;
    }

    /** «Until 10:30» takes in the seconds of that minute, and «until the 10th» the whole 10th. */
    public function testTheUntilDateTakesInEverythingWritten(): void
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->persist(
            $centre,
            $this->log($centre, '2026-12-10 10:30:40'),
            $this->log($centre, '2026-12-10 23:59:59'),
            $this->log($centre, '2026-12-11 00:00:00'),
        );

        self::assertCount(1, $this->repo()->createFilteredQuery($centre, ['dateTo' => '2026-12-10T10:30'])->getResult());
        self::assertCount(2, $this->repo()->createFilteredQuery($centre, ['dateTo' => '2026-12-10'])->getResult());
    }

    public function testADateThatIsNotInTheBrowsersFormatIsIgnored(): void
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->persist($centre, $this->log($centre, '2026-01-01 10:00:00'), $this->log($centre, '2026-12-01 10:00:00'));

        foreach (['tomorrow', '+1 week', '2026-02-31'] as $text) {
            self::assertCount(2, $this->repo()->createFilteredQuery($centre, ['dateFrom' => $text, 'dateTo' => $text])->getResult(), $text);
        }
    }
}
