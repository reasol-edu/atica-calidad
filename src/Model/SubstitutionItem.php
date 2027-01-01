<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Teacher;

/** Something a substitute has, or had and lost, as «Gestionar sustitución» shows it. */
final readonly class SubstitutionItem
{
    /**
     * @param string       $key   how the substitution records it ({@see \App\Service\TeacherReplacement})
     * @param string       $kind  `assignment` (a profile), `list` (a list item), `indicator`, `action`, `finding` or `audit`
     * @param string       $label «Tutor/a › 2º DAM», «Materia › 1º ESO › Física», «AM-3 · Revisar el plan»
     * @param Teacher|null $from  whom they have it for, when it comes from another substitution; who has it, when deciding how it ends
     */
    public function __construct(
        public string $key,
        public string $kind,
        public string $label,
        public ?Teacher $from = null,
    ) {}
}
