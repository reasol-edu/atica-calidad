<?php

declare(strict_types=1);

namespace App;

use App\Message\CreateAutomaticBackupMessage;
use App\Message\HeartbeatMessage;
use App\Message\IndexPendingDocumentFilesMessage;
use App\Message\PurgeActivityLogMessage;
use App\Message\PurgeEmailNotificationLogMessage;
use App\Message\PurgePendingImportsMessage;
use App\Message\PurgeTrashMessage;
use App\Message\ReadScannedDocumentFilesMessage;
use App\Message\SendDocumentNextReviewReminderMessage;
use App\Message\SealIntegrityChainsMessage;
use App\Message\SendDocumentReviewDigestMessage;
use App\Message\SendPendingActivityReminderMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule as SymfonySchedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;
use Symfony\Contracts\Cache\CacheInterface;

#[AsSchedule]
class Schedule implements ScheduleProviderInterface
{
    public function __construct(
        private CacheInterface $cache,
    ) {
    }

    public function getSchedule(): SymfonySchedule
    {
        return (new SymfonySchedule())
            ->add(
                // Proves the worker is alive (Administración → Estado del sistema).
                RecurringMessage::every('5 minutes', new HeartbeatMessage()),
            )
            ->add(
                // Reads the text of stored files that are not in the search yet (all of them after the first update, then only what a
                // worker missed). Costs one cheap query when there is nothing to do.
                RecurringMessage::every('2 minutes', new IndexPendingDocumentFilesMessage()),
            )
            ->add(
                // One minute of OCR on scanned documents, then back to the queue: a long scan is read over several turns so it never
                // holds the worker (e-mails, backups, heartbeat). Does nothing unless the administrator turned OCR on and installed it.
                RecurringMessage::every('2 minutes', new ReadScannedDocumentFilesMessage()),
            )
            ->add(
                // An import file that was not confirmed (personal data: the teachers' list) expires after an hour: it is deleted
                // without waiting for another import. Costs one directory read when there is nothing to delete.
                RecurringMessage::every('15 minutes', new PurgePendingImportsMessage()),
            )
            ->add(
                // The optional integrity chain: seals what is in force without a seal and, if configured, has it timestamped. Before
                // the backup, so the copy holds the night's links. Does nothing where the chain is off.
                RecurringMessage::cron('0 2 * * *', new SealIntegrityChainsMessage()),
            )
            ->add(
                // Before the purges (03:30–04:00) so the copy still holds what they are about to delete. It does nothing
                // unless the global setting backup.auto_policy is not "off".
                RecurringMessage::cron('30 2 * * *', new CreateAutomaticBackupMessage()),
            )
            ->add(
                RecurringMessage::cron('30 3 * * 0', new PurgeEmailNotificationLogMessage()),
            )
            ->add(
                RecurringMessage::cron('45 3 * * 0', new PurgeActivityLogMessage()),
            )
            ->add(
                RecurringMessage::cron('0 4 * * *', new PurgeTrashMessage()),
            )
            ->add(
                // Runs every day; the handler itself skips a centre entirely on a weekend or one
                // of its declared non-working days (NonWorkingDayChecker), since holidays are
                // centre/academic-year-specific and can't be expressed in a single cron expression.
                RecurringMessage::cron('0 7 * * *', new SendPendingActivityReminderMessage()),
            )
            ->add(
                // 15 min after the activity reminder — same daily cadence, own cron entry.
                RecurringMessage::cron('15 7 * * *', new SendDocumentReviewDigestMessage()),
            )
            ->add(
                // Daily too, but the handler only sends on each centre's first working day of the
                // week: a weekly digest of documents whose next review is overdue or coming up.
                RecurringMessage::cron('30 7 * * *', new SendDocumentNextReviewReminderMessage()),
            )
            ->stateful($this->cache)
            ->processOnlyLastMissedRun(true)
        ;
    }
}
