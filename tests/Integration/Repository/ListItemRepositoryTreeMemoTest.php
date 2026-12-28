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

    /** One added after deleting another of the middle goes last, not to a place that is taken; and those in the same place keep an order. */
    public function testTheOrderOfTheElementsIsAlwaysTheSame(): void
    {
        /** @var ListItemRepository $items */
        $items  = self::getContainer()->get(ListItemRepository::class);
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->em->persist($centre);
        $this->em->flush();
        self::assertSame(0, $items->nextRootPosition($centre));
        $list = (new ListItem())->setEducationalCentre($centre)->setName('Materia');
        $this->em->persist($list);
        $this->em->flush();
        self::assertSame([1, 0], [$items->nextRootPosition($centre), $items->nextChildPosition($list)]);

        $children = [];
        foreach (['A', 'B', 'C'] as $position => $name) {
            $children[$name] = (new ListItem())->setEducationalCentre($centre)->setName($name)->setParent($list)->setPosition($position);
            $this->em->persist($children[$name]);
        }
        $this->em->flush();
        $this->em->remove($children['A']);
        $this->em->flush();
        self::assertSame(3, $items->nextChildPosition($list));

        // Of the versions before: two in the same place. The one created first goes first, also after it is written again.
        $this->em->persist((new ListItem())->setEducationalCentre($centre)->setName('D')->setParent($list)->setPosition(2));
        $this->em->flush();
        $children['C']->setName('C2');
        $this->em->flush();
        $names = static fn (array $found): array => array_map(static fn (ListItem $item): string => $item->getName(), $found);
        self::assertSame(['Materia', 'B', 'C2', 'D'], $names($items->findSubtree($list)));
        self::assertSame(['B', 'C2', 'D'], $names($items->findChildrenByParent($list)));
    }
}
