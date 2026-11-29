<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\ContentSecurityPolicy;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** `csp_nonce()`: the nonce every inline <script> of a page carries (and the importmap: `importmap('app', {nonce: csp_nonce()})`). */
final class ContentSecurityPolicyExtension extends AbstractExtension
{
    public function __construct(
        private readonly ContentSecurityPolicy $policy,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('csp_nonce', $this->policy->nonce(...)),
        ];
    }
}
