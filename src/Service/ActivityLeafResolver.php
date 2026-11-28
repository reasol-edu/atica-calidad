<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\Document;
use App\Entity\ListItem;
use App\Repository\ListItemRepository;

/**
 * How the submissions of an activity pinned to a catalogue element are named after their leaf, and which leaf (and which value with
 * dates) a delivered document was for — read from the slot it was delivered for (ActivitySlot), never from its name. Dependent only on
 * the list tree, so that both ActivitySubmissionSlotBuilder (which builds the slots) and DocumentTreeAccessChecker (which the slot
 * builder itself depends on) can use it without depending on each other.
 */
final class ActivityLeafResolver
{
    public function __construct(
        private readonly ListItemRepository $listItems,
    ) {}

    /**
     * A submission's name: the list path from just under the activity's selected element down to
     * the leaf, joined with " › " (e.g. selecting "Materias" names a leaf "Ciencias › Física").
     * A leaf directly under the selected element — or the selected element itself, when a leaf was
     * picked — is just its own name. With $fullPath false (the activity's «solo el nombre del elemento»
     * setting) it is the leaf's own name whatever its depth («Física»): then two leaves with the same
     * name would be the same submission, which the form refuses (see ActivitySubmissionSlotBuilder::duplicateLeafNames()).
     */
    public function submissionName(ListItem $selected, ListItem $leaf, bool $fullPath = true): string
    {
        if (!$fullPath) {
            return $leaf->getName();
        }

        $trail = [];
        for ($node = $leaf; $node !== null && $node !== $selected; $node = $node->getParent()) {
            array_unshift($trail, $node->getName());
        }

        return $trail === [] ? $leaf->getName() : implode(' › ', $trail);
    }

    /**
     * The leaf of $activity's own list item a persisted $document was delivered for: the element of its slot. Used wherever something
     * about $document needs to know which leaf (if any) it belongs to — the teachers of that element, deciding whether it's a past
     * occurrence's submission. Null when the activity has no list item, for a grouped submission and for a document with no slot.
     */
    public function findLeafForDocument(Activity $activity, Document $document): ?ListItem
    {
        // The element of the slot it was delivered for — a reference, never worked out from the name (which a rename changes). Null
        // for a grouped submission («Informática · 1ª»: only values) and for a document delivered for no slot.
        return $activity->getListItem() === null ? null : $document->getActivitySlot()?->getElement();
    }

    /**
     * The catalogue element whose dates $document's submission follows: the value of the activity's dimension with dates in its
     * slot's combination, or else the element it was delivered for (findLeafForDocument()).
     */
    public function findDeadlineItemForDocument(Activity $activity, Document $document): ?ListItem
    {
        $values = $document->getActivitySlot()?->getValues() ?? [];
        foreach ($activity->getDimensions() as $index => $dimension) {
            if ($dimension->isDated() && isset($values[$index])) {
                return $values[$index];
            }
        }

        return $this->findLeafForDocument($activity, $document);
    }

    /**
     * THE rule of which element gives the dates of a combination: the value, in $combination (ids joined by «+», in the dimensions'
     * order), of the activity's dimension with dates. Null without a combination, without a dimension with dates or when the value is
     * no longer one of its leaves — then the element's own dates apply. ActivitySubmissionSlot::deadlineItem() applies the same rule
     * to the values a slot already holds.
     */
    public function datedValueOf(Activity $activity, ?string $combination): ?ListItem
    {
        if ($combination === null || $combination === '') {
            return null;
        }
        $ids = explode('+', $combination);
        foreach ($activity->getDimensions() as $index => $dimension) {
            if ($dimension->isDated() && isset($ids[$index])) {
                return $this->valueOf($dimension, $ids[$index]);
            }
        }

        return null;
    }

    /**
     * The values a combination key («id+id», ActivitySubmissionSlot::combinationKey()) names, in its order, read from the leaves of
     * the activity's dimensions — never any list item an id could name: [] without one, null when one is not a value of the dimension
     * at its position (or the key has another number of parts).
     *
     * @return list<ListItem>|null
     */
    public function valuesOf(Activity $activity, ?string $combination): ?array
    {
        if ($combination === null || $combination === '') {
            return [];
        }
        $ids        = explode('+', $combination);
        $dimensions = $activity->getDimensions();
        if (count($ids) !== count($dimensions)) {
            return null;
        }
        $values = [];
        foreach ($dimensions as $position => $dimension) {
            $value = $this->valueOf($dimension, $ids[$position]);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        return $values;
    }

    /** THE lookup of a combination's id: the leaf of the dimension's list with that id (RFC4122), null if it is not one of them. */
    private function valueOf(\App\Entity\ActivityDimension $dimension, string $id): ?ListItem
    {
        foreach ($this->listItems->findLeafDescendants($dimension->getList()) as $value) {
            if ($value->getId()->toRfc4122() === $id) {
                return $value;
            }
        }

        return null;
    }

}
