<?php

declare(strict_types=1);

namespace App\Security\TwoFactor;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;

/**
 * A six-digit code is a million guesses: the password step is throttled by the firewall (login_throttling), the code step here —
 * five tries per user every fifteen minutes, then «Demasiados intentos» without even checking the code. A right code starts over.
 */
final class TwoFactorAttemptLimiter
{
    public function __construct(
        #[Target('two_factor.limiter')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    #[AsEventListener(event: TwoFactorAuthenticationEvents::ATTEMPT)]
    public function onAttempt(TwoFactorAuthenticationEvent $event): void
    {
        if (!$this->limiter->create($event->getToken()->getUserIdentifier())->consume()->isAccepted()) {
            throw new CustomUserMessageAuthenticationException('auth.two_factor_too_many');
        }
    }

    #[AsEventListener(event: TwoFactorAuthenticationEvents::SUCCESS)]
    public function onSuccess(TwoFactorAuthenticationEvent $event): void
    {
        $this->limiter->create($event->getToken()->getUserIdentifier())->reset();
    }
}
