<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\UploadLimits;
use Twig\Attribute\AsTwigFunction;

/** Exposes the real upload limits (the application's, capped by PHP's) to the templates. */
final class UploadLimitsExtension
{
    public function __construct(
        private readonly UploadLimits $limits,
    ) {}

    #[AsTwigFunction('upload_limits')]
    public function limits(): UploadLimits
    {
        return $this->limits;
    }
}
