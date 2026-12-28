<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\ManualLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Attribute\AsTwigFunction;

/** `manual_url()`: the chapter of the user manual that explains the screen being shown, or null when there is no manual to link to. */
final class ManualExtension
{
    public function __construct(
        private readonly ManualLocator $manual,
        private readonly RequestStack $requests,
    ) {}

    #[AsTwigFunction('manual_url')]
    public function url(): ?string
    {
        $request = $this->requests->getMainRequest();
        $route   = $request?->attributes->get('_route');
        // all(): «?tab[]=x» would make getString() throw, and a page must not fail because of its help link.
        $tab = $request?->query->all()['tab'] ?? '';

        return $this->manual->urlFor(\is_string($route) ? $route : '', \is_string($tab) ? $tab : '');
    }
}
