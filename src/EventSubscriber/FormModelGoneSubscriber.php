<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Doctrine\ORM\EntityNotFoundException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The pages of a filled document whose model is in the trash (FormModelUse no longer lets it, but a centre may have one from before):
 * its document cannot be read, and that is an internal error unless it is said here. Nothing written is touched: with the model back
 * from the trash, everything is as it was.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, method: 'onException')]
final class FormModelGoneSubscriber
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public function onException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();
        $route   = $request->attributes->get('_route');
        if (!$event->isMainRequest() || !\is_string($route) || !str_starts_with($route, 'app_form_')) {
            return;
        }
        for ($cause = $event->getThrowable(); $cause !== null && !$cause instanceof EntityNotFoundException; $cause = $cause->getPrevious());
        if ($cause === null) {
            return;
        }

        $message = $this->translator->trans('fill.error.model_gone', [], 'forms');
        if ($request->headers->has('X-CSRF-Token')) {
            $event->setResponse(new JsonResponse(['error' => 'error.model_gone', 'message' => $message], Response::HTTP_CONFLICT));

            return;
        }
        $session = $request->hasSession() ? $request->getSession() : null;
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add('error', $message);
        }
        $event->setResponse(new RedirectResponse($this->urls->generate('app_activities')));
        $event->allowCustomResponseCode();
    }
}
