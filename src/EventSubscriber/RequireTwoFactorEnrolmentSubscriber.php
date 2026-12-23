<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Teacher;
use App\Security\TwoFactor\TwoFactorPolicy;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorExpirationListener;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * With two-step verification required of administrators (TwoFactorPolicy::REQUIRED_ADMINS), one who has not set it up yet is
 * taken to set it up — every page leads there until it is on — instead of being locked out: they logged in with their password,
 * and the setup itself asks for nothing else. Not while acting as someone else (the impersonator already went through it).
 */
#[AsEventListener(event: KernelEvents::REQUEST, method: 'onKernelRequest', after: TwoFactorExpirationListener::class)]
final class RequireTwoFactorEnrolmentSubscriber
{
    private const array ALLOWED_ROUTES = [
        'app_profile_two_factor',
        'app_profile_two_factor_enable',
        'app_login',
        'app_logout',
        'app_force_password_change',
        'app_select_centre',
        'app_select_centre_choose',
        // What the page asks in the background (the bell, a CSP report): redirected, it would only fill the console with errors.
        'ux_live_component',
        'app_csp_report',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly TwoFactorPolicy $policy,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $route = $event->getRequest()->attributes->get('_route');
        if (!is_string($route) || in_array($route, self::ALLOWED_ROUTES, true) || str_starts_with($route, '_')) {
            return;
        }
        if ($this->security->getToken() instanceof TwoFactorTokenInterface || $this->security->isGranted('IS_IMPERSONATOR')) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof Teacher || $user->isTotpAuthenticationEnabled() || !$this->policy->isRequiredFor($user)) {
            return;
        }

        $event->setResponse(new RedirectResponse($this->urls->generate('app_profile_two_factor')));
    }
}
