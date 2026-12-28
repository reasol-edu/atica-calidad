<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\DocumentRevisionCheck;
use App\Service\Writing\RevisionCheckers;
use Twig\Attribute\AsTwigFunction;

/** What an open check («Revisado por») waits for: `waiting`, `nobody` or `lost`, the last part of the texts that say so (RevisionCheckers). */
final class RevisionCheckExtension
{
    public function __construct(
        private readonly RevisionCheckers $checkers,
    ) {}

    #[AsTwigFunction('check_state')]
    public function state(DocumentRevisionCheck $check): string
    {
        return $this->checkers->stateOf($check);
    }
}
