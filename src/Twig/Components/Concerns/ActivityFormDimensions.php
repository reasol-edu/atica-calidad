<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\Activity;
use App\Entity\ActivityDimension;
use App\Entity\ListItem;
use App\Model\ProfileAssignmentRow;

/**
 * The dimensions of the activity form: the lists an activity is delivered by besides its element (an evaluation, a group…), which one
 * has the dates, the elements still without values, and the deadline-override rows per leaf. Part of ActivityFormOptions (which uses it);
 * it reads the form's properties declared there.
 */
trait ActivityFormDimensions
{
    /**
     * Leaf descendants of the activity form's currently selected list item — one deadline-override
     * row is offered per leaf (see Activity::getDeadlineOverride()). Empty while the form has no
     * list item selected, same as an activity without one never splitting its submissions by leaf.
     *
     * @return ListItem[]
     */
    public function getFormListItemLeaves(): array
    {
        // With a list that marks the dates («Evaluación»), the dates are its values' — one row each — and not the elements'.
        $dated = $this->getFormDatedDimension();
        if ($dated !== null) {
            return $this->listItems->findLeafDescendants($dated);
        }
        if ($this->formListItemId === '') {
            return [];
        }

        $root = $this->listItems->findByIdAndCentre($this->formListItemId, $this->centre);

        return $root === null ? [] : $this->listItems->findLeafDescendants($root);
    }

    /** @return list<ListItem> the lists of «Una entrega por», in order — those that still exist in the centre */
    public function getFormDimensionLists(): array
    {
        $lists = [];
        foreach (array_unique(array_filter($this->formDimensionIds, 'is_string')) as $id) {
            $list = $this->listItems->findByIdAndCentre($id, $this->centre);
            if ($list !== null) {
                $lists[] = $list;
            }
        }

        return $lists;
    }

    /** The list of «Una entrega por» that marks the dates, if one is chosen (and still one of them). */
    public function getFormDatedDimension(): ?ListItem
    {
        if ($this->formDatedDimensionId === '' || !in_array($this->formDatedDimensionId, $this->formDimensionIds, true) || $this->formFolderId === '') {
            return null;
        }

        return $this->listItems->findByIdAndCentre($this->formDatedDimensionId, $this->centre);
    }

    /**
     * Each list of «Una entrega por» as the form shows it: its path, whether it is associated with the activity's list (each element
     * takes its own values) or free (every element, all of them), whether it marks the dates, and how many values it has.
     *
     * @return list<array{id: string, label: string, associated: bool, dated: bool, values: int}>
     */
    public function getFormDimensions(): array
    {
        $listItem = $this->formListItemId === '' ? null : $this->listItems->findByIdAndCentre($this->formListItemId, $this->centre);
        // Without an element of the activity's own, the subprofiles of the folder's upload rows are the elements (a group, for
        // «Tutor/a»): a list their list declares associated is shared out by their associations (ActivitySubmissionSlotBuilder).
        $subprofiles = $listItem === null && $this->formFolderId !== ''
            ? array_values(array_filter(array_map(static fn (ProfileAssignmentRow $row): ?ListItem => $row->listItem, $this->getFormUploadRows())))
            : [];
        $rows = [];
        foreach ($this->getFormDimensionLists() as $list) {
            $id     = $list->getId()->toRfc4122();
            $rows[] = [
                'id'         => $id,
                'label'      => $this->getListItemLabel($list),
                'associated' => $listItem !== null
                    ? $listItem->hasLinkedList($list)
                    : array_filter($subprofiles, static fn (ListItem $subprofile): bool => $subprofile->hasLinkedList($list)) !== [],
                'dated'      => $id === $this->formDatedDimensionId,
                'values'     => \count($this->listItems->findLeafDescendants($list)),
            ];
        }

        return $rows;
    }

    /** @return list<ListItem> what «Añadir lista» offers: the catalogue's nodes with leaves, not the activity's list nor already chosen */
    public function getFormDimensionChoices(): array
    {
        $listItem = $this->formListItemId === '' ? null : $this->listItems->findByIdAndCentre($this->formListItemId, $this->centre);
        $chosen   = array_flip($this->formDimensionIds);

        return array_values(array_filter(
            $this->getAvailableListItems(),
            static fn (ListItem $item): bool => !$item->isLeaf() && !isset($chosen[$item->getId()->toRfc4122()])
                && ($listItem === null || (!$item->isUnder($listItem) && !$listItem->isUnder($item))),
        ));
    }

