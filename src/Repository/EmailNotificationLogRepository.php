<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\EducationalCentre;
use App\Entity\EmailNotificationLog;
use App\Service\DateInput;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<EmailNotificationLog>
 */
class EmailNotificationLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EmailNotificationLog::class);
    }

    /**
     * @param array{
     *   search?: string,
     *   eventKey?: string,
     *   status?: string,
     *   dateFrom?: string,
     *   dateTo?: string,
     * } $filters
     * @return Query<null, EmailNotificationLog>
     */
    public function createFilteredQuery(EducationalCentre $centre, array $filters = []): Query
    {
        $qb = $this->createQueryBuilder('l')
            ->addSelect('r')
            ->leftJoin('l.recipient', 'r')
            ->where('l.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('l.sentAt', SortDirection::Descending);

        $search = $filters['search'] ?? '';
        if ($search !== '') {
            $qb->andWhere(
                $qb->expr()->orX(
                    'UNACCENT(LOWER(l.recipientName)) LIKE UNACCENT(LOWER(:search))',
                    'UNACCENT(LOWER(l.subject)) LIKE UNACCENT(LOWER(:search))',
                    'UNACCENT(LOWER(r.name.firstName)) LIKE UNACCENT(LOWER(:search))',
                    'UNACCENT(LOWER(r.name.lastName)) LIKE UNACCENT(LOWER(:search))',
                )
            )->setParameter('search', '%' . $search . '%');
        }

        if (!empty($filters['eventKey'])) {
            $qb->andWhere('l.eventKey = :eventKey')->setParameter('eventKey', $filters['eventKey']);
        }

        if (($filters['status'] ?? '') === 'success') {
            $qb->andWhere('l.success = true');
        } elseif (($filters['status'] ?? '') === 'failed') {
            $qb->andWhere('l.success = false');
        }

        // Only the browser's date formats count (DateInput); the «until» takes in everything written, hence `<` its exclusive end.
        $from = DateInput::parse($filters['dateFrom'] ?? null);
        if ($from !== null) {
            $qb->andWhere('l.sentAt >= :dateFrom')->setParameter('dateFrom', $from);
        }

        $to = DateInput::exclusiveEnd($filters['dateTo'] ?? null);
        if ($to !== null) {
            $qb->andWhere('l.sentAt < :dateTo')->setParameter('dateTo', $to);
        }

        return $qb->getQuery();
    }

    /** @return list<string> */
    public function findDistinctEventKeys(EducationalCentre $centre): array
    {
        /** @var list<array{eventKey: string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('DISTINCT l.eventKey')
            ->where('l.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('l.eventKey')
            ->getQuery()
            ->getArrayResult();

        return array_column($rows, 'eventKey');
    }

    public function deleteOlderThan(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->createQueryBuilder('l')
            ->delete()
            ->where('l.sentAt < :cutoff')
            ->setParameter('cutoff', $cutoff)
            ->getQuery()
            ->execute();
    }
}
