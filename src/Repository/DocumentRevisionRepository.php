<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;
use SortDirection;

/**
 * @extends ServiceEntityRepository<DocumentRevision>
 */
class DocumentRevisionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DocumentRevision::class);
    }

    /**
     * Most recent first.
     *
     * @return DocumentRevision[]
     */
    public function findByDocument(Document $document): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.document = :document')
            ->setParameter('document', $document->getId(), 'uuid')
            ->orderBy('r.version', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * MIME type of a revision's file, read as a scalar: going through getFile() would hydrate the DocumentFile with its
     * whole BLOB just to learn what kind of file it is.
     */
    public function findMimeType(DocumentRevision $revision): ?string
    {
        $mime = $this->createQueryBuilder('r')
            ->select('f.mimeType')
            ->join('r.file', 'f')
            ->where('r.id = :id')
            ->setParameter('id', $revision->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return \is_array($mime) && \is_string($mime['mimeType'] ?? null) ? $mime['mimeType'] : null;
    }

    public function findByIdAndDocument(string $id, Document $document): ?DocumentRevision
    {
        $result = $this->createQueryBuilder('r')
            ->where('r.id = :id')
            ->andWhere('r.document = :document')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('document', $document->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof DocumentRevision ? $result : null;
    }

    /** Used by DocumentFileGarbageCollector to decide whether a blob is still referenced. */
    public function countByFile(DocumentFile $file): int
    {
        return $this->count(['file' => $file]);
    }

    /**
     * Every revision awaiting review in the centre, oldest first — reviewer eligibility per folder
     * is a service-level check (DocumentTreeAccessChecker::canReviewFolder()), not expressible here,
     * so callers filter this list themselves. Feeds the notification bell's "pending review" items.
     *
     * @return list<DocumentRevision>
     */
    public function findPendingReviewByCentre(EducationalCentre $centre): array
    {
        // Document, folder, section and uploader come along: every caller reads them for each
        // revision — and the folder's backing activity and review profiles, which filtering them
        // by who reviews (see above) and grouping them by activity read for each one too.
        return $this->createQueryBuilder('r')
            ->join('r.document', 'd')->addSelect('d')
            ->join('d.folder', 'f')->addSelect('f')
            ->join('f.documentSection', 's')->addSelect('s')
            ->join('r.uploadedBy', 'ub')->addSelect('ub')
            ->leftJoin('f.activity', 'act')->addSelect('act')
            ->leftJoin('f.reviewProfiles', 'rv')->addSelect('rv')
            ->leftJoin('rv.specificProfile', 'rvp')->addSelect('rvp')
            ->leftJoin('rv.listItem', 'rvl')->addSelect('rvl')
            ->where('r.pendingReview = true')
            ->andWhere('s.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('r.revisedAt')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every revision awaiting review in $folder, oldest first — an activity's submissions to
     * approve or reject together (see ActivityController::bulkReview()).
     *
     * @return list<DocumentRevision>
     */
    public function findPendingReviewByFolder(Folder $folder): array
    {
        return $this->createQueryBuilder('r')
            ->addSelect('d', 'u')
            ->join('r.document', 'd')
            ->join('r.uploadedBy', 'u')
            ->where('r.pendingReview = true')
            ->andWhere('d.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->orderBy('r.revisedAt')
            ->getQuery()
            ->getResult();
    }

    /** The revision with $id when it belongs to $centre and its document is not in the trash. */
    public function findByIdAndCentre(string $id, EducationalCentre $centre): ?DocumentRevision
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        /** @var ?DocumentRevision $revision */
        $revision = $this->createQueryBuilder('r')
            ->addSelect('d', 'f')
            ->join('r.document', 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('r.id = :id')
            ->andWhere('s.educationalCentre = :centre')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $revision;
    }
}
