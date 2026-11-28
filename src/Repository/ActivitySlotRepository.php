<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\ActivitySlot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ActivitySlot>
 */
class ActivitySlotRepository extends ServiceEntityRepository
{
    use TrashQueryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivitySlot::class);
    }

    /**
     * Every slot of an occurrence of the activity, with its values (one query).
     *
     * @return list<ActivitySlot>
     */
    public function findByActivityCycle(Activity $activity, int $cycleYear): array
    {
        /** @var list<ActivitySlot> */
        return $this->createQueryBuilder('s')
            ->leftJoin('s.values', 'v')->addSelect('v')
            ->where('s.activity = :activity')
            ->andWhere('s.cycleYear = :cycle')
            ->setParameter('activity', $activity->getId(), 'uuid')
            ->setParameter('cycle', $cycleYear)
            ->getQuery()
            ->getResult();
    }

    public function findByKey(Activity $activity, int $cycleYear, string $slotKey): ?ActivitySlot
    {
        /** @var ActivitySlot|null */
        return $this->createQueryBuilder('s')
            ->where('s.activity = :activity')
            ->andWhere('s.cycleYear = :cycle')
            ->andWhere('s.slotKey = :key')
            ->setParameter('activity', $activity->getId(), 'uuid')
            ->setParameter('cycle', $cycleYear)
            ->setParameter('key', $slotKey)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * What every slot of the centre names — its profile, its subprofile, its element and the values of its combination —, as scalars
     * (one row per slot and value; $value null for a slot without dimensions): what DeletionBlockers reads to tell which slots a
     * deletion would leave pointing at nothing.
     *
     * @return list<array{slot: mixed, profile: mixed, item: mixed, element: mixed, value: mixed}>
     */
    public function findReferencesByCentre(\App\Entity\EducationalCentre $centre): array
    {
        // With the trash in: the slots of an activity in the trash still name what they name, with real foreign keys.
        /** @var list<array{slot: mixed, profile: mixed, item: mixed, element: mixed, value: mixed}> */
        return $this->withTrash(fn (): array => $this->createQueryBuilder('s')
            ->select('s.id AS slot', 'IDENTITY(s.profile) AS profile', 'IDENTITY(s.listItem) AS item', 'IDENTITY(s.element) AS element', 'IDENTITY(v.listItem) AS value')
            ->leftJoin('s.values', 'v')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult());
    }
}
