<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A step of the approval circuit of a folder: what every revision that comes into it goes through before it is in force. Its people
 * are the folder's approvers of this step (FolderApprover). Copied to each revision when it is sent (Folder::getApprovalPlan()).
 */
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'uq_folder_approval_step_position', columns: ['folder_id', 'position'])]
class FolderApprovalStep
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne(inversedBy: 'approvalSteps')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Folder $folder;

    #[ORM\Column]
    private int $position;

    #[ORM\Column(length: 10, enumType: ApprovalStepType::class)]
    private ApprovalStepType $type;

    #[ORM\Column(length: 255)]
    private string $name;

    #[ORM\Column]
    private bool $elementScoped;

    #[ORM\Column]
    private bool $preparerDecides;

    public function __construct(Folder $folder, int $position, ApprovalStepType $type, string $name = '', bool $elementScoped = false, bool $preparerDecides = true)
    {
        $this->folder   = $folder;
        $this->position = $position;
        $this->define($type, $name, $elementScoped, $preparerDecides);
    }

    public function define(ApprovalStepType $type, string $name, bool $elementScoped, bool $preparerDecides): static
    {
        $this->type            = $type;
        $this->name            = $name;
        $this->elementScoped   = $elementScoped;
        $this->preparerDecides = $preparerDecides;

        return $this;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getFolder(): Folder
    {
        return $this->folder;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getType(): ApprovalStepType
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isElementScoped(): bool
    {
        return $this->elementScoped;
    }

    public function isPreparerDecides(): bool
    {
        return $this->preparerDecides;
    }

    /** @return list<FolderApprover> */
    public function getApprovers(): array
    {
        return array_values($this->folder->getApprovers()->filter(fn (FolderApprover $a): bool => $a->getStep() === $this)->toArray());
    }
}
