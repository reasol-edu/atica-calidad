<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivitySlot;
use App\Model\ActivitySubmissionSlot;
use App\Repository\ActivitySlotRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The persisted identity of the slots something was recorded for (ActivitySlot). Two ways in, never mixed:
 *
 * - find() for whoever only reads (rendering, resolving a slot, progress): it never creates a row;
 * - findOrCreate() for whoever records something for the slot (an upload, opening or delivering a form): the row the first time.
 *
 * findOrCreate() writes the row AT ONCE, not with the caller's flush: two first deliveries of the same slot at the same time (two
 * holders of a profile, a form sent twice) would otherwise both insert it, and the second flush would fail on the unique key and
 * close the entity manager. Here the insert runs in a savepoint of its own; the one that loses the race gets the unique-key error,
 * which only rolls back that savepoint, and reads the row the other one wrote.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class ActivitySlots implements ResetInterface
{
    /**
     * The slots of each occurrence already read, by "activity|cycle" then slot key: ONE query per occurrence however many slots are
     * looked up (a bulk upload, a page of submissions). Forgotten on every flush (a slot may have gone, ActivitySlotCleanupListener)
     * and between requests.
     *
     * @var array<string, array<string, ActivitySlot>>
     */
    private array $byOccurrence = [];

    public function __construct(
        private readonly ActivitySlotRepository $slots,
        private readonly EntityManagerInterface $em,
    ) {}

    public function find(Activity $activity, ActivitySubmissionSlot $slot, int $cycleYear): ?ActivitySlot
    {
        $occurrence = $activity->getId()->toRfc4122() . '|' . $cycleYear;
        if (!isset($this->byOccurrence[$occurrence])) {
            $this->byOccurrence[$occurrence] = [];
            foreach ($this->slots->findByActivityCycle($activity, $cycleYear) as $found) {
                $this->byOccurrence[$occurrence][$found->getSlotKey()] = $found;
            }
        }

        return $this->byOccurrence[$occurrence][$slot->key()] ?? null;
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->byOccurrence = [];
    }

    /** The activity and whatever the slot names must already be in the database (they always are: the slot is worked out from them). */
    public function findOrCreate(Activity $activity, ActivitySubmissionSlot $slot, int $cycleYear): ActivitySlot
    {
        $found = $this->find($activity, $slot, $cycleYear);
        if ($found !== null) {
            return $found;
        }

        $connection = $this->em->getConnection();
        try {
            $connection->transactional(function () use ($connection, $activity, $slot, $cycleYear): void {
                $id = Uuid::v7();
                $connection->insert('activity_slot', [
                    'id'           => $id,
                    'activity_id'  => $activity->getId(),
                    'cycle_year'   => $cycleYear,
                    'profile_id'   => $slot->profile->getId(),
                    'list_item_id' => $slot->listItem?->getId(),
                    'element_id'   => $slot->nameListItem?->getId(),
                    'teacher_id'   => $slot->teacher?->getId(),
                    'slot_key'     => $slot->key(),
                ], ['uuid', 'uuid', ParameterType::INTEGER, 'uuid', 'uuid', 'uuid', 'uuid', ParameterType::STRING]);
                foreach ($slot->combination as $position => $value) {
                    $connection->insert('activity_slot_value', [
                        'id'           => Uuid::v7(),
                        'slot_id'      => $id,
                        'position'     => $position,
                        'list_item_id' => $value->getId(),
                    ], ['uuid', 'uuid', ParameterType::INTEGER, 'uuid']);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // Another request recorded the first thing for this slot meanwhile: its row is the one.
        }

        // Straight from the database (what was read of the occurrence before did not have it), and kept with the rest.
        $created = $this->slots->findByKey($activity, $cycleYear, $slot->key())
            ?? throw new \LogicException('The slot was just written, it must be found.');
        $this->byOccurrence[$activity->getId()->toRfc4122() . '|' . $cycleYear][$slot->key()] = $created;

        return $created;
    }
}
