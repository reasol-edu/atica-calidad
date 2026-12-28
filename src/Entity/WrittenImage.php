<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WrittenImageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use function Symfony\Component\Clock\now;

/**
 * A picture put in the text of a document written in the application. The text points at it by id (`<img data-image="…">`, never an
 * address), and only at those of its own document. The content lives in the shared DocumentFile store, so DocumentFileGarbageCollector
 * and the orphan sweep count these too.
 */
#[ORM\Entity(repositoryClass: WrittenImageRepository::class)]
#[ORM\Index(name: 'idx_written_image_document', columns: ['document_id'])]
class WrittenImage
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Document $document;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private DocumentFile $file;

    /** Copied from the file, so checking an image never loads its content. */
    #[ORM\Column(length: 100)]
    private string $mimeType;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $uploadedAt;

    public function __construct(Document $document, DocumentFile $file, string $mimeType)
    {
        $this->document   = $document;
        $this->file       = $file;
        $this->mimeType   = $mimeType;
        $this->uploadedAt = now();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDocument(): Document
    {
        return $this->document;
    }

    public function getFile(): DocumentFile
    {
        return $this->file;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function getUploadedAt(): \DateTimeImmutable
    {
        return $this->uploadedAt;
    }
}
