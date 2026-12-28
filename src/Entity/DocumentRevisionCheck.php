<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentRevisionCheckRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * «Revisado por»: the profile somebody of which has to look at a revision before it goes on, and who did. The profile is chosen as in a
 * folder's permissions: a whole profile, or a node of its list (an intermediate one, for every leaf under it, or a leaf). Who
 * holds it is read each time (RevisionCheckers); the first to answer settles it. Everything that happens to it goes through RevisionCheckService.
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

    /** Null once the profile was deleted (only possible with the document in the trash, see DeletionBlockers): then nobody can check it. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?SpecificProfile $profile;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $listItem;

    /** Whether it was limited to a node of the list: were that node deleted, it must not become the whole profile's. */
    #[ORM\Column]
    private bool $limited;

    /** Who answered, confirming it or sending it back; null while it waits. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Teacher $checkedBy = null;

    /** When it was confirmed; null while it waits, and for good when it was sent back. */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $confirmedAt = null;

    public function __construct(DocumentRevision $revision, SpecificProfile $profile, ?ListItem $listItem = null)
    {
        $this->revision = $revision;
        $this->ask($profile, $listItem);
    }

    public function ask(SpecificProfile $profile, ?ListItem $listItem): static
    {
        $this->profile  = $profile;
        $this->listItem = $listItem;
        $this->limited  = $listItem !== null;

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRevision(): DocumentRevision
    {
        return $this->revision;
    }

    public function getProfile(): ?SpecificProfile
    {
        return $this->profile;
    }

    public function getListItem(): ?ListItem
    {
        return $this->listItem;
    }

    /** Whether what was chosen no longer exists. */
    public function isLost(): bool
    {
        return $this->profile === null || ($this->limited && $this->listItem === null);
    }

    /** The profile as the screens name it; '' when it no longer exists. */
    public function getProfileName(): string
    {
        return $this->isLost() ? '' : trim($this->profile?->getName() . ' ' . $this->listItem?->getName());
    }

    public function getCheckedBy(): ?Teacher
    {
        return $this->checkedBy;
    }

    public function getConfirmedAt(): ?\DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    /** @param ?\DateTimeImmutable $confirmedAt null when it is sent back */
    public function settle(Teacher $by, ?\DateTimeImmutable $confirmedAt): static
    {
        $this->checkedBy   = $by;
        $this->confirmedAt = $confirmedAt;

        return $this;
    }

    /** Whether it still waits for somebody. */
    public function isOpen(): bool
    {
        return $this->checkedBy === null && $this->revision->isPendingReview();
    }
}
