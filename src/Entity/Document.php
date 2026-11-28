<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * A document inside a Folder, holding one or more DocumentRevision entries. $activeRevision points
 * at whichever approved-and-not-rejected revision is currently published (nullable: a brand new
 * document, or one whose only revisions have been rejected, has none) — same self-pointer pattern
 * as EducationalCentre::$activeAcademicYear.
 */
#[ORM\Entity(repositoryClass: DocumentRepository::class)]
class Document implements Trashable
{
    use TrashableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'documents')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Folder $folder;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column]
    private \DateTimeImmutable $uploadedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?SpecificProfile $uploadProfile = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $uploadListItem = null;

    #[ORM\Column]
    private int $position = 0;

    /**
     * For the submission of an activity with dimensions («una entrega por materia y evaluación»): the ids of its combination, the fifth
     * part of the slot's key (ActivitySubmissionSlot::combinationKey()). Part of what identifies the submission (resolveSlot()), so
     * renaming a value never orphans it. Null for any other document — and for one of an activity without dimensions.
     */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $slotCombination = null;

    /**
     * For an activity submission: the slot it was delivered for (who owed it, its element, its combination, its cycle) — see ActivitySlot.
     * Null for any other document. Set null if the slot goes (only with its activity): the document stays in its folder.
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ActivitySlot $activitySlot = null;

    /**
     * For an activity submission (a document in a folder backing an Activity): the cycle key of
     * the occurrence it was submitted for (first calendar year of its academic year, 2026 for
     * 2026-2027 — see ActivityDeadlineChecker::currentCycleKey()), so next year's occurrence of
     * the same activity starts with an empty slot. Null for any other document.
     */
    #[ORM\Column(nullable: true)]
    private ?int $activityCycleYear = null;

    /**
     * When the document is due to be reviewed next (a controlled document of the quality system
     * is periodically checked to still be valid). Null when nobody has set one. Shown in the
     * document tree as it gets close, and listed in the Informes section.
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $nextReviewAt = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DocumentRevision $activeRevision = null;

    /** @var Collection<int, DocumentRevision> */
    #[ORM\OneToMany(targetEntity: DocumentRevision::class, mappedBy: 'document', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $revisions;

    public function __construct(Folder $folder, string $name)
    {
        $this->folder     = $folder;
        $this->name       = $name;
        $this->uploadedAt = now();
        $this->revisions  = new ArrayCollection();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getFolder(): Folder
    {
        return $this->folder;
    }

    public function setFolder(Folder $folder): static
    {
        $this->folder = $folder;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getUploadedAt(): \DateTimeImmutable
    {
        return $this->uploadedAt;
    }

    public function getUploadProfile(): ?SpecificProfile
    {
        return $this->uploadProfile;
    }

    public function getUploadListItem(): ?ListItem
    {
        return $this->uploadListItem;
    }

    public function setUploadProfile(?SpecificProfile $profile, ?ListItem $listItem = null): static
    {
        $this->uploadProfile  = $profile;
        $this->uploadListItem = $profile === null ? null : $listItem;

        return $this;
    }

    public function getActivityCycleYear(): ?int
    {
        return $this->activityCycleYear;
    }

    public function getActivitySlot(): ?ActivitySlot
    {
        return $this->activitySlot;
    }

    public function setActivitySlot(?ActivitySlot $activitySlot): static
    {
        $this->activitySlot = $activitySlot;

        return $this;
    }

    public function getSlotCombination(): ?string
    {
        return $this->slotCombination;
    }

    public function setSlotCombination(?string $slotCombination): static
    {
        $this->slotCombination = $slotCombination === '' ? null : $slotCombination;

        return $this;
    }

    public function setActivityCycleYear(?int $activityCycleYear): static
    {
        $this->activityCycleYear = $activityCycleYear;

        return $this;
    }

    public function getNextReviewAt(): ?\DateTimeImmutable
    {
        return $this->nextReviewAt;
    }

    public function setNextReviewAt(?\DateTimeImmutable $nextReviewAt): static
    {
        $this->nextReviewAt = $nextReviewAt?->setTime(0, 0);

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

    /** @return Collection<int, DocumentRevision> */
    public function getRevisions(): Collection
    {
        return $this->revisions;
    }

    public function getActiveRevision(): ?DocumentRevision
    {
        return $this->activeRevision;
    }

    /**
     * @throws \LogicException if the revision belongs to a different document, or is pending or
     *                          rejected (only an approved revision — or none — can be active)
     */
    public function setActiveRevision(?DocumentRevision $revision): static
    {
        if ($revision !== null && $revision->getDocument() !== $this) {
            throw new \LogicException('The revision does not belong to this document.');
        }
        if ($revision !== null && !$revision->isApproved()) {
            throw new \LogicException('Only an approved, non-rejected revision can be the active one.');
        }

        $this->activeRevision = $revision;

        return $this;
    }

    public function isPendingApproval(): bool
    {
        return $this->revisions->exists(
            static fn (int $i, DocumentRevision $r): bool => $r->isPendingReview()
        );
    }

    public function getPendingRevision(): ?DocumentRevision
    {
        return $this->revisions->findFirst(
            static fn (int $i, DocumentRevision $r): bool => $r->isPendingReview()
        );
    }

    /**
     * The revision that originally created this document (version 1) — null if it was since
     * deleted outright by an admin/responsable de calidad (see
     * ActivityBrowserComponent::deleteRevision()), which is the only way a document can end up
     * without one. Its uploader is what ActivitySubmissionSlotBuilder::resolveSlot() matches on to
     * tell apart several teachers' own documents in an Individual-scope activity (see
     * DocumentRepository::findOneByFolderProfileListItemNameAndFirstUploader()) — i.e. whose
     * submission this document is, as opposed to who happens to hold its active revision today.
     */
    public function getFirstRevision(): ?DocumentRevision
    {
        return $this->revisions->findFirst(
            static fn (int $i, DocumentRevision $r): bool => $r->getVersion() === 1
        );
    }

    /**
     * The latest revision, when it is the one that was turned down and nothing has replaced it: no
     * active revision, none waiting for approval, the newest rejected. That is a submission waiting for
     * a new attempt — what the reason for the rejection and the "upload a new version" form hang on.
     */
    public function getLastRejectedRevision(): ?DocumentRevision
    {
        if ($this->activeRevision !== null || $this->isPendingApproval()) {
            return null;
        }

        $latest = null;
        foreach ($this->revisions as $revision) {
            if ($latest === null || $revision->getVersion() > $latest->getVersion()) {
                $latest = $revision;
            }
        }

        return $latest !== null && $latest->isRejected() ? $latest : null;
    }

    public function getNextVersion(): int
    {
        $max = 0;
        foreach ($this->revisions as $revision) {
            $max = max($max, $revision->getVersion());
        }

        return $max + 1;
    }

    public function hasVersion(int $version): bool
    {
        return $this->revisions->exists(
            static fn (int $i, DocumentRevision $r): bool => $r->getVersion() === $version
        );
    }
}
