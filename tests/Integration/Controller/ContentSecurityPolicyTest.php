<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Tests\Integration\ControllerTestCase;

/**
 * The Content Security Policy goes out in report-only mode on the pages, with a nonce that the page's own scripts (the importmap
 * included) carry; and what browsers report is accepted, publicly, without an answer.
 */
final class ContentSecurityPolicyTest extends ControllerTestCase
{
    public function testThePageCarriesAReportOnlyPolicyWhoseNonceItsScriptsUse(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $header = (string) $this->client->getResponse()->headers->get('Content-Security-Policy-Report-Only');
        self::assertFalse($this->client->getResponse()->headers->has('Content-Security-Policy'), 'observed, not enforced');
        self::assertMatchesRegularExpression("/script-src 'self' 'nonce-([A-Za-z0-9_-]+)'/", $header);
        self::assertStringContainsString('report-uri /csp-report', $header);
        preg_match("/'nonce-([A-Za-z0-9_-]+)'/", $header, $m);

        $scripts = $this->client->getCrawler()->filter('script');
        self::assertGreaterThan(0, $scripts->count());
        foreach ($scripts as $script) {
            self::assertSame($m[1], $script->getAttribute('nonce'), 'every script of the page carries this request\'s nonce');
        }

        $this->client->request('GET', '/login');
        self::assertStringNotContainsString($m[1], (string) $this->client->getResponse()->headers->get('Content-Security-Policy-Report-Only'), 'a new one per request');
    }

    /**
     * No script or stylesheet of a page comes from another origin: the policy only allows the application's own. AssetMapper
     * loads the importmap's polyfill (es-module-shims) from ga.jspm.io unless it is in importmap.php — a call to a third party
     * nobody asked for, and one the policy would block once enforced.
     */
    public function testNoScriptOrStylesheetComesFromAnotherOrigin(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();

        $sources = [...$crawler->filter('script[src]')->extract(['src']), ...$crawler->filter('link[href]')->extract(['href'])];
        self::assertNotEmpty($sources);
        foreach ($sources as $source) {
            self::assertDoesNotMatchRegularExpression('#^(https?:)?//#', $source, 'served by the application itself');
        }
        self::assertStringNotContainsString('jspm.io', (string) $this->client->getResponse()->getContent());
    }

    public function testAReportIsAcceptedWithoutLoggingIn(): void
    {
        $report = ['csp-report' => ['document-uri' => 'https://atica.test/actividades', 'violated-directive' => 'script-src-elem', 'blocked-uri' => 'inline']];
        $this->client->request('POST', '/csp-report', [], [], ['CONTENT_TYPE' => 'application/csp-report'], (string) json_encode($report));

        self::assertResponseStatusCodeSame(204);
    }

    public function testAnythingElseSentThereIsAlsoAnsweredWithNothing(): void
    {
        $this->client->request('POST', '/csp-report', [], [], ['CONTENT_TYPE' => 'application/json'], 'no es JSON');

        self::assertResponseStatusCodeSame(204);
    }
}
