<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\TwoFactor\TwoFactorPolicy;
use Twig\Attribute\AsTwigFunction;

/** `two_factor_available()`: whether two-step verification is offered at all (the setting «security.two_factor» is not off). */
final class TwoFactorExtension
{
    public function __construct(
        private readonly TwoFactorPolicy $policy,
    ) {}

    #[AsTwigFunction('two_factor_available')]
    public function isAvailable(): bool
    {
        return $this->policy->isAvailable();
    }
}
