<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use Symfony\UX\LiveComponent\Attribute\PostHydrate;

/**
 * A live component asks who may use it on EVERY request, not only when the page renders it (mount()): its props come back from the
 * browser signed with the application secret only — not with the user —, so a page left open, or its props sent back later, would
 * otherwise keep working for someone who has lost the right since (a quality manager replaced, an admin demoted, a teacher who left
 * the centre). The component says what it requires in authorize(); mount() calls it too, once the props it checks are set.
 */
trait AuthorizedOnEveryRequest
{
    /** Throws an AccessDeniedException when the current user may not use this component (as it is: with its props). */
    abstract protected function authorize(): void;

    #[PostHydrate]
    public function authorizeAgain(): void
    {
        $this->authorize();
    }
}
