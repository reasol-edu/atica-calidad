<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/** One of the profiles asked to decide a step: whole, or a node of its list (an intermediate one, for every leaf under it, or a leaf). */
#[ORM\Entity]
class ApprovalStepProfile
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'profiles')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ApprovalStep $step;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?SpecificProfile $specificProfile;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ListItem $listItem;

    /** Whether it was limited to a node of the list: were that node deleted, it must not become the whole profile's. */
    #[ORM\Column]
    private bool $limited;

    public function __construct(ApprovalStep $step, SpecificProfile $specificProfile, ?ListItem $listItem)
    {
        $this->step            = $step;
        $this->specificProfile = $specificProfile;
        $this->listItem        = $listItem;
        $this->limited         = $listItem !== null;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getStep(): ApprovalStep
    {
        return $this->step;
    }

    public function getSpecificProfile(): ?SpecificProfile
    {
        return $this->specificProfile;
    }

    public function getListItem(): ?ListItem
    {
        return $this->listItem;
    }

    public function isLost(): bool
    {
        return $this->specificProfile === null || ($this->limited && $this->listItem === null);
    }

    public function getDisplayName(): string
    {
        return $this->isLost() ? '' : trim($this->specificProfile?->getName() . ' ' . $this->listItem?->getName());
    }
}
