<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivitySlot;
use App\Model\ActivitySubmissionSlot;
use App\Repository\ActivitySlotRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The persisted identity of the slots something was recorded for (ActivitySlot). Two ways in, never mixed:
 *
 * - find() for whoever only reads (rendering, resolving a slot, progress): it never creates a row;
 * - findOrCreate() for whoever records something for the slot (an upload, «marcar como hecha», opening a draft): the row the first
 *   time, persisted (the caller flushes, with what it records).
 *
 * The rows created and not yet flushed are kept, so that two things recorded for the same slot in one request share one row.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class ActivitySlots implements ResetInterface
{
    /** @var array<string, ActivitySlot> created in this unit of work, by "activity|cycle|key" — what find() cannot see before the flush */
    private array $pending = [];

    public function __construct(
        private readonly ActivitySlotRepository $slots,
        private readonly EntityManagerInterface $em,
    ) {}

    public function find(Activity $activity, ActivitySubmissionSlot $slot, int $cycleYear): ?ActivitySlot
    {
        return $this->pending[self::pendingKey($activity, $cycleYear, $slot->key())] ?? $this->slots->findByKey($activity, $cycleYear, $slot->key());
    }

    public function findOrCreate(Activity $activity, ActivitySubmissionSlot $slot, int $cycleYear): ActivitySlot
    {
        $found = $this->find($activity, $slot, $cycleYear);
        if ($found !== null) {
            return $found;
        }

        $created = new ActivitySlot($activity, $cycleYear, $slot->profile, $slot->listItem, $slot->nameListItem, $slot->teacher, $slot->combination, $slot->key());
        $this->em->persist($created);

        return $this->pending[self::pendingKey($activity, $cycleYear, $slot->key())] = $created;
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    private static function pendingKey(Activity $activity, int $cycleYear, string $slotKey): string
    {
        return spl_object_id($activity) . '|' . $cycleYear . '|' . $slotKey;
    }
}
