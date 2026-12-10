<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Positioned;

/**
 * The "move up / move down" of every hand-ordered list (categories, sections, folders, documents, catalogue items, profiles).
 */
final class SiblingOrder
{
    /**
     * Moves $target one place up ($direction -1) or down (+1) among $siblings, given in the order they are shown. The siblings are
     * numbered 0..n first: rows created before positions were assigned (or imported) can share one, and swapping two equal positions
     * would silently do nothing. Persisting is the caller's.
     *
     * @template T of Positioned
     *
     * @param list<T> $siblings
     * @param T       $target
     *
     * @return bool whether it moved (false at either end, or when $target is not among $siblings)
     */
    public static function move(array $siblings, Positioned $target, int $direction): bool
    {
        $index = array_search($target, $siblings, true);
        if ($index === false) {
            return false;
        }
        foreach ($siblings as $position => $sibling) {
            $sibling->setPosition($position);
        }

        $swapWith = $siblings[$index + $direction] ?? null;
        if ($swapWith === null) {
            return false;
        }
        $target->setPosition($index + $direction);
        $swapWith->setPosition($index);

        return true;
    }
}
