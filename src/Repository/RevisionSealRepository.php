<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EducationalCentre;
use App\Entity\RevisionSeal;
use App\Entity\RevisionSealTimestamp;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * The integrity chain of the centres (RevisionSeal) and its timestamps (RevisionSealTimestamp), for the screen that shows them; the
 * chain itself is written and checked by RevisionIntegrity.
 *
 * @extends ServiceEntityRepository<RevisionSeal>
 */
class RevisionSealRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RevisionSeal::class);
    }

    public function countByCentre(EducationalCentre $centre): int
    {
        return $this->count(['centre' => $centre]);
    }

    public function findLastOfCentre(EducationalCentre $centre): ?RevisionSeal
    {
        /** @var RevisionSeal|null */
        return $this->createQueryBuilder('s')
            ->where('s.centre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('s.sequence', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /** @return list<RevisionSealTimestamp> the latest first */
    public function findTimestampsOfCentre(EducationalCentre $centre, int $limit): array
    {
        /** @var list<RevisionSealTimestamp> */
        return $this->getEntityManager()->createQueryBuilder()
            ->select('t')->from(RevisionSealTimestamp::class, 't')
            ->where('t.centre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('t.sequence', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function findTimestamp(EducationalCentre $centre, string $id): ?RevisionSealTimestamp
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        /** @var RevisionSealTimestamp|null */
        return $this->getEntityManager()->createQueryBuilder()
            ->select('t')->from(RevisionSealTimestamp::class, 't')
            ->where('t.centre = :centre')
            ->andWhere('t.id = :id')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();
    }
}
