<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The Content Security Policy of the application's pages, for now in REPORT-ONLY mode (ContentSecurityPolicySubscriber): the browser
 * blocks nothing and tells /csp-report what it would have blocked, so the policy can be made binding once the reports are clean.
 *
 * Scripts: only the application's own files and the inline scripts that carry this request's nonce (`csp_nonce()` in Twig: the
 * importmap and the few inline <script> of the layouts). Styles: own files and inline ones — the editor, the drop-downs and the Live
 * Components set `style` attributes, which a nonce cannot cover. Everything else from the application only; no plugins, no
 * <base> elsewhere, forms only to the application. Images from data:/blob: too (previews, the QR of two-step verification).
 */
final class ContentSecurityPolicy
{
    private const string NONCE_ATTRIBUTE = '_csp_nonce';

    public const string REPORT_PATH = '/csp-report';

    public function __construct(
        private readonly RequestStack $requests,
    ) {}

    /** This request's nonce, the same however many times it is asked for; '' outside a request (a command rendering a mail). */
    public function nonce(): string
    {
        $request = $this->requests->getMainRequest();
        if ($request === null) {
            return '';
        }
        $nonce = $request->attributes->get(self::NONCE_ATTRIBUTE);
        if (!is_string($nonce)) {
            $nonce = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
            $request->attributes->set(self::NONCE_ATTRIBUTE, $nonce);
        }

        return $nonce;
    }

    public function header(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-" . $this->nonce() . "' 'strict-dynamic'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self'",
            "connect-src 'self'",
            "frame-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
            'report-uri ' . self::REPORT_PATH,
        ]);
    }
}
