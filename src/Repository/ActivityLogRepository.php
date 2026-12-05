<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ActivityLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<ActivityLog>
 */
class ActivityLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivityLog::class);
    }

    /**
     * @param array{
     *   dateFrom?: string,
     *   dateTo?: string,
     *   userQuery?: string,
     *   centreId?: string,
     *   actionType?: string,
     *   sort?: string,
     *   sortDir?: string,
     * } $filters
     * @return Query<null, ActivityLog>
     */
    public function createFilteredQuery(array $filters = []): Query
    {
        $qb = $this->createQueryBuilder('l')
            ->addSelect('u', 'r', 'c', 'y')
            ->leftJoin('l.activeUser', 'u')
            ->leftJoin('l.realUser', 'r')
            ->leftJoin('l.educationalCentre', 'c')
            ->leftJoin('l.academicYear', 'y');

        // The date is parsed before the condition is added: an invalid one (the filters travel in the URL) is ignored, instead of
        // leaving a condition without its parameter behind.
        if (!empty($filters['dateFrom'])) {
            try {
                $from = new \DateTimeImmutable($filters['dateFrom']);
                $qb->andWhere('l.createdAt >= :dateFrom')->setParameter('dateFrom', $from);
            } catch (\Exception) {
            }
        }

        if (!empty($filters['dateTo'])) {
            try {
                $to = new \DateTimeImmutable($filters['dateTo']);
                $qb->andWhere('l.createdAt <= :dateTo')->setParameter('dateTo', $to);
            } catch (\Exception) {
            }
        }

        $userQuery = trim($filters['userQuery'] ?? '');
        if ($userQuery !== '') {
            $qb->andWhere($qb->expr()->orX(
                'UNACCENT(LOWER(u.name.firstName)) LIKE UNACCENT(LOWER(:userQuery))',
                'UNACCENT(LOWER(u.name.lastName)) LIKE UNACCENT(LOWER(:userQuery))',
                'UNACCENT(LOWER(u.username)) LIKE UNACCENT(LOWER(:userQuery))',
                'UNACCENT(LOWER(r.name.firstName)) LIKE UNACCENT(LOWER(:userQuery))',
                'UNACCENT(LOWER(r.name.lastName)) LIKE UNACCENT(LOWER(:userQuery))',
                'UNACCENT(LOWER(r.username)) LIKE UNACCENT(LOWER(:userQuery))',
            ))->setParameter('userQuery', '%' . $userQuery . '%');
        }

        // Not a UUID (a link copied wrong, a made-up URL): no centre filter, instead of failing to convert it.
        if (!empty($filters['centreId']) && \Symfony\Component\Uid\Uuid::isValid($filters['centreId'])) {
            $qb->andWhere('c.id = :centreId')->setParameter('centreId', $filters['centreId'], 'uuid');
        }

        if (!empty($filters['actionType'])) {
            $qb->andWhere('l.actionType = :actionType')->setParameter('actionType', $filters['actionType']);
        }

        $allowedSorts = ['createdAt' => 'l.createdAt', 'ip' => 'l.ip', 'actionType' => 'l.actionType'];
        $sort         = $allowedSorts[$filters['sort'] ?? ''] ?? 'l.createdAt';
        $sortDir      = strtoupper($filters['sortDir'] ?? 'DESC') === 'ASC' ? SortDirection::Ascending : SortDirection::Descending;

        $qb->orderBy($sort, $sortDir)->addOrderBy('l.id', $sortDir);

        return $qb->getQuery();
    }

    /** When the newest entry of the log was written (the administration card's status), or null while the log is empty. */
    public function latestCreatedAt(): ?\DateTimeImmutable
    {
        $row = $this->createQueryBuilder('l')
            ->select('MAX(l.createdAt) AS latest')
            ->getQuery()
            ->getSingleScalarResult();

        return \is_string($row) && $row !== '' ? new \DateTimeImmutable($row) : null;
    }

    /** @return list<string> distinct action types seen in the log, alphabetically */
    public function findDistinctActionTypes(): array
    {
        /** @var list<array{actionType: string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('DISTINCT l.actionType')
            ->orderBy('l.actionType')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'actionType');
    }

    public function deleteOlderThan(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('l')
            ->delete()
            ->where('l.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }
}
