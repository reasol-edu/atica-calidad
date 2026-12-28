<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\ApprovalStepType;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;

/**
 * A step of an approval circuit as it is defined — by a folder, by a document model or by whoever sends a document («Revisado por») —
 * before it becomes the ApprovalStep of a revision. What the people of the step are is always profiles, or nodes of their lists, never
 * a person; one of them is enough. Without any, only whoever manages the folder can decide it.
 */
final readonly class ApprovalStepPlan
{
    /**
     * @param list<array{SpecificProfile, ?ListItem}> $people
     * @param bool $elementScoped   only those of the document's element (ApprovalCircuit::peopleOf())
     * @param bool $preparerDecides whether whoever prepared the document may decide it
     * @param bool $added           asked for by whoever sent the document, on top of the circuit of its folder («Revisado por»)
     */
    public function __construct(
        public ApprovalStepType $type,
        public string $name = '',
        public array $people = [],
        public bool $elementScoped = false,
        public bool $preparerDecides = true,
        public bool $added = false,
    ) {}

    /** «Revisado por»: a review before the circuit of the folder, never by whoever prepared the document. */
    public static function priorReview(ProfileAssignmentRow $row): self
    {
        return new self(ApprovalStepType::Review, people: [[$row->profile, $row->listItem]], preparerDecides: false, added: true);
    }
}
