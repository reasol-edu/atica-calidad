<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\ApprovalStep;
use App\Service\Approval\ApprovalCircuit;
use Twig\Attribute\AsTwigFunction;

final class ApprovalExtension
{
    public function __construct(
        private readonly ApprovalCircuit $circuit,
    ) {}

    /** What a step that waits needs: `waiting`, `nobody` or `lost`, the last part of the texts that say so. */
    #[AsTwigFunction('step_state')]
    public function state(ApprovalStep $step): string
    {
        return $this->circuit->stateOf($step);
    }

    /** Whether a step limited to the element is open to anyone with its profile, because the element has none. */
    #[AsTwigFunction('step_open_to_profile')]
    public function openToProfile(ApprovalStep $step): bool
    {
        return $this->circuit->isLimitedWithoutElement($step);
    }
}
