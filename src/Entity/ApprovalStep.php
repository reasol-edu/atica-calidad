<?php

declare(strict_types=1);

namespace App\Entity;

use App\Model\ApprovalStepPlan;
use App\Repository\ApprovalStepRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * One step of the approval circuit of a revision, copied from the folder, the document model or «Revisado por» when it is sent
 * (ApprovalStepPlan): changing the circuit afterwards does not alter what is under way. The first is pending and the rest wait; the
 * last approval approves the revision and any rejection rejects it (the next version starts again from the first step). Who can decide
 * it is worked out each time (ApprovalCircuit), and everything that happens to it goes through DocumentRevisionReviewer.
 */
#[ORM\Entity(repositoryClass: ApprovalStepRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_approval_step_position', columns: ['revision_id', 'position'])]
class ApprovalStep
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'steps')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private DocumentRevision $revision;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(length: 10, enumType: ApprovalStepType::class)]
    private ApprovalStepType $type;

    /** What the step is called ("Jefatura del DACE"); '' when it was given no name. */
    #[ORM\Column(length: 255)]
    private string $name;

    /** @var Collection<int, ApprovalStepProfile> */
    #[ORM\OneToMany(targetEntity: ApprovalStepProfile::class, mappedBy: 'step', cascade: ['persist'], orphanRemoval: true)]
    private Collection $profiles;

    #[ORM\Column(length: 10, enumType: ApprovalStepState::class)]
    private ApprovalStepState $state;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $decidedBy = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note = null;

    /** Decided only by those of the document's element (the head of the department of each subject, not every head of department). */
    #[ORM\Column]
    private bool $elementScoped;

    /** Whether whoever prepared the document may decide it. */
    #[ORM\Column]
    private bool $preparerDecides;

    /** «Revisado por»: asked for by whoever sent the document, who may change it or take it away while it waits. */
    #[ORM\Column]
    private bool $added;

    /** Grows with everything that happens to the step: of two people answering at once only one finds the number they saw (ApprovalStepRepository::claim()). */
    #[ORM\Column]
    private int $turn = 0;

    public function __construct(DocumentRevision $revision, int $position, ApprovalStepPlan $plan, ApprovalStepState $state)
    {
        $this->revision        = $revision;
        $this->position        = $position;
        $this->type            = $plan->type;
        $this->name            = $plan->name;
        $this->state           = $state;
        $this->elementScoped   = $plan->elementScoped;
        $this->preparerDecides = $plan->preparerDecides;
        $this->added           = $plan->added;
        $this->profiles        = new ArrayCollection();
        foreach ($plan->people as [$profile, $listItem]) {
            $this->profiles->add(new ApprovalStepProfile($this, $profile, $listItem));
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getRevision(): DocumentRevision
    {
        return $this->revision;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getType(): ApprovalStepType
    {
        return $this->type;
    }

    public function isReview(): bool
    {
        return $this->type === ApprovalStepType::Review;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return Collection<int, ApprovalStepProfile> */
    public function getProfiles(): Collection
    {
        return $this->profiles;
    }

    /** @return list<ApprovalStepProfile> those that still exist */
    public function getLiveProfiles(): array
    {
        return array_values($this->profiles->filter(static fn (ApprovalStepProfile $p): bool => !$p->isLost())->toArray());
    }

    /** Who is asked, as the screens name them; '' when nobody was, or none of them exists any more. */
    public function getProfileNames(): string
    {
        return implode(', ', array_map(static fn (ApprovalStepProfile $p): string => $p->getDisplayName(), $this->getLiveProfiles()));
    }

    /** Whether everything that was chosen has been deleted since. */
    public function isLost(): bool
    {
        return !$this->profiles->isEmpty() && $this->getLiveProfiles() === [];
    }

    public function getState(): ApprovalStepState
    {
        return $this->state;
    }

    public function isPending(): bool
    {
        return $this->state === ApprovalStepState::Pending;
    }

    public function isElementScoped(): bool
    {
        return $this->elementScoped;
    }

    public function isPreparerDecides(): bool
    {
        return $this->preparerDecides;
    }

    public function isAdded(): bool
    {
        return $this->added;
    }

    public function getTurn(): int
    {
        return $this->turn;
    }

    /** What claim() has just written, for the copy in memory. */
    public function takeTurn(): static
    {
        ++$this->turn;

        return $this;
    }

    public function activate(): static
    {
        $this->state = ApprovalStepState::Pending;

        return $this;
    }

    public function decide(bool $approve, Teacher $by, ?string $note): static
    {
        $this->state     = $approve ? ApprovalStepState::Approved : ApprovalStepState::Rejected;
        $this->decidedBy = $by;
        $this->decidedAt = now();
        $this->note      = $note;

        return $this;
    }

    public function cancel(): static
    {
        $this->state = ApprovalStepState::Cancelled;

        return $this;
    }

    /** Asks somebody else, while nobody has answered. */
    public function ask(SpecificProfile $profile, ?ListItem $listItem): static
    {
        $this->profiles->clear();
        $this->profiles->add(new ApprovalStepProfile($this, $profile, $listItem));

        return $this;
    }

    public function getDecidedBy(): ?Teacher
    {
        return $this->decidedBy;
    }

    public function getDecidedAt(): ?\DateTimeImmutable
    {
        return $this->decidedAt;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }
}
