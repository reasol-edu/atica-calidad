<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\WrittenRevision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<WrittenRevision>
 */
class WrittenRevisionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WrittenRevision::class);
    }

    public function findByRevision(DocumentRevision $revision): ?WrittenRevision
    {
        return $this->findOneBy(['revision' => $revision]);
    }

    /** @return list<WrittenRevision> */
    public function findByDocument(Document $document): array
    {
        /** @var list<WrittenRevision> */
        return $this->createQueryBuilder('w')
            ->join('w.revision', 'r')
            ->where('r.document = :document')
            ->setParameter('document', $document->getId(), 'uuid')
            ->getQuery()
            ->getResult();
    }

    /**
     * Which revisions of $documents were written in the application, in one query and without their text.
     *
     * @param list<Document> $documents
     *
     * @return array<string, true> by the revision's id (RFC 4122)
     */
    public function revisionIdsOf(array $documents): array
    {
        $ids = [];
        foreach (array_chunk($documents, 300) as $chunk) {
            $qb           = $this->createQueryBuilder('w')->select('r.id AS id')->join('w.revision', 'r');
            $placeholders = [];
            foreach ($chunk as $i => $document) {
                $placeholders[] = ":document{$i}";
                $qb->setParameter("document{$i}", $document->getId(), 'uuid');
            }
            foreach ($qb->where('r.document IN (' . implode(', ', $placeholders) . ')')->getQuery()->getArrayResult() as $row) {
                if (\is_array($row) && ($row['id'] ?? null) instanceof Uuid) {
                    $ids[$row['id']->toRfc4122()] = true;
                }
            }
        }

        return $ids;
    }
}
