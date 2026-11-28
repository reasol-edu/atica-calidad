<?php

declare(strict_types=1);

namespace App\Tests\Integration\Repository;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Repository\ListItemRepository;
use App\Tests\Integration\RepositoryTestCase;

/**
 * The repository keeps the centre's tree for the request; any flush has to drop it, or a later read in the same request still holds
 * a deleted item (with its id unset by Doctrine: «$id must not be accessed before initialization», the 500 of v2.12.0) and misses an
 * added one.
 */
final class ListItemRepositoryTreeMemoTest extends RepositoryTestCase
{
    public function testAFlushDropsTheTreeKeptForTheRequest(): void
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $list   = (new ListItem())->setEducationalCentre($centre)->setName('Materia');
        $maths  = (new ListItem())->setEducationalCentre($centre)->setName('Matemáticas')->setParent($list);
        $this->em->persist($centre);
        $this->em->persist($list);
        $this->em->persist($maths);
        $this->em->flush();

        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertCount(2, $items->findSubtree($list), 'read once: the tree is now kept for the request');

        $this->em->remove($maths);
        $physics = (new ListItem())->setEducationalCentre($centre)->setName('Física')->setParent($list);
        $this->em->persist($physics);
        $this->em->flush();

        $names = array_map(static fn (ListItem $item): string => $item->getName(), $items->findSubtree($list));
        self::assertSame(['Materia', 'Física'], $names);
    }
}
