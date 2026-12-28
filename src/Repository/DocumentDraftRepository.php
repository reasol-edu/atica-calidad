<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentDraft;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DocumentDraft>
 */
class DocumentDraftRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentDraft::class);
    }

    public function findByDocument(Document $document): ?DocumentDraft
    {
        return $this->findOneBy(['document' => $document]);
    }

    /**
     * The drafts of $documents, in one query.
     *
     * @param list<Document> $documents
     *
     * @return array<string, DocumentDraft> by the document's id (RFC 4122)
     */
    public function findByDocuments(array $documents): array
    {
        $drafts = [];
        foreach (array_chunk($documents, 300) as $chunk) {
            $qb           = $this->createQueryBuilder('dd');
            $placeholders = [];
            foreach ($chunk as $i => $document) {
                $placeholders[] = ":document{$i}";
                $qb->setParameter("document{$i}", $document->getId(), 'uuid');
            }
            /** @var list<DocumentDraft> $found */
            $found = $qb->where('dd.document IN (' . implode(', ', $placeholders) . ')')->getQuery()->getResult();
            foreach ($found as $draft) {
                $drafts[$draft->getDocument()->getId()->toRfc4122()] = $draft;
            }
        }

        return $drafts;
    }
}
