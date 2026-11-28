<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\ActivityCompletionRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * A manual "marked as completed" record for one owner of an activity's submission scope — either a
 * single teacher (Activity::submissionScope Individual) or a profile/subprofile shared by everyone
 * holding it (ByProfile), never both at once. Only ever created for manual activities: an
 * auto-complete activity's completion state is computed on the fly instead (see
 * ActivitySubmissionSlotBuilder), nothing to persist. Scoped to one yearly occurrence of the
 * activity through $cycleYear (see ActivityDeadlineChecker::currentCycleKey()): last academic
 * year's completion doesn't count for this year's.
 *
 * $leafListItem additionally pins a ByProfile completion to one specific leaf of a list-backed
 * activity (Activity::$listItem), when the owner's upload row covers more than one — see
 * ActivityObligationFinder, which treats each (profile, listItem, leaf) as an independent
 * obligation. Null on every row created before this existed (and on activities without a list
 * item): ActivityCompletionRepository::findOneForOwner() treats a null-leaf row as covering every
 * leaf of its owner, so nothing already marked complete loses that status.
 */
#[ORM\Entity(repositoryClass: ActivityCompletionRepository::class)]
class ActivityCompletion
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Activity $activity;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Teacher $teacher = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?SpecificProfile $profile = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $listItem = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $leafListItem = null;

    /** Who actually pressed the button — may differ from $teacher when the scope is ByProfile. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private Teacher $completedBy;

    #[ORM\Column]
    private \DateTimeImmutable $completedAt;

    /** First calendar year of the academic year of the occurrence this completes (2026 for 2026-2027). */
    #[ORM\Column]
    private int $cycleYear;

    /**
     * For an activity with dimensions: the combination of the submission this completes (ActivitySubmissionSlot::combinationKey()), so
     * completing the 1ª never completes the 2ª. Null otherwise, and only then.
     */
    #[ORM\Column(length: 400, nullable: true)]
    private ?string $combination = null;

    /** The slot this completes (who owed it, its element, its combination, its cycle) — see ActivitySlot. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?ActivitySlot $activitySlot = null;

    public function __construct(Activity $activity, ?Teacher $teacher, ?SpecificProfile $profile, ?ListItem $listItem, Teacher $completedBy, int $cycleYear, ?ListItem $leafListItem = null, ?string $combination = null)
    {
        $this->activity     = $activity;
        $this->cycleYear    = $cycleYear;
        $this->teacher      = $teacher;
        $this->profile      = $profile;
        $this->listItem     = $listItem;
        $this->leafListItem = $leafListItem;
        $this->combination  = $combination === '' ? null : $combination;
        $this->completedBy  = $completedBy;
        $this->completedAt  = now();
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

    public function getCombination(): ?string
    {
        return $this->combination;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getActivity(): Activity
    {
        return $this->activity;
    }

    public function getTeacher(): ?Teacher
    {
        return $this->teacher;
    }

    public function getProfile(): ?SpecificProfile
    {
        return $this->profile;
    }

    public function getListItem(): ?ListItem
    {
        return $this->listItem;
    }

    public function getLeafListItem(): ?ListItem
    {
        return $this->leafListItem;
    }

    public function getCompletedBy(): Teacher
    {
        return $this->completedBy;
    }

    public function getCompletedAt(): \DateTimeImmutable
    {
        return $this->completedAt;
    }

    public function getCycleYear(): int
    {
        return $this->cycleYear;
    }
}
