<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentOutlineRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use function Symfony\Component\Clock\now;

/**
 * An outline («guion») of a centre: a text to start writing a document from. Its content is COPIED when the document is started and
 * nothing links the two afterwards, so changing or deleting an outline never touches what was written with it.
 *
 * It is not a document model (FormModel): it has no fields, nobody fills it in, and nothing is gathered from it.
 */
#[ORM\Entity(repositoryClass: DocumentOutlineRepository::class)]
#[ORM\Index(name: 'idx_document_outline_centre', columns: ['educational_centre_id'])]
class DocumentOutline implements Positioned
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private EducationalCentre $educationalCentre;

    #[ORM\Column(length: 255)]
    private string $name;

    /** What it is for, shown under its name to whoever chooses one. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $description = null;

    /** HTML already cleaned (WrittenContent::clean()), without images. */
    #[ORM\Column(type: Types::TEXT)]
    private string $content = '';

    /** Only the active ones are offered to start a document. */
    #[ORM\Column]
    private bool $active = true;

    #[ORM\Column]
    private int $position = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    public function __construct(EducationalCentre $centre, string $name)
    {
        $this->educationalCentre = $centre;
        $this->name              = $name;
        $this->updatedAt         = now();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getEducationalCentre(): EducationalCentre
    {
        return $this->educationalCentre;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function edit(string $name, ?string $description, string $content): static
    {
        $description       = mb_substr(trim((string) $description), 0, 255);
        $this->name        = mb_substr(trim($name), 0, 255);
        $this->description = $description === '' ? null : $description;
        $this->content     = $content;
        $this->updatedAt   = now();

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): static
    {
        $this->active = $active;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
