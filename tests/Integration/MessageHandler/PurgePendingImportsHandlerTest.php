<?php

declare(strict_types=1);

namespace App\Tests\Integration\MessageHandler;

use App\Message\PurgePendingImportsMessage;
use App\MessageHandler\PurgePendingImportsHandler;
use App\Schedule;
use App\Service\PendingImportStore;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Scheduler\Generator\MessageContext;

/** The expired import files are deleted by the worker, without waiting for another import. */
final class PurgePendingImportsHandlerTest extends KernelTestCase
{
    public function testItDeletesTheExpiredFilesAndKeepsTheRecentOnes(): void
    {
        self::bootKernel();
        /** @var PendingImportStore $store */
        $store = self::getContainer()->get(PendingImportStore::class);

        $old = $store->directory() . '/teachers-' . $store->save(new Session(new MockArraySessionStorage()), 'teachers', 'old');
        $new = $store->directory() . '/teachers-' . $store->save(new Session(new MockArraySessionStorage()), 'teachers', 'new');
        touch($old, time() - PendingImportStore::TTL_SECONDS - 60);

        /** @var PurgePendingImportsHandler $handler */
        $handler = self::getContainer()->get(PurgePendingImportsHandler::class);
        $handler(new PurgePendingImportsMessage());

        self::assertFileDoesNotExist($old);
        self::assertFileExists($new);

        @unlink($new);
    }

    /** The worker's schedule sends the message every quarter of an hour: the file expires after an hour, so it never outlives it by much. */
    public function testTheScheduleSendsItEveryQuarterOfAnHour(): void
    {
        $triggers = [];
        foreach ((new Schedule(new ArrayAdapter()))->getSchedule()->getRecurringMessages() as $recurring) {
            $now = new \DateTimeImmutable();
            foreach ($recurring->getMessages(new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), $now)) as $message) {
                if ($message instanceof PurgePendingImportsMessage) {
                    $triggers[] = (string) $recurring->getTrigger();
                }
            }
        }

        self::assertSame(['every 15 minutes'], $triggers);
    }
}
