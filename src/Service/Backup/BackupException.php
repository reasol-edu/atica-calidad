<?php

declare(strict_types=1);

namespace App\Service\Backup;

use App\Exception\TranslatableException;

/**
 * Something went wrong around a backup: it cannot be created, read or restored, a restore process cannot be started, the restore
 * state cannot be written. The reason is a translation (domain `admin`, keys «backup.reason.*») with its parameters: see
 * TranslatableException for how it is shown and logged. (Brought from GestConv+: before, the reasons were English text inside
 * Spanish messages.)
 */
class BackupException extends TranslatableException
{
    /** @param array<string, mixed> $parameters */
    public function __construct(string $key, array $parameters = [], ?\Throwable $previous = null)
    {
        parent::__construct($key, $parameters, $previous, 'admin');
    }
}
