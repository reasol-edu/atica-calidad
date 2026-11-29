<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\ContentSecurityPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where browsers report what the Content Security Policy would have blocked (ContentSecurityPolicy, report-only for now): logged on
 * the «csp» channel, to see what has to change before the policy is enforced. Public (a report may come from the login page) and
 * answered with 204 whatever it gets; limited per address and in size, so it cannot be used to fill the logs.
 */
final class CspReportController
{
    private const int MAX_BYTES = 16384;

    public function __construct(
        #[Target('cspLogger')]
        private readonly LoggerInterface $logger,
        #[Target('csp_report.limiter')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {}

    #[Route(ContentSecurityPolicy::REPORT_PATH, name: 'app_csp_report', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        if ($this->limiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            $body   = substr($request->getContent(), 0, self::MAX_BYTES);
            $report = json_decode($body, true);
            // report-uri sends {"csp-report": {...}}; the Reporting API (report-to) a list of {"type", "body"}.
            $entries = is_array($report) && isset($report['csp-report']) ? [$report['csp-report']] : (is_array($report) ? array_column($report, 'body') : []);
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $this->logger->warning('CSP would block {directive} on {page}: {blocked}', [
                    'directive' => self::field($entry, ['violated-directive', 'effective-directive', 'effectiveDirective']),
                    'page'      => self::field($entry, ['document-uri', 'documentURL']),
                    'blocked'   => self::field($entry, ['blocked-uri', 'blockedURL']),
                    'source'    => self::field($entry, ['source-file', 'sourceFile']) . ':' . self::field($entry, ['line-number', 'lineNumber']),
                    'sample'    => mb_substr(self::field($entry, ['script-sample', 'sample']), 0, 120),
                ]);
            }
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * @param array<mixed>  $entry
     * @param list<string>  $names the field's name in each report format
     */
    private static function field(array $entry, array $names): string
    {
        foreach ($names as $name) {
            if (isset($entry[$name]) && is_scalar($entry[$name])) {
                return mb_substr((string) $entry[$name], 0, 500);
            }
        }

        return '';
    }
}
