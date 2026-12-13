<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The file of an import between its preview and its confirmation (today the teachers' one). It is kept as it came on the server and
 * read again on confirming, so what is applied never depends on data sent back by the form, only on which rows are ticked.
 *
 * It holds personal data (names and e-mails), so:
 *  - the folder and the files can only be read by the server's user (0700 / 0600);
 *  - the identifier is a UUID and has to match the one kept in the session of whoever uploaded the file;
 *  - a file that is not confirmed expires after an hour, and {@see \App\MessageHandler\PurgePendingImportsHandler} deletes it
 *    every quarter of an hour even if nobody imports again.
 *
 * It lives under `var/tmp`, not in the system's temporary folder: in Docker the worker (which runs that purge) is another
 * container that shares only `var/` with the web one.
 */
final class PendingImportStore
{
    /** How long a file that is not confirmed is kept. */
    public const int TTL_SECONDS = 3600;

    public function __construct(
        #[Autowire('%kernel.project_dir%/var/tmp')]
        private readonly string $tmpDir,
        /** Where earlier versions left the teachers' files (without expiry), or null for the system's temporary folder. */
        private readonly ?string $legacyDir = null,
    ) {}

    /** Keeps the content of a preview of `$kind` and returns its identifier (it stays tied to this session). */
    public function save(SessionInterface $session, string $kind, string $content): string
    {
        $this->purgeStale();

        $dir = $this->directory();
        if (!is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $id   = Uuid::v4()->toRfc4122();
        $path = $this->path($kind, $id);
        file_put_contents($path, $content);
        chmod($path, 0600);
        $session->set($this->sessionKey($kind), $id);

        return $id;
    }

    /** The content kept, or null if the identifier is not this session's, the file no longer exists or it has expired. */
    public function read(SessionInterface $session, string $kind, string $id): ?string
    {
        if (!Uuid::isValid($id) || $id !== $session->get($this->sessionKey($kind))) {
            return null;
        }

        $path = $this->path($kind, $id);
        if (!is_file($path) || $this->isStale($path)) {
            return null;
        }

        $content = file_get_contents($path);

        return $content === false ? null : $content;
    }

    /** Reads the content and deletes it: for a confirmation that cannot be repeated. */
    public function take(SessionInterface $session, string $kind, string $id): ?string
    {
        $content = $this->read($session, $kind, $id);
        $this->discard($session, $kind, $id);

        return $content;
    }

    /** Deletes the file (if it is this session's) and forgets the identifier. */
    public function discard(SessionInterface $session, string $kind, string $id): void
    {
        if (Uuid::isValid($id) && $id === $session->get($this->sessionKey($kind))) {
            @unlink($this->path($kind, $id));
        }
        $session->remove($this->sessionKey($kind));
    }

    public function directory(): string
    {
        return $this->tmpDir . '/imports';
    }

    /** Deletes the unconfirmed files older than an hour, also those in the folder of earlier versions. */
    public function purgeStale(): void
    {
        foreach ([$this->directory(), $this->legacyDir ?? sys_get_temp_dir() . '/atica-teacher-imports'] as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                if (is_file($file) && $this->isStale($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /** With `time()` and not the application's clock on purpose: it is compared with the file's real date (filemtime). */
    private function isStale(string $path): bool
    {
        return (int) filemtime($path) < time() - self::TTL_SECONDS;
    }

    private function path(string $kind, string $id): string
    {
        return $this->directory() . '/' . $this->safeKind($kind) . '-' . $id;
    }

    private function sessionKey(string $kind): string
    {
        return 'pending_import.' . $this->safeKind($kind);
    }

    /** The kind is part of the file's name: only lowercase letters and underscore. */
    private function safeKind(string $kind): string
    {
        if (preg_match('/^[a-z_]+$/', $kind) !== 1) {
            throw new \InvalidArgumentException('Not a valid import kind: ' . $kind);
        }

        return $kind;
    }
}
