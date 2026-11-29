<?php

declare(strict_types=1);

namespace App\Security\TwoFactor;

use Scheb\TwoFactorBundle\Security\TwoFactor\AuthenticationContextInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Condition\TwoFactorConditionInterface;

/** With the setting «security.two_factor» off, nobody is asked for a code (see TwoFactorPolicy). */
final class TwoFactorCondition implements TwoFactorConditionInterface
{
    public function __construct(
        private readonly TwoFactorPolicy $policy,
    ) {}

    public function shouldPerformTwoFactorAuthentication(AuthenticationContextInterface $context): bool
    {
        return $this->policy->isAvailable();
    }
}
