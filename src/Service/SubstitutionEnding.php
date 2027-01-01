<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Teacher;
use App\Model\SubstitutionItem;

/** What there is to decide when a teacher comes back: what becomes theirs, what they no longer have and who leaves the year. */
final readonly class SubstitutionEnding
{
    /**
     * @param array<string, SubstitutionItem> $gained   the responsibilities handed over and whatever their substitutes were given during
     *                                                  the substitution, by key
     * @param array<string, true>             $proposed the keys of `gained` that usually go to whoever comes back
     * @param array<string, SubstitutionItem> $lost     what was taken away from them and whoever comes back keeps, by key
     * @param list<Teacher>                   $leavers  who can leave the year
     * @param list<Teacher>                   $leaving  who usually leaves it: those with nothing else in it
     */
    public function __construct(
        public array $gained = [],
        public array $proposed = [],
        public array $lost = [],
        public array $leavers = [],
        public array $leaving = [],
    ) {}
}
