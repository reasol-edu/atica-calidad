<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Uid\Uuid;

/**
 * The identifiers in the URLs (`{id}`, `{centreId}`, `{activityId}`…) are always UUIDs. A badly typed one would reach the query
 * as a parameter of type uuid and Doctrine could not convert it (ValueNotConvertible): a 500 where a 404 belongs. It is cut
 * here, for every route at once, instead of repeating `Requirement::UUID` in each one (the routes that already carry it are
 * never reached: the router does not match them).
 *
 * It runs after the firewall (priority 8), so whoever has not signed in goes to the login as on any other URL, and before the
 * listeners that already look up the centre in the URL (TenantContextSubscriber, priority 4).
 */
final class InvalidRouteIdSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 7]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $params = $event->getRequest()->attributes->get('_route_params');
        if (!\is_array($params)) {
            return;
        }

        foreach ($params as $name => $value) {
            if (self::isIdParameter((string) $name) && \is_string($value) && !self::isConvertible($value)) {
                throw new NotFoundHttpException();
            }
        }
    }

    /** The same thing Doctrine's uuid type will do with the value (Uuid::fromString): neither stricter nor more permissive. */
    private static function isConvertible(string $value): bool
    {
        try {
            Uuid::fromString($value);

            return true;
        } catch (\InvalidArgumentException) {
            return false;
        }
    }

    /**
     * `id`, or a name ending in `Id` (`centreId`, `revisionId`…): the placeholders of the routes that carry a UUID. A parameter
     * that is not a UUID has another name (e.g. `{messageNumber}` in the queue's failed messages).
     */
    public static function isIdParameter(string $name): bool
    {
        return $name === 'id' || str_ends_with($name, 'Id');
    }
}
