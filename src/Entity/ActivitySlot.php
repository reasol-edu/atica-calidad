<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Who owed what in an occurrence of an activity, once something was recorded for it: the identity a delivered document, a «marcada
 * como hecha» and a form (a draft too) point to (ActivitySlots). The slot itself — every expected submission — is still worked out
 * on the fly (ActivitySubmissionSlot, ActivitySubmissionSlotBuilder); this row only exists from the first thing recorded for it,
 * and holds its parts as real references, so neither a rename nor a deletion can leave a delivery pointing at nothing:
 *
 * - the profile it is owed by and, for a profile of a list, the subprofile ($listItem);
 * - the element it was named after ($element: the leaf of the activity's list), and the teacher in the Individual scope;
 * - one value of each of the activity's dimensions (ActivitySlotValue), in their order;
 * - the cycle (first calendar year of the occurrence's academic year: 2026 for 2026-2027).
 *
 * Nothing about it may be deleted from under it (no ON DELETE on those references): what holds a delivery is not deletable
 * (DeletionBlockers says why), and a slot left with nothing recorded is cleared away before (ActivitySlotCleanupListener). It goes
 * with its activity.
 *
 * $slotKey is ActivitySubmissionSlot::key() — derived from those references when the row is created, never parsed back: only what
 * slots are looked up by (unique per activity and cycle).
 */
#[ORM\Entity(repositoryClass: \App\Repository\ActivitySlotRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_activity_slot', columns: ['activity_id', 'cycle_year', 'slot_key'])]
class ActivitySlot
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Activity $activity;

    #[ORM\Column]
    private int $cycleYear;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private SpecificProfile $profile;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?ListItem $listItem;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?ListItem $element;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    private ?Teacher $teacher;

    #[ORM\Column(length: 300)]
    private string $slotKey;

    /** @var Collection<int, ActivitySlotValue> */
    #[ORM\OneToMany(targetEntity: ActivitySlotValue::class, mappedBy: 'slot', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => \SortDirection::Ascending])]
    private Collection $values;

    /** @param list<ListItem> $values one of each of the activity's dimensions, in their order */
    public function __construct(Activity $activity, int $cycleYear, SpecificProfile $profile, ?ListItem $listItem, ?ListItem $element, ?Teacher $teacher, array $values, string $slotKey)
    {
        $this->activity  = $activity;
        $this->cycleYear = $cycleYear;
        $this->profile   = $profile;
        $this->listItem  = $listItem;
        $this->element   = $element;
        $this->teacher   = $teacher;
        $this->slotKey   = $slotKey;
        $this->values    = new ArrayCollection();
        foreach ($values as $position => $value) {
            $this->values->add(new ActivitySlotValue($this, $position, $value));
        }
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getActivity(): Activity
    {
        return $this->activity;
    }

    public function getCycleYear(): int
    {
        return $this->cycleYear;
    }

    public function getProfile(): SpecificProfile
    {
        return $this->profile;
    }

    public function getListItem(): ?ListItem
    {
        return $this->listItem;
    }

    public function getElement(): ?ListItem
    {
        return $this->element;
    }

    public function getTeacher(): ?Teacher
    {
        return $this->teacher;
    }

    public function getSlotKey(): string
    {
        return $this->slotKey;
    }

    /** @return list<ListItem> the combination: one value of each of the activity's dimensions, in their order */
    public function getValues(): array
    {
        return array_map(static fn (ActivitySlotValue $v): ListItem => $v->getListItem(), array_values($this->values->toArray()));
    }
}
