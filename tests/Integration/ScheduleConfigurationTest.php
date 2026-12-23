<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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
}
