<?php

declare(strict_types=1);

namespace App\Twig;

use App\Security\ContentSecurityPolicy;
use Twig\Attribute\AsTwigFunction;

/** `csp_nonce()`: the nonce every inline <script> of a page carries (and the importmap: `importmap('app', {nonce: csp_nonce()})`). */
final class ContentSecurityPolicyExtension
{
    public function __construct(
        private readonly ContentSecurityPolicy $policy,
    ) {}

    #[AsTwigFunction('csp_nonce')]
    public function nonce(): string
    {
        return $this->policy->nonce();
    }
}
