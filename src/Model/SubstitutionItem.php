<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Teacher;

/** Something a substitute has, or had and lost, as «Gestionar sustitución» shows it: a profile assignment or a list item. */
final readonly class SubstitutionItem
{
    /**
     * @param bool                    $isProfile a profile assignment; otherwise, the association with a list item
     * @param string                  $label     «Tutor/a › 2º DAM», «Materia › 1º ESO › Física»
     * @param Teacher|null            $from      whom they have it for, when it comes from another substitution
     * @param \DateTimeImmutable|null $lostOn    the day they lost it, when they no longer have it
     */
    public function __construct(
        public bool $isProfile,
        public string $label,
        public ?Teacher $from = null,
        public ?\DateTimeImmutable $lostOn = null,
    ) {}
}
