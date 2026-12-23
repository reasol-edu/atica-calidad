<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;

/**
 * What config/packages/scheduler.yaml sets on the worker's schedule (src/Schedule.php only lists the jobs): that it keeps its state, so a
 * restarted worker carries on where the previous one stopped, and that a job missed while the worker was down runs once.
 */
final class ScheduleConfigurationTest extends KernelTestCase
{
    public function testTheScheduleKeepsItsStateAndRunsAMissedJobOnlyOnce(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get('scheduler.provider.default');

        self::assertInstanceOf(Schedule::class, $schedule);
        self::assertNotNull($schedule->getState(), 'The schedule is stateful.');
        self::assertTrue($schedule->shouldProcessOnlyLastMissedRun());
        self::assertGreaterThan(5, \count($schedule->getRecurringMessages()), 'The jobs of src/Schedule.php are in it.');
    }

    /**
     * A job whose handler was renamed, moved out of src/MessageHandler/ or lost its #[AsMessageHandler] would be sent every time and
     * answered by nobody (the worker only logs it): every message of the schedule must have exactly one handler.
     */
    public function testEveryScheduledMessageHasExactlyOneHandler(): void
    {
        self::bootKernel();
        $schedule = self::getContainer()->get('scheduler.provider.default');
        self::assertInstanceOf(Schedule::class, $schedule);
        $locator = self::getContainer()->get('messenger.bus.default.messenger.handlers_locator');
        self::assertInstanceOf(HandlersLocatorInterface::class, $locator);

        $now = new \DateTimeImmutable();
        foreach ($schedule->getRecurringMessages() as $recurring) {
            $context  = new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), $now);
            $messages = iterator_to_array($recurring->getMessages($context), false);
            self::assertNotSame([], $messages, 'The recurring message «' . $recurring->getId() . '» produces no message.');
            foreach ($messages as $message) {
                $handlers = iterator_to_array($locator->getHandlers(new Envelope($message)), false);
                self::assertCount(1, $handlers, 'The scheduled «' . $message::class . '» must have exactly one handler.');
            }
        }
    }
}
