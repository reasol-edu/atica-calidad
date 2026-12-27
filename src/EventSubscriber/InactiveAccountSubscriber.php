<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Teacher;
use App\Repository\TeacherRepository;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

/**
 * Closes the session an account had open when it is deactivated. Logging in already refuses it (TeacherAuthenticator), but Symfony does
 * not check again while the session lasts: without this, whoever was in would stay in until it expired.
 *
 * With «Acceder como», the account that counts is the impersonator's, not the impersonated one: an administrator may look at the
 * application as someone deactivated. The login page explains why ("?sesion=desactivada").
 */
#[AsEventListener(event: KernelEvents::REQUEST, method: 'onKernelRequest', after: UploadTooLargeSubscriber::class, before: IdleSessionSubscriber::class)]
final class InactiveAccountSubscriber
{
    public function __construct(
        private readonly Security $security,
        private readonly TeacherRepository $teachers,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->security->getToken();
        if ($token instanceof SwitchUserToken) {
            // The original user travels in the token as they were when the impersonation started: how they are now is in the database.
            $original = $token->getOriginalToken()->getUser();
            $account  = $original instanceof Teacher ? $this->teachers->findById($original->getId()->toRfc4122()) : null;
        } else {
            $account = $token?->getUser();
        }

        if (!$account instanceof Teacher || $account->isActive()) {
            return;
        }

        $this->security->logout(false);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login', ['sesion' => 'desactivada'])));
    }
}
