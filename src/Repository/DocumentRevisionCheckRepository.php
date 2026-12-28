<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentRevisionCheck>
 */
class DocumentRevisionCheckRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentRevisionCheck::class);
    }

    public function findByRevision(DocumentRevision $revision): ?DocumentRevisionCheck
    {
        return $this->findOneBy(['revision' => $revision]);
    }

    /**
     * The checks still to be made in $centre, in one query.
     *
     * @return array<string, DocumentRevisionCheck> by the revision's id (RFC 4122)
     */
    public function findOpenByCentre(EducationalCentre $centre): array
    {
        /** @var list<DocumentRevisionCheck> $checks */
        $checks = $this->createQueryBuilder('c')
            ->addSelect('r', 't')
            ->join('c.revision', 'r')
            ->join('c.teacher', 't')
            ->join('r.document', 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere('c.confirmedAt IS NULL')
            ->andWhere('r.pendingReview = true')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        return self::byRevision($checks);
    }

    /**
     * The checks of every revision of $documents, in one query.
     *
     * @param list<Document> $documents
     *
     * @return array<string, DocumentRevisionCheck> by the revision's id (RFC 4122)
     */
    public function findByDocuments(array $documents): array
    {
        $checks = [];
        foreach (array_chunk($documents, 300) as $chunk) {
            $qb           = $this->createQueryBuilder('c')->addSelect('r', 't')->join('c.revision', 'r')->join('c.teacher', 't');
            $placeholders = [];
            foreach ($chunk as $i => $document) {
                $placeholders[] = ":document{$i}";
                $qb->setParameter("document{$i}", $document->getId(), 'uuid');
            }
            /** @var list<DocumentRevisionCheck> $found */
            $found = $qb->where('r.document IN (' . implode(', ', $placeholders) . ')')->getQuery()->getResult();
            $checks += self::byRevision($found);
        }

        return $checks;
    }

    /**
     * @param list<DocumentRevisionCheck> $checks
     *
     * @return array<string, DocumentRevisionCheck>
     */
    private static function byRevision(array $checks): array
    {
        $byRevision = [];
        foreach ($checks as $check) {
            $byRevision[$check->getRevision()->getId()->toRfc4122()] = $check;
        }

        return $byRevision;
    }
}