    /**
     * For each associated list of «Una entrega por», how many elements of the activity's list have none of its values: they ask for
     * nothing («37 materias sin Evaluación no piden entrega»).
     *
     * @return list<array{list: string, count: int}>
     */
    public function getFormElementsWithoutValues(): array
    {
        $listItem = $this->formListItemId === '' ? null : $this->listItems->findByIdAndCentre($this->formListItemId, $this->centre);
        if ($listItem === null || $this->formFolderId === '') {
            return [];
        }
        $out    = [];
        $leaves = $this->listItems->findLeafDescendants($listItem);
        foreach ($this->getFormDimensionLists() as $list) {
            if (!$listItem->hasLinkedList($list)) {
                continue;
            }
            $count = 0;
            foreach ($leaves as $leaf) {
                if ($this->submissionSlots->valuesOf($leaf, $listItem, [$list])[0] === []) {
                    ++$count;
                }
            }
            if ($count > 0) {
                $out[] = ['list' => $list->getRoot()->getName(), 'count' => $count];
            }
        }

        return $out;
    }

    /** LiveProp(onUpdated:) of «Añadir lista»: the picked node joins «Una entrega por» (at most ActivityDimension::MAX), the picker empties. */
    public function onFormDimensionToAdd(): void
    {
        $id                       = $this->formDimensionToAdd;
        $this->formDimensionToAdd = '';
        foreach ($this->getFormDimensionChoices() as $choice) {
            if ($choice->getId()->toRfc4122() === $id && \count($this->formDimensionIds) < \App\Entity\ActivityDimension::MAX) {
                $this->formDimensionIds[] = $id;
            }
        }
        $this->onFormDimensionsChanged();
    }

    /** The rows of the dates follow the list that marks them: they are seeded again. */
    public function onFormDimensionsChanged(): void
    {
        $this->seedOverrideArraysForCurrentListItem();
    }

    #[\Symfony\UX\LiveComponent\Attribute\LiveAction]
    public function removeFormDimension(#[\Symfony\UX\LiveComponent\Attribute\LiveArg] string $id): void
    {
        $this->formDimensionIds = array_values(array_filter($this->formDimensionIds, static fn (string $d): bool => $d !== $id));
        if ($this->formDatedDimensionId === $id) {
            $this->formDatedDimensionId = '';
        }
        $this->onFormDimensionsChanged();
    }

    #[\Symfony\UX\LiveComponent\Attribute\LiveAction]
    public function moveFormDimension(#[\Symfony\UX\LiveComponent\Attribute\LiveArg] string $id, #[\Symfony\UX\LiveComponent\Attribute\LiveArg] int $direction): void
    {
        $ids   = $this->formDimensionIds;
        $index = array_search($id, $ids, true);
        if ($index === false) {
            return;
        }
        $to = $index + ($direction < 0 ? -1 : 1);
        if (!isset($ids[$to])) {
            return;
        }
        [$ids[$index], $ids[$to]] = [$ids[$to], $ids[$index]];
        $this->formDimensionIds   = array_values($ids);
    }

    /**
     * Whether the activity being edited already has something delivered or drafted this academic year: then how its submissions are
     * split («Una entrega por», its element, whether elements are gathered) can no longer change — every key would.
     */
    public function isFormSplitLocked(): bool
    {
        $activity = $this->formActivityId === '' ? null : $this->findActivity($this->formActivityId);
        if ($activity === null) {
            return false;
        }
        $folder = $activity->getFolder();
        $cycle  = $this->deadline->currentCycleKey($activity);

        return ($folder !== null && $this->documents->findByFolderAndCycleYearWithRevisions($folder, $cycle) !== [])
            || $this->formSubmissions->findByActivityCycle($activity, $cycle) !== [];
    }

    /**
     * Re-keys the four override LiveProps to exactly the current $formListItemId's leaves — every
     * leaf gets an entry (blank unless it already had one), and a leaf that's no longer under the
     * selected list item is dropped. Needed because LiveComponent's array-prop bracket binding
     * (data-model="...[leafId]") can only ever target a key the prop's *initial, server-rendered*
     * JSON for that leaf already has: an empty array serialises as JSON `[]`, not `{}`, so a brand
     * new leaf with no prior entry is otherwise unreachable from the browser. Called by
     * onFormListItemIdChanged() (see LiveProp(onUpdated:) above) whenever the list item changes
     * interactively, and once more from startEditActivity() for the form's very first render.
     */
    private function seedOverrideArraysForCurrentListItem(): void
    {
        $leafIds = array_map(static fn (ListItem $l): string => $l->getId()->toRfc4122(), $this->getFormListItemLeaves());

        $this->formOverrideStartDay   = $this->reseedOverrideArray($this->formOverrideStartDay, $leafIds);
        $this->formOverrideStartMonth = $this->reseedOverrideArray($this->formOverrideStartMonth, $leafIds);
        $this->formOverrideEndDay     = $this->reseedOverrideArray($this->formOverrideEndDay, $leafIds);
        $this->formOverrideEndMonth   = $this->reseedOverrideArray($this->formOverrideEndMonth, $leafIds);
    }

    /**
     * @param  array<string, string> $current
     * @param  string[]              $leafIds
     * @return array<string, string>
     */
    private function reseedOverrideArray(array $current, array $leafIds): array
    {
        $seeded = [];
        foreach ($leafIds as $leafId) {
            $seeded[$leafId] = $current[$leafId] ?? '';
        }

        return $seeded;
    }
}
