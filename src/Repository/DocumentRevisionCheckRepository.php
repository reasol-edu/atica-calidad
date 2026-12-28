<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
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
     * Records $by as the one who answers, unless somebody did already — of two answers at once only the first gets true — or
     * another profile is asked now. The caller has
     * a transaction open, so that the other waits for what this one does with it.
     */
    public function claim(DocumentRevisionCheck $check, Teacher $by): bool
    {
        $qb = $this->createQueryBuilder('c')->update()->set('c.checkedBy', ':by')->setParameter('by', $by->getId(), 'uuid')
            ->where('c.profile = :profile')->setParameter('profile', $check->getProfile()?->getId(), 'uuid');
        $check->getListItem() === null ? $qb->andWhere('c.limited = false') : $qb->andWhere('c.listItem = :item')->setParameter('item', $check->getListItem()->getId(), 'uuid');

        return $this->ifOpen($qb, $check);
    }

    /** Asks another profile, unless somebody answered already (see claim()). */
    public function redirect(DocumentRevisionCheck $check, SpecificProfile $profile, ?ListItem $listItem): bool
    {
        $qb = $this->createQueryBuilder('c')->update()
            ->set('c.profile', ':profile')->setParameter('profile', $profile->getId(), 'uuid')
            ->set('c.limited', ':limited')->setParameter('limited', $listItem !== null, 'boolean');
        $listItem === null ? $qb->set('c.listItem', 'NULL') : $qb->set('c.listItem', ':item')->setParameter('item', $listItem->getId(), 'uuid');

        return $this->ifOpen($qb, $check);
    }

    /** Takes the check away, unless somebody answered already (see claim()). */
    public function withdraw(DocumentRevisionCheck $check): bool
    {
        return $this->ifOpen($this->createQueryBuilder('c')->delete(), $check);
    }

    private function ifOpen(QueryBuilder $change, DocumentRevisionCheck $check): bool
    {
        return $change->andWhere('c.id = :id')->andWhere('c.checkedBy IS NULL')->setParameter('id', $check->getId(), 'uuid')->getQuery()->execute() === 1;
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
            ->addSelect('r', 'p', 'li')
            ->join('c.revision', 'r')
            ->leftJoin('c.profile', 'p')
            ->leftJoin('c.listItem', 'li')
            ->join('r.document', 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere('c.checkedBy IS NULL')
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
            $qb           = $this->createQueryBuilder('c')->addSelect('r', 'p', 'li', 't')
                ->join('c.revision', 'r')->leftJoin('c.profile', 'p')->leftJoin('c.listItem', 'li')->leftJoin('c.checkedBy', 't');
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
