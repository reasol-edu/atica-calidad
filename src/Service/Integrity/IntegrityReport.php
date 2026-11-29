<?php

declare(strict_types=1);

namespace App\Service\Integrity;

/**
 * What RevisionIntegrity::verify() found, by link number. Each list is a different thing to tell an auditor: a link missing from
 * the chain ($missing), one that does not follow the previous ($broken) or whose content no longer gives its hash ($edited) — the
 * chain itself was tampered with —; a sealed revision deleted afterwards ($deleted: it was in the trash and was purged, or deleted
 * by hand), or whose version or file is no longer the sealed one ($changed); a file whose content is no longer what was sealed
 * ($files).
 */
final class IntegrityReport
{
    public int $links = 0;

    public int $filesChecked = 0;

    /** The last link's hash and number: what a timestamp certifies. */
    public ?string $head = null;

    public int $headedAt = 0;

    /** @var list<int> */
    public array $missing = [];

    /** @var list<int> */
    public array $broken = [];

    /** @var list<int> */
    public array $edited = [];

    /** @var list<int> */
    public array $deleted = [];

    /** @var list<int> */
    public array $changed = [];

    /** @var list<int> */
    public array $files = [];

    /** Whether the chain is whole and every sealed revision and file is as sealed (deleted revisions are reported, not failures). */
    public function isIntact(): bool
    {
        return $this->missing === [] && $this->broken === [] && $this->edited === [] && $this->changed === [] && $this->files === [];
    }
}
