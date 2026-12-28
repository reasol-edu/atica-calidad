<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Exception\TranslatableException;

/** A model cannot go while an activity is delivered with it, or something was: the reason names them. */
final class FormModelInUseException extends TranslatableException
{
    /** @param non-empty-list<string> $activities */
    public function __construct(string $model, array $activities)
    {
        $shown = \array_slice($activities, 0, 5);
        $more  = \count($activities) - \count($shown);
        parent::__construct('models.error.in_use', [
            '%model%'      => $model,
            '%activities%' => implode(', ', array_map(static fn (string $title): string => '«' . $title . '»', $shown)) . ($more > 0 ? ' (+' . $more . ')' : ''),
        ], null, 'forms');
    }
}
