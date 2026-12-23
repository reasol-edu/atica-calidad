<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\ListItem;
use App\Model\ListItemAssociation;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;

/**
 * The associations of a list item of the tree: with the specific profiles (what the profile assignments inherit) and, on the list itself,
 * with other lists (an element of one is delivered together with the elements of the other) — saving them, the missing links and the
 * activities that would be split by a list. Used by ListItemTreeComponent.
 */
trait ListItemTreeLinkedLists
{
    // ── Associated lists (on the list itself) ────────────────────────────────

    /**
     * The lists of the centre the managed list can be associated with — itself too, on purpose: each group of «Grupo» delivered by
     * the tutor of that same group is an element linked to itself (what «Tutor/a › 1º ESO A» on «1º ESO A» became in 0e1).
     *
     * @return list<ListItem>
     */
    public function getLinkableLists(): array
    {
        return array_values($this->items->findRootsByCentre($this->centre));
    }

    /**
     * Saves the lists the managed list is associated with. Taking one away removes every association of its elements with that list:
     * the first time it says how many and waits for a confirmation.
     */
    #[LiveAction]
    public function saveLinkedLists(): void
    {
        $list = $this->managedList();
        if ($list === null) {
            return;
        }

        $byId = [];
        foreach ($this->getLinkableLists() as $candidate) {
            $byId[$candidate->getId()->toRfc4122()] = $candidate;
        }
        $wanted = [];
        foreach (array_unique(array_filter($this->linkedListIds, 'is_string')) as $id) {
            if (isset($byId[$id])) {
                $wanted[$id] = $byId[$id];
            }
        }

        $removed = array_values(array_filter($list->getLinkedLists(), static fn (ListItem $l): bool => !isset($wanted[$l->getId()->toRfc4122()])));
        $count   = 0;
        foreach ($removed as $gone) {
            $count += $this->linksTo($list, $gone);
        }
        $activities = $this->activitiesSplitBy($list, $removed);
        $confirmKey = implode(',', array_map(static fn (ListItem $l): string => $l->getId()->toRfc4122(), $removed));
        if (($count > 0 || $activities !== []) && $this->linkedListsConfirmKey !== $confirmKey) {
            $this->linkedListsConfirmKey        = $confirmKey;
            $this->linkedListsConfirmCount      = $count;
            $this->linkedListsConfirmActivities = $activities;

            return;
        }

        foreach ($removed as $gone) {
            foreach ($this->items->findSubtree($list) as $node) {
                $node->clearLinks($gone);
            }
            $list->removeLinkedList($gone);
        }
        foreach ($wanted as $linked) {
            $list->addLinkedList($linked);
        }
        $this->save();

        $this->linkedListsConfirmKey        = '';
        $this->linkedListsConfirmCount      = 0;
        $this->linkedListsConfirmActivities = [];
        $this->flashSuccess($this->t('responsibilities.lists.linked_lists.flash.saved'));
    }

    /**
     * The titles of the activities over $list (its root or a branch) that split their submissions by one of $lists: without the
     * association, their dimension takes every value for every element.
     *
     * @param list<ListItem> $lists
     *
     * @return list<string>
     */
    private function activitiesSplitBy(ListItem $list, array $lists): array
    {
        if ($lists === []) {
            return [];
        }
        $roots = [];
        foreach ($lists as $gone) {
            $roots[$gone->getRoot()->getId()->toRfc4122()] = true;
        }
        $titles = [];
        /** @var list<\App\Entity\Activity> $activities */
        $activities = $this->em->createQueryBuilder()
            ->select('DISTINCT a')->from(\App\Entity\Activity::class, 'a')
            ->join('a.dimensions', 'd')->join('a.category', 'c')
            ->where('c.educationalCentre = :centre')->setParameter('centre', $this->centre->getId(), 'uuid')
            ->getQuery()->getResult();
        foreach ($activities as $activity) {
            $item = $activity->getListItem();
            if ($item === null || $item->getRoot() !== $list->getRoot()) {
                continue;
            }
            foreach ($activity->getDimensions() as $dimension) {
                if (isset($roots[$dimension->getList()->getRoot()->getId()->toRfc4122()])) {
                    $titles[] = $activity->getTitle();
                    break;
                }
            }
        }
        sort($titles);

        return $titles;
    }

