<?php

declare(strict_types=1);

namespace App\Tests\Unit\Model;

use App\Entity\Folder;
use App\Model\SiblingOrder;
use PHPUnit\Framework\TestCase;

final class SiblingOrderTest extends TestCase
{
    public function testMovesOnePlaceAndNumbersTheSiblings(): void
    {
        [$a, $b, $c] = $this->folders(10, 20, 30);

        self::assertTrue(SiblingOrder::move([$a, $b, $c], $c, -1));

        self::assertSame([0, 2, 1], [$a->getPosition(), $b->getPosition(), $c->getPosition()]);
    }

    public function testSwapsSiblingsThatSharedAPosition(): void
    {
        [$a, $b] = $this->folders(0, 0);

        self::assertTrue(SiblingOrder::move([$a, $b], $a, 1));

        self::assertSame([1, 0], [$a->getPosition(), $b->getPosition()]);
    }

    public function testDoesNotMovePastEitherEnd(): void
    {
        [$a, $b] = $this->folders(5, 5);

        self::assertFalse(SiblingOrder::move([$a, $b], $a, -1));
        self::assertFalse(SiblingOrder::move([$a, $b], $b, 1));
        self::assertSame([0, 1], [$a->getPosition(), $b->getPosition()]);
    }

    public function testIgnoresATargetThatIsNotAmongTheSiblings(): void
    {
        [$a, $b, $stranger] = $this->folders(3, 7, 1);

        self::assertFalse(SiblingOrder::move([$a, $b], $stranger, 1));
        self::assertSame([3, 7, 1], [$a->getPosition(), $b->getPosition(), $stranger->getPosition()]);
    }

    /** @return list<Folder> */
    private function folders(int ...$positions): array
    {
        return array_values(array_map(static fn (int $position): Folder => (new Folder())->setPosition($position), $positions));
    }
}
