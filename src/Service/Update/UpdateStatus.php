<?php

declare(strict_types=1);

namespace App\Service\Update;

/**
 * The installed version compared with the latest published one.
 *
 * `state`: «newer» (there is a later version; `version` and `url` say which), «current» (the installed one is the latest or newer),
 * «unknown» (it could not be checked) or «disabled» (the setting turns it off: no request was made).
 */
final readonly class UpdateStatus
{
    public const string NEWER    = 'newer';
    public const string CURRENT  = 'current';
    public const string UNKNOWN  = 'unknown';
    public const string DISABLED = 'disabled';

    public function __construct(
        public string $state,
        public ?string $version = null,
        public ?string $url = null,
    ) {}

    public function isNewer(): bool
    {
        return $this->state === self::NEWER;
    }
}
