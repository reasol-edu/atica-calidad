<?php

declare(strict_types=1);

namespace App\Entity;

/** An entity kept in a hand-made order among its siblings (a tree level, a folder's documents): see App\Model\SiblingOrder. */
interface Positioned
{
    public function getPosition(): int;

    public function setPosition(int $position): static;
}
