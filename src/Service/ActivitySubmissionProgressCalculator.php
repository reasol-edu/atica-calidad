<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\Document;
use App\Model\ActivitySubmissionProgress;
use App\Model\ActivitySubmissionSlot;
use App\Repository\DocumentRepository;
use Symfony\Component\Clock\ClockInterface;

/**
 * An activity's overall submission progress (see ActivitySubmissionProgress) for its current
 * occurrence. Meant for a whole page of activity cards at once, so it doesn't resolve slot by
 * slot (ActivitySubmissionSlotBuilder::resolveSlot(), one query each): it loads the folder's
 * submissions for this academic year in one query and pairs them with the slots in memory, with
 * the very same matching rule — upload profile/subprofile and name, plus the first uploader for a
 * slot assigned to one specific teacher.
 */
final class ActivitySubmissionProgressCalculator
{
    public function __construct(
        private readonly ActivityCompletionChecker $completion,
        private readonly ActivityDeadlineChecker $deadline,
        private readonly DocumentRepository $documents,
        private readonly ActivitySubmissionSlotBuilder $slotBuilder,
        private readonly ClockInterface $clock,
        private readonly ActivityPeriods $periods,
    ) {}

    /**
     * The submissions of the folders and cycles loaded by preload(), by «folder id|cycle» and then by the key of the slot they were
     * delivered for. Only what preload() left: it is dropped by forget(), so nothing here outlives the page that asked for it.
     *
     * @var array<string, array<string, Document>>
     */
    private array $preloaded = [];

    /**
     * How many submissions the activity expects in its current period (what ActivitySubmissionProgress::$total says), without reading
     * a single document. Null for an activity without a folder.
     */
    public function expectedSlots(Activity $activity): ?int
    {
        return $activity->getFolder() === null ? null : \count($this->slotsOf($activity));
    }

    /**
     * Loads, in one query, the submissions that forActivity() will read for each of these activities: call it before walking a list
     * of activities, and forget() when done. Without it each activity costs a query.
     *
     * @param iterable<Activity> $activities
     */
    public function preload(iterable $activities): void
    {
        /** @var array<string, array<int, true>> $wanted */
        $wanted = [];
        foreach ($activities as $activity) {
            $folder = $activity->getFolder();
            if ($folder === null) {
                continue;
            }
            foreach ($this->slotsOf($activity) as $slot) {
                $wanted[$folder->getId()->toRfc4122()][$this->slotBuilder->cycleKeyFor($activity, $slot)] = true;
            }
        }
        if ($wanted === []) {
            return;
        }

        $cyclesByFolder = array_map(static fn (array $cycles): array => array_keys($cycles), $wanted);
        // A cycle with nothing delivered must be known too (an empty list), or it would be asked again.
        foreach ($cyclesByFolder as $folderId => $cycles) {
            foreach ($cycles as $cycle) {
                $this->preloaded[$folderId . '|' . $cycle] = [];
            }
        }
        foreach ($this->documents->findSubmissionsWithRevisionsForFolders($cyclesByFolder) as $document) {
            $key = $document->getFolder()->getId()->toRfc4122() . '|' . $document->getActivityCycleYear();
            // The query crosses folders and cycles: keep only the pairs that were asked for.
            if (!isset($this->preloaded[$key])) {
                continue;
            }
            $slotKey = $document->getActivitySlot()?->getSlotKey();
            if ($slotKey !== null) {
                $this->preloaded[$key][$slotKey] ??= $document;
            }
        }
    }

    /** Drops what preload() loaded. */
    public function forget(): void
    {
        $this->preloaded = [];
    }

    /**
     * The slots whose progress counts: all of the activity's, or with a dimension with dates only those of the period that matters now
     * (the one open, else the next): «1ª: 12/40».
     *
     * @return list<ActivitySubmissionSlot>
     */
    private function slotsOf(Activity $activity): array
    {
        $slots  = array_values($this->completion->getAllSlots($activity));
        $period = $this->periods->current($activity);
        if ($period !== null) {
            $slots = array_values(array_filter($slots, static fn (ActivitySubmissionSlot $s): bool => $s->deadlineItem($activity) === $period));
        }

        return $slots;
    }

    /** Null for an activity without a folder: there's nothing to submit. */
    public function forActivity(Activity $activity): ?ActivitySubmissionProgress
    {
        $folder = $activity->getFolder();
        if ($folder === null) {
            return null;
        }

        $slots  = $this->slotsOf($activity);
        $period = $this->periods->current($activity);

        // One query per distinct cycle (none if preload() already brought them): a list element with its own deadline override can
        // belong to a different academic-year occurrence than the activity's own (see ActivityDeadlineChecker).
        // The documents of a cycle by the key of the slot they were delivered for (the first one, as resolveSlot() takes it).
        /** @var array<int, array<string, Document>> $byCycle */
        $byCycle = [];
        foreach ($slots as $slot) {
            $cycle = $this->slotBuilder->cycleKeyFor($activity, $slot);
            if (isset($byCycle[$cycle])) {
                continue;
            }
            $key = $folder->getId()->toRfc4122() . '|' . $cycle;
            if (isset($this->preloaded[$key])) {
                // Read once and dropped: a later read (after an action changed a delivery) asks the database again.
                $byCycle[$cycle] = $this->preloaded[$key];
                unset($this->preloaded[$key]);
            } else {
                $byCycle[$cycle] = [];
                foreach ($this->documents->findSubmissionsWithRevisions($folder, $cycle) as $document) {
                    $slotKey = $document->getActivitySlot()?->getSlotKey();
                    if ($slotKey !== null) {
                        $byCycle[$cycle][$slotKey] ??= $document;
                    }
                }
            }
        }

        $now   = $this->clock->now();
        $total = $delivered = $accepted = $inReview = $rejected = $overdue = 0;
        foreach ($slots as $slot) {
            ++$total;
            $document = $byCycle[$this->slotBuilder->cycleKeyFor($activity, $slot)][$slot->key()] ?? null;
            $pending  = $document === null || (!$document->isPendingApproval() && $document->getActiveRevision() === null);
            if ($pending && $now > $this->deadline->currentCycleEndDate($activity, $slot->deadlineItem($activity))) {
                ++$overdue;
            }
            if ($document === null) {
                continue;
            }
            ++$delivered;
            match (true) {
                $document->isPendingApproval()          => ++$inReview,
                $document->getActiveRevision() !== null => ++$accepted,
                default                                 => ++$rejected,
            };
        }

        return new ActivitySubmissionProgress($total, $delivered, $accepted, $inReview, $rejected, $overdue, $period?->getName());
    }

}
