<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One value of the combination an ActivityCompletion completes: the value of the activity's dimension at $position («1ª» of
 * «Evaluación»), so completing the 1ª never completes the 2ª. A completion is not an ActivitySlot: it can be owed by a teacher with no
 * profile (a general activity), and one with no leaf covers every leaf of its owner — but its parts are references all the same.
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_activity_completion_value', columns: ['completion_id', 'position'])]
class ActivityCompletionValue
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'values')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ActivityCompletion $completion;

    #[ORM\Column]
    private int $position;

    /** No ON DELETE: a value something was completed for is not deletable (DeletionBlockers). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ListItem $listItem;

    public function __construct(ActivityCompletion $completion, int $position, ListItem $listItem)
    {
        $this->completion = $completion;
        $this->position   = $position;
        $this->listItem   = $listItem;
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
