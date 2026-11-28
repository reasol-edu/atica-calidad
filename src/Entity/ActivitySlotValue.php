<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One value of the combination of an ActivitySlot: the value of the activity's dimension at $position («1ª» of «Evaluación»). */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_activity_slot_value', columns: ['slot_id', 'position'])]
class ActivitySlotValue
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'values')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ActivitySlot $slot;

    #[ORM\Column]
    private int $position;

    /** No ON DELETE: a value with something recorded for it is not deletable (see ActivitySlot). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ListItem $listItem;

    public function __construct(ActivitySlot $slot, int $position, ListItem $listItem)
    {
        $this->slot     = $slot;
        $this->position = $position;
        $this->listItem = $listItem;
    }

    public function getSlot(): ActivitySlot
    {
        return $this->slot;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getListItem(): ListItem
    {
        return $this->listItem;
    }
}
