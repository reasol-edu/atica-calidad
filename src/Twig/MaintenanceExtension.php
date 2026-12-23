<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\MaintenanceMode;
use Twig\Attribute\AsTwigFunction;

/** `maintenance_active()`: lets the layout and the login page warn that the application is in maintenance mode. */
final class MaintenanceExtension
{
    public function __construct(
        private readonly MaintenanceMode $maintenance,
    ) {}

    #[AsTwigFunction('maintenance_active')]
    public function isActive(): bool
    {
        return $this->maintenance->isActive();
    }
}
