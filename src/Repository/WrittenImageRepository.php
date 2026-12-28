<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\WrittenImage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<WrittenImage>
 */
class WrittenImageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WrittenImage::class);
    }

    public function findByIdAndDocument(string $id, Document $document): ?WrittenImage
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $result = $this->createQueryBuilder('i')
            ->where('i.id = :id')
            ->andWhere('i.document = :document')
            ->setParameter('id', Uuid::fromString($id), 'uuid')
            ->setParameter('document', $document->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof WrittenImage ? $result : null;
    }

    /**
     * Every image of the document, without loading any content.
     *
     * @return array<string, WrittenImage> by id (RFC 4122)
     */
    public function findByDocument(Document $document): array
    {
        /** @var list<WrittenImage> $found */
        $found = $this->createQueryBuilder('i')
            ->where('i.document = :document')
            ->setParameter('document', $document->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        $images = [];
        foreach ($found as $image) {
            $images[$image->getId()->toRfc4122()] = $image;
        }

        return $images;
    }

    /** What the images of the document weigh together, in bytes. */
    public function totalBytes(Document $document): int
    {
        return (int) $this->createQueryBuilder('i')
            ->select('SUM(f.size)')
            ->join('i.file', 'f')
            ->where('i.document = :document')
            ->setParameter('document', $document->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countByFile(DocumentFile $file): int
    {
        return $this->count(['file' => $file]);
    }
}