    #[LiveAction]
    public function cancelLinkedLists(): void
    {
        $this->linkedListsConfirmKey        = '';
        $this->linkedListsConfirmCount      = 0;
        $this->linkedListsConfirmActivities = [];
        $this->linkedListIds           = array_map(static fn (ListItem $l): string => $l->getId()->toRfc4122(), $this->managedList()?->getLinkedLists() ?? []);
    }

    /** How many own associations the elements of $list have with elements of $linkedList. */
    private function linksTo(ListItem $list, ListItem $linkedList): int
    {
        $count = 0;
        foreach ($this->items->findSubtree($list) as $node) {
            foreach ($node->getLinks() as $link) {
                if ($link->isUnder($linkedList)) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    /**
     * For each list the managed list is associated with, how many of its leaves have no element of it, own or inherited (after a
     * Séneca import, the new ones): what the counters at the top of the tree say, each one a filter. Only for the lists that most
     * leaves already have (at least half): there a leaf without one is something missing; in a list where associating is the
     * exception («Enseñanza» with «Grupo») the count would only be noise. The one being filtered by always stays.
     *
     * @return list<array{list: ListItem, missing: int}>
     */
    public function getMissingLinks(): array
    {
        $list = $this->root;
        if ($list === null) {
            return [];
        }

        $leaves = $this->items->findLeafDescendants($list);
        $result = [];
        foreach ($list->getLinkedLists() as $linkedList) {
            $missing = 0;
            foreach ($leaves as $leaf) {
                if (!$this->hasLinkInto($leaf, $linkedList)) {
                    ++$missing;
                }
            }
            $filtering = $linkedList->getId()->toRfc4122() === $this->onlyWithoutLinkTo;
            if ($filtering || ($missing > 0 && $missing * 2 <= count($leaves))) {
                $result[] = ['list' => $linkedList, 'missing' => $missing];
            }
        }

        return $result;
    }

    private function hasLinkInto(ListItem $item, ListItem $linkedList): bool
    {
        foreach ($item->getEffectiveAssociations() as $association) {
            if ($association->linked !== null && $association->linked->isUnder($linkedList)) {
                return true;
            }
        }

        return false;
    }

    /** Shows only the leaves with no element of that list (and the branches leading to them); the same id again shows everything. */
    #[LiveAction]
    public function toggleOnlyWithoutLink(#[LiveArg] string $listId): void
    {
        $this->onlyWithoutLinkTo = $this->onlyWithoutLinkTo === $listId ? '' : $listId;
        $this->onlyWithoutTeacher = false;
    }

    /** The list the tree is filtered by («sin Departamento»), or null. */
    private function withoutLinkList(): ?ListItem
    {
        if ($this->onlyWithoutLinkTo === '') {
            return null;
        }
        foreach ($this->root?->getLinkedLists() ?? [] as $linkedList) {
            if ($linkedList->getId()->toRfc4122() === $this->onlyWithoutLinkTo) {
                return $linkedList;
            }
        }

        return null;
    }

    /**
     * The tree's chips of an item: its own associations, short («Informática»), with the full label as the title. Inherited ones are
     * not repeated on every leaf.
     *
     * @return list<array{short: string, label: string}>
     */
    public function associationChips(ListItem $item): array
    {
        return array_map(static fn (ListItemAssociation $a): array => [
            'short' => $a->linked?->getName() ?? ($a->profile?->getName() ?? ''),
            'label' => $a->label(),
        ], $item->getAssociations());
    }
}
