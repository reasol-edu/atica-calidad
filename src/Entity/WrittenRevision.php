<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\WrittenRevisionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * The frozen text of a DocumentRevision written in the application, whose file is the PDF made from it. Immutable (no setters): a change
 * is always another revision. It is what the PDF is made again from when the revision is approved, and what the next edit starts from.
 */
#[ORM\Entity(repositoryClass: WrittenRevisionRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_written_revision_revision', columns: ['revision_id'])]
class WrittenRevision
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DocumentRevision $revision;

    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    #[ORM\Column(length: 40, nullable: true)]
    private ?string $code;

    public function __construct(DocumentRevision $revision, string $content, ?string $code)
    {
        $this->revision = $revision;
        $this->content  = $content;
        $this->code     = $code;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRevision(): DocumentRevision
    {
        return $this->revision;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }
}
