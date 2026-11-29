<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Security\ContentSecurityPolicy;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the application's Content Security Policy (ContentSecurityPolicy) as Content-Security-Policy-Report-Only on every HTML page —
 * observed, not enforced. Not on a response that already brings its own policy (the settings images send a strict one), nor on what
 * is not a page (files, JSON, the Live Components' partial renders are HTML fragments that do not load scripts of their own).
 */
final class ContentSecurityPolicySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ContentSecurityPolicy $policy,
    ) {}

    public static function getSubscribedEvents(): array
    {
        // After the web profiler's own listener (-128) would be too late for it to see the header and add its nonces: run before it.
        return [KernelEvents::RESPONSE => ['onKernelResponse', -100]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        if ($response->headers->has('Content-Security-Policy') || $response->headers->has('Content-Security-Policy-Report-Only')) {
            return;
        }
        if (!str_starts_with((string) $response->headers->get('Content-Type', 'text/html'), 'text/html')) {
            return;
        }
        if ($event->getRequest()->headers->has('Accept') && str_contains((string) $event->getRequest()->headers->get('Accept'), 'application/vnd.live-component')) {
            return;
        }

        $response->headers->set('Content-Security-Policy-Report-Only', $this->policy->header());
    }
}
