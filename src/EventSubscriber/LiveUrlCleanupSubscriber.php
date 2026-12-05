<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The listings' filters travel in the URL (LiveProp `url: true`), but Live Components writes them all, the empty ones too:
 * `/admin/registro?dateFrom=&dateTo=&userQuery=Gil&centreId=…`. Once it has computed the new address (header `X-Live-Url`), the
 * empty parameters, which mean «no filter», are removed here: `/admin/registro?userQuery=Gil`. A `0` stays, because a filter may
 * use it as a value. (From GestConv+.)
 */
final class LiveUrlCleanupSubscriber implements EventSubscriberInterface
{
    private const string HEADER = 'X-Live-Url';

    public static function getSubscribedEvents(): array
    {
        // After Live Components' LiveUrlSubscriber (priority 0), which is the one that writes the header.
        return [KernelEvents::RESPONSE => ['onKernelResponse', -16]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $url = $event->getResponse()->headers->get(self::HEADER);
        if (!$event->isMainRequest() || $url === null || !str_contains($url, '?')) {
            return;
        }

        $event->getResponse()->headers->set(self::HEADER, self::withoutEmptyParameters($url));
    }

    public static function withoutEmptyParameters(string $url): string
    {
        [$path, $query] = explode('?', $url, 2);
        parse_str($query, $params);
        $params = array_filter($params, static fn (mixed $value): bool => $value !== '' && $value !== []);
        $query  = http_build_query($params);

        return $path . ($query === '' ? '' : '?' . $query);
    }
}
