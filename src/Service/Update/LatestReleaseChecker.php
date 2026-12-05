<?php

declare(strict_types=1);

namespace App\Service\Update;

use App\Service\AppSettingsInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Finds out the latest published version of ÁTICA Calidad (GitHub releases) to tell the administrators (from GestConv+).
 *
 * It is an outgoing request from the server, so — as everything that contacts a third party here — it is **off** unless the
 * global setting `updates.check_enabled` turns it on. With a short timeout, and its result cached: 24 hours when it worked and 1
 * hour when it failed, so a server without internet access does not wait on every load of the panel. It sends nothing about the
 * centre; it only receives the version number, and **never** shows the release's text (third-party content).
 */
final class LatestReleaseChecker
{
    public const string SETTING = 'updates.check_enabled';

    private const string CACHE_KEY = 'latest_release_v1';
    private const int TTL_OK       = 86400;
    private const int TTL_FAILURE  = 3600;
    private const float TIMEOUT    = 3.0;

    public function __construct(
        private readonly HttpClientInterface $client,
        #[Autowire(service: 'app.update_check')]
        private readonly CacheInterface $cache,
        private readonly AppSettingsInterface $settings,
        #[Autowire('%app.repository%')]
        private readonly string $repository,
        #[Autowire('%app.version%')]
        private readonly string $currentVersion,
    ) {}

    public function isEnabled(): bool
    {
        // Without its definition (a database not migrated yet) it stays off, like its default.
        return $this->settings->getGlobal(self::SETTING) === true;
    }

    public function status(): UpdateStatus
    {
        if (!$this->isEnabled()) {
            return new UpdateStatus(UpdateStatus::DISABLED);
        }

        /** @var array{version?: string, url?: string}|null $latest */
        $latest = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): ?array {
            $release = $this->fetch();
            $item->expiresAfter($release === null ? self::TTL_FAILURE : self::TTL_OK);

            return $release;
        });

        if (!\is_array($latest) || !isset($latest['version'], $latest['url'])) {
            return new UpdateStatus(UpdateStatus::UNKNOWN);
        }

        return version_compare($latest['version'], $this->currentVersion, '>')
            ? new UpdateStatus(UpdateStatus::NEWER, $latest['version'], $latest['url'])
            : new UpdateStatus(UpdateStatus::CURRENT, $latest['version'], $latest['url']);
    }

    /** @return array{version: string, url: string}|null null when it could not be checked or the answer is not a valid release */
    private function fetch(): ?array
    {
        if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/?$#', $this->repository, $match) !== 1) {
            return null;
        }

        try {
            $response = $this->client->request('GET', 'https://api.github.com/repos/' . $match[1] . '/releases/latest', [
                'headers'      => ['Accept' => 'application/vnd.github+json', 'User-Agent' => 'ATICA-Calidad/' . $this->currentVersion],
                'timeout'      => self::TIMEOUT,
                'max_duration' => self::TIMEOUT + 1,
            ]);
            if ($response->getStatusCode() !== 200) {
                return null;
            }
            $data = $response->toArray();
        } catch (\Throwable) {
            return null;
        }

        $tag = $data['tag_name'] ?? null;
        if (!\is_string($tag) || preg_match('/^v?(\d+\.\d+\.\d+)$/', $tag, $version) !== 1) {
            return null;
        }

        // The address is built here instead of trusting the answer: it always points to the project's repository.
        return ['version' => $version[1], 'url' => rtrim($this->repository, '/') . '/releases/tag/' . $tag];
    }
}
