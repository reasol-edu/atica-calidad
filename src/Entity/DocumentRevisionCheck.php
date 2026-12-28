<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentRevisionCheckRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * «Revisado por»: the person who has to look at a revision written in the application before it goes on to the folder's approval (or
 * into force, when the folder asks for none), and when they confirmed it. A revision without one goes straight on. Everything that
 * happens to it goes through RevisionCheckService.
 */
#[ORM\Entity(repositoryClass: DocumentRevisionCheckRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_document_revision_check_revision', columns: ['revision_id'])]
class DocumentRevisionCheck
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DocumentRevision $revision;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Teacher $teacher;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    public function __construct(DocumentRevision $revision, Teacher $teacher)
    {
        $this->revision = $revision;
        $this->teacher  = $teacher;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRevision(): DocumentRevision
    {
        return $this->revision;
    }

    public function getTeacher(): Teacher
    {
        return $this->teacher;
    }

    public function setTeacher(Teacher $teacher): static
    {
        $this->teacher = $teacher;

        return $this;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function confirm(\DateTimeImmutable $at): static
    {
        $this->confirmedAt = $at;

        return $this;
    }

    /** Whether it is this person's turn: not confirmed, and the revision still waiting (sent back, it is not). */
    public function isOpen(): bool
    {
        return $this->confirmedAt === null && $this->revision->isPendingReview();
    }
}
