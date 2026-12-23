<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Teacher;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorExpirationListener;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Takes whoever must change their password to do it. The first listener that sets a response stops the rest, so only a request that
 * the maintenance mode, the idle session and the centre selection have not answered before gets here; the two-step verification
 * listeners come after.
 */
#[AsEventListener(
    event: KernelEvents::REQUEST,
    method: 'onKernelRequest',
    before: TwoFactorExpirationListener::class,
    after: TenantContextSubscriber::class,
)]
final class ForcePasswordChangeSubscriber
{
    private const ALLOWED_ROUTES = [
        'app_force_password_change',
        'app_login',
        'app_logout',
    ];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');

        if (\in_array($route, self::ALLOWED_ROUTES, strict: true)) {
            return;
        }

        // Still on the second step of the login (two-step verification): first the code, then the password change.
        if ($this->security->getToken() instanceof \Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof Teacher) {
            return;
        }

        if ($user->isExternal() || !$user->isForcePasswordChange()) {
            return;
        }

        $event->setResponse(new RedirectResponse(
            $this->urlGenerator->generate('app_force_password_change')
        ));
    }
}
