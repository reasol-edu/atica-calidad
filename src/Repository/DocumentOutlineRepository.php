<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DocumentOutline;
use App\Entity\EducationalCentre;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<DocumentOutline>
 */
class DocumentOutlineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentOutline::class);
    }

    public function findByIdAndCentre(string $id, EducationalCentre $centre): ?DocumentOutline
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $result = $this->createQueryBuilder('o')
            ->where('o.id = :id')
            ->andWhere('o.educationalCentre = :centre')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof DocumentOutline ? $result : null;
    }

    /** @return list<DocumentOutline> in the order the centre gave them */
    public function findByCentre(EducationalCentre $centre, bool $onlyActive = false): array
    {
        $qb = $this->createQueryBuilder('o')
            ->where('o.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('o.position')
            ->addOrderBy('o.name')
            ->addOrderBy('o.id');
        if ($onlyActive) {
            $qb->andWhere('o.active = true');
        }

        /** @var list<DocumentOutline> */
        return $qb->getQuery()->getResult();
    }
}
