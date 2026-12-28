<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentRevisionRepository;
use App\Model\ApprovalStepPlan;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * One version of a Document's file. When the owning folder has review profiles, a newly created
 * revision starts pending ($pendingReview = true) until a reviewer approves it (becomes the
 * document's active revision — see Document::setActiveRevision()) or rejects it ($rejected = true,
 * can never become active). $reviewedBy records whichever teacher resolved it, in either
 * direction — the request only calls for a single field, not separate approver/rejecter fields.
 * $uploadedBy and $revisedAt are editable after the fact by an admin/responsable de calidad (see
 * SectionBrowserComponent::saveEditRevision()), to correct who a revision is attributed to or
 * back-date one entered late.
 */
#[ORM\Entity(repositoryClass: DocumentRevisionRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_document_revision_version', columns: ['document_id', 'version'])]
class DocumentRevision
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'revisions')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Document $document;

    #[ORM\Column]
    private int $version;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $revisedAt;

    #[ORM\Column]
    private bool $pendingReview;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Teacher $uploadedBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $reviewedBy = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $approvedAt = null;

    #[ORM\Column]
    private bool $rejected = false;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $reviewResult = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private DocumentFile $file;

    /** @var Collection<int, ApprovalStep> */
    #[ORM\OneToMany(targetEntity: ApprovalStep::class, mappedBy: 'revision', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $steps;

    /**
     * A pending revision always has its circuit: $circuit, or the one its folder has now — and, when that is none, a step that whoever
     * manages the folder decides.
     *
     * @param ?list<ApprovalStepPlan> $circuit
     */
    public function __construct(Document $document, int $version, DocumentFile $file, bool $pendingReview, Teacher $uploadedBy, ?array $circuit = null)
    {
        $this->document      = $document;
        $this->version       = $version;
        $this->file          = $file;
        $this->pendingReview = $pendingReview;
        $this->uploadedBy    = $uploadedBy;
        $this->revisedAt     = now();
        $this->steps         = new ArrayCollection();
        if ($pendingReview) {
            $circuit ??= $document->getFolder()->getApprovalPlan();
            foreach ($circuit === [] ? [new ApprovalStepPlan(ApprovalStepType::Approve)] : $circuit as $i => $plan) {
                $this->steps->add(new ApprovalStep($this, $i + 1, $plan, $i === 0 ? ApprovalStepState::Pending : ApprovalStepState::Waiting));
            }
        }
    }

    /** @return Collection<int, ApprovalStep> in order; empty when nobody had to approve it, or for what was decided before there were circuits */
    public function getSteps(): Collection
    {
        return $this->steps;
    }

    /** The step that waits for a decision; null once it is decided. */
    public function getCurrentStep(): ?ApprovalStep
    {
        return $this->pendingReview ? $this->stepIn(ApprovalStepState::Pending) : null;
    }

    /** The first step whose turn has not come yet. */
    public function getNextStep(): ?ApprovalStep
    {
        return $this->stepIn(ApprovalStepState::Waiting);
    }

    private function stepIn(ApprovalStepState $state): ?ApprovalStep
    {
        return $this->steps->findFirst(static fn (int $i, ApprovalStep $s): bool => $s->getState() === $state);
    }

    /** @return list<ApprovalStep> the reviews already made, in order */
    public function getReviewsDone(): array
    {
        return array_values($this->steps->filter(static fn (ApprovalStep $s): bool => $s->isReview() && $s->getState() === ApprovalStepState::Approved)->toArray());
    }

    /** «Revisado por», when whoever sent it asked for it. */
    public function getAddedStep(): ?ApprovalStep
    {
        return $this->steps->findFirst(static fn (int $i, ApprovalStep $s): bool => $s->isAdded());
    }

    /** Takes a step away (only «Revisado por» while it waits). */
    public function removeStep(ApprovalStep $step): static
    {
        $this->steps->removeElement($step);

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDocument(): Document
    {
        return $this->document;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function setVersion(int $version): static
    {
        $this->version = $version;

        return $this;
    }

    public function getRevisedAt(): \DateTimeImmutable
    {
        return $this->revisedAt;
    }

    public function setRevisedAt(\DateTimeImmutable $revisedAt): static
    {
        $this->revisedAt = $revisedAt;

        return $this;
    }

    public function isPendingReview(): bool
    {
        return $this->pendingReview;
    }

    public function getUploadedBy(): Teacher
    {
        return $this->uploadedBy;
    }

    public function setUploadedBy(Teacher $uploadedBy): static
    {
        $this->uploadedBy = $uploadedBy;

        return $this;
    }

    public function getReviewedBy(): ?Teacher
    {
        return $this->reviewedBy;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function isRejected(): bool
    {
        return $this->rejected;
    }

    public function getReviewResult(): ?string
    {
        return $this->reviewResult;
    }

    /** Approves this revision: no longer pending, not rejected, publishable as the active one. */
    public function approve(Teacher $reviewer, ?string $reviewResult): static
    {
        $this->pendingReview = false;
        $this->rejected      = false;
        $this->reviewedBy    = $reviewer;
        $this->reviewResult  = $reviewResult;
        $this->approvedAt    = now();

        return $this;
    }

    /** Lets it go into force without anybody approving it: its folder asks for no approval, but somebody had to look at it first («Revisado por»). */
    public function release(): static
    {
        $this->pendingReview = false;
        $this->approvedAt    = now();

        return $this;
    }

    /**
     * When this revision was approved: the moment of the approval when it was reviewed, the revision's own date when it needed no review
     * (so both dates are the same); null while it is pending or if it was rejected.
     */
    public function getApprovedAt(): ?\DateTimeImmutable
    {
        if ($this->pendingReview || $this->rejected) {
            return null;
        }

        return $this->approvedAt ?? $this->revisedAt;
    }

    /** Rejects this revision: it can never become the document's active revision. */
    public function reject(Teacher $reviewer, ?string $reviewResult): static
    {
        $this->pendingReview = false;
        $this->rejected      = true;
        $this->reviewedBy    = $reviewer;
        $this->reviewResult  = $reviewResult;

        return $this;
    }

    /** Whether this revision could be picked as the document's active revision. */
    public function isApproved(): bool
    {
        return !$this->pendingReview && !$this->rejected;
    }

    public function getFile(): DocumentFile
    {
        return $this->file;
    }

    /** Swaps the file of this revision (a model's blank PDF is made again when the revision is approved, to show its approval date). */
    public function replaceFile(DocumentFile $file): static
    {
        $this->file = $file;

        return $this;
    }
}
