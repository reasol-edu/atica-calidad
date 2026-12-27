<?php

declare(strict_types=1);

namespace App\Tests\Integration\EventSubscriber;

use App\EventSubscriber\ContentSecurityPolicySubscriber;
use App\EventSubscriber\ForcePasswordChangeSubscriber;
use App\EventSubscriber\IdleSessionSubscriber;
use App\EventSubscriber\InactiveAccountSubscriber;
use App\EventSubscriber\InvalidRouteIdSubscriber;
use App\EventSubscriber\LiveUrlCleanupSubscriber;
use App\EventSubscriber\MaintenanceModeSubscriber;
use App\EventSubscriber\RequireTwoFactorEnrolmentSubscriber;
use App\EventSubscriber\RestoreGuardSubscriber;
use App\EventSubscriber\TenantContextSubscriber;
use App\EventSubscriber\UploadTooLargeSubscriber;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorExpirationListener;
use Symfony\Bridge\Doctrine\Middleware\IdleConnection\Listener as IdleConnectionListener;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\EventListener\FirewallListener;
use Symfony\Component\HttpKernel\EventListener\SessionListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\UX\LiveComponent\EventListener\LiveUrlSubscriber;

/**
 * The order in which the application's own listeners run. They are not given numeric priorities but «before» and «after» their neighbours
 * (`#[AsEventListener(before: …, after: …)]`), so the chain is only checked here, as the container works it out: the first one that
 * sets a response stops the rest, so a change in the order is a change in what a request meets first.
 */
final class ListenerOrderTest extends KernelTestCase
{
    /** How the security firewall's own listener is named below (its class changes with the debug mode). */
    private const string FIREWALL = 'security.firewall';

    public function testTheRequestListenersRunInTheirChain(): void
    {
        $order = $this->orderOf(KernelEvents::REQUEST);

        self::assertSame(
            [
                RestoreGuardSubscriber::class . '::blockWhileRestoring',
                RestoreGuardSubscriber::class . '::closeStaleSessions',
                self::FIREWALL,
                InvalidRouteIdSubscriber::class,
                MaintenanceModeSubscriber::class,
                UploadTooLargeSubscriber::class,
                InactiveAccountSubscriber::class,
                IdleSessionSubscriber::class,
                TenantContextSubscriber::class,
                ForcePasswordChangeSubscriber::class,
                TwoFactorExpirationListener::class,
                RequireTwoFactorEnrolmentSubscriber::class,
            ],
            array_values(array_filter($order, static fn (string $l): bool => str_starts_with($l, 'App\\EventSubscriber\\') || $l === self::FIREWALL || $l === TwoFactorExpirationListener::class)),
        );
    }

    /** During a restore the application only looks at a file: before anything that touches the database connection or the session. */
    public function testTheRestoreGuardBlocksBeforeTheConnectionAndTheSession(): void
    {
        $order = $this->orderOf(KernelEvents::REQUEST);
        $block = array_search(RestoreGuardSubscriber::class . '::blockWhileRestoring', $order, true);

        self::assertIsInt($block);
        foreach ([IdleConnectionListener::class, SessionListener::class] as $later) {
            self::assertContains($later, $order);
            self::assertLessThan(array_search($later, $order, true), $block, $later);
        }
    }

    public function testTheLiveUrlIsCleanedOnceLiveComponentsHasWrittenIt(): void
    {
        $order = $this->orderOf(KernelEvents::RESPONSE);

        self::assertGreaterThan(
            array_search(LiveUrlSubscriber::class, $order, true),
            array_search(LiveUrlCleanupSubscriber::class, $order, true),
        );
    }

    public function testThePolicyIsSentBeforeTheErrorListenerMayRemoveIt(): void
    {
        $order = $this->orderOf(KernelEvents::RESPONSE);

        self::assertLessThan(
            array_search('Symfony\Component\HttpKernel\EventListener\ErrorListener::removeCspHeader', $order, true),
            array_search(ContentSecurityPolicySubscriber::class, $order, true),
        );
    }

    /** @return list<string> «Class» (or «Class::method» when the class has several listeners of the event) in the order they run. */
    private function orderOf(string $event): array
    {
        self::bootKernel();
        $dispatcher = self::getContainer()->get(EventDispatcherInterface::class);

        $listeners = [];
        foreach ($dispatcher->getListeners($event) as $listener) {
            if (!\is_array($listener) || !\is_object($listener[0])) {
                continue;
            }
            if ($listener[0] instanceof FirewallListener) {
                // Its other listener only hands the logout URL generator to the firewall.
                if ($listener[1] === 'onKernelRequest') {
                    $listeners[] = [self::FIREWALL, $listener[1]];
                }
                continue;
            }
            $listeners[] = [$listener[0]::class, $listener[1]];
        }

        // Classes with more than one listener of the event are named with their method, the rest by class alone.
        $perClass = array_count_values(array_column($listeners, 0));

        return array_map(static fn (array $l): string => $perClass[$l[0]] > 1 || str_ends_with($l[0], '\ErrorListener') ? $l[0] . '::' . $l[1] : $l[0], $listeners);
    }
}
