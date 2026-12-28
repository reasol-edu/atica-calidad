<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Exception\TranslatableException;

/** Something that cannot be done with a document being written; the reason is a translation (domain `writing`, keys «error.*»). */
final class WritingException extends TranslatableException
{
    /** @param array<string, mixed> $parameters */
    public function __construct(public readonly string $reason, array $parameters = [])
    {
        parent::__construct('error.' . $reason, $parameters, null, 'writing');
    }
}
