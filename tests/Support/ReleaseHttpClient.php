<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The tests' HTTP client for the latest-version check: it never goes out to the network. By default the check «fails» (as on a
 * server without internet); willPublish() and willReturnStatus() set the answer and $requests counts the requests.
 *
 * The state is static because the test client may reboot the kernel between requests, and the container with it: an instance
 * would not survive. Call clear() at the start of each test.
 */
final class ReleaseHttpClient extends MockHttpClient
{
    public static int $requests = 0;
    public static string $lastUrl = '';

    /** @var array<mixed> */
    public static array $lastHeaders = [];

    /** @var array{status: int, body: string}|null */
    private static ?array $next = null;

    public function __construct()
    {
        parent::__construct(static function (string $method, string $url, array $options): MockResponse {
            ++self::$requests;
            self::$lastUrl     = $url;
            self::$lastHeaders = $options['headers'] ?? [];

            if (self::$next === null) {
                throw new TransportException('no network in the tests');
            }

            return new MockResponse(self::$next['body'], ['http_code' => self::$next['status'], 'response_headers' => ['content-type' => 'application/json']]);
        });
    }

    public static function clear(): void
    {
        self::$requests    = 0;
        self::$lastUrl     = '';
        self::$lastHeaders = [];
        self::$next        = null;
    }

    /** A release whose own address and text point elsewhere: the application must use neither. */
    public static function willPublish(string $tag): void
    {
        self::$next = ['status' => 200, 'body' => json_encode([
            'tag_name' => $tag,
            'html_url' => 'https://evil.example/' . $tag,
            'body'     => '<script>alert(1)</script> Notas de la release',
        ], JSON_THROW_ON_ERROR)];
    }

    public static function willReturnStatus(int $status, string $body = '{}'): void
    {
        self::$next = ['status' => $status, 'body' => $body];
    }
}
