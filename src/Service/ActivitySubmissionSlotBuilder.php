<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivitySubmissionScope;
use App\Entity\Document;
use App\Entity\ListItem;
use App\Entity\Teacher;
use App\Model\ActivitySubmissionSlot;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentRepository;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileAssignmentRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Builds the flat list of submissions an activity expects, and resolves each one to its Document
 * if anyone has already uploaded it. See DocumentTreeAccessChecker::getFolderUploadRows() for the
 * folder-side half of this (which profile/subprofile rows the folder accepts for upload) and
 * ListItemOwners for the associations of a list item (ListItem::getEffectiveAssociations()) that
 * let a row produce more than one named submission (and a leaf be owed by more than one row).
 *
 * Teachers-holding-a-profile/listItem lookups are memoized per (profile, listItem) for the life of
 * the request and, within one buildSlots() call, resolved in a single batched query rather than
 * one query per row: an Individual-scope activity needs it once per folder-upload row, and a
 * caller building slots for many activities (e.g. the "Mis actividades" tab) ends up asking many
 * different combinations — batching turns "N queries, one per row" into "one query per activity
 * with anything left uncached", and the cache then collapses repeats across activities that share
 * a category/folder. Caches Teacher entities, so — like ProfileAssignmentRowBuilder — it
 * implements ResetInterface to clear at the same point Doctrine resets its identity map, rather
 * than risk comparing a stale, detached entity against a freshly-hydrated one.
 */
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::onClear)]
final class ActivitySubmissionSlotBuilder implements ResetInterface
{
    /** @var array<string, Teacher[]> */
    private array $teachersHoldingCache = [];

    /** @var array<string, array<string, Document>> the folder's documents of one cycle year by their slot's key, keyed "folderId|cycleYear" */
    private array $documentsByFolderCycle = [];

    public function __construct(
        private readonly DocumentTreeAccessChecker $access,
        private readonly ListItemRepository $listItems,
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly DocumentRepository $documents,
        private readonly ActivityDeadlineChecker $deadline,
        private readonly ActivityLeafResolver $leaves,
        private readonly ListItemOwners $owners,
        private readonly LeafTeachers $leafTeachers,
    ) {}

    /** @var array<string, array<string, int>> by dimension: the names two of its values share (see combinationName()) */
    private array $repeatedNames = [];

    public function reset(): void
    {
        $this->teachersHoldingCache  = [];
        $this->documentsByFolderCycle = [];
        $this->repeatedNames          = [];
        $this->slotsByActivity        = [];
    }

    /**
     * The slots of each activity already worked out in this request, by activity and what decides them: a screen listing everybody's
     * obligations asks for them once per owner and slot (hundreds of times), and each time they cost the walk of its whole list.
     * Keyed by the activity's settings too, so one edited and not yet saved is worked out again; dropped by any flush.
     *
     * @var array<string, ActivitySubmissionSlot[]>
     */
    private array $slotsByActivity = [];

    /** @return ActivitySubmissionSlot[] */
    public function buildSlots(Activity $activity): array
    {
        $folder = $activity->getFolder();
        if ($folder === null) {
            return [];
        }

        $key = implode('|', [
            spl_object_id($activity), spl_object_id($folder), $activity->getListItem() === null ? '' : spl_object_id($activity->getListItem()),
            $activity->getSubmissionScope()->value, (int) $activity->isSubmissionNameFullPath(), (int) $activity->isSplitByElement(),
            (int) $activity->isTeachersDeliver(),
            implode(',', array_map(static fn (\App\Entity\ActivityDimension $d): int => spl_object_id($d->getList()), $activity->getDimensions())),
        ]);

        return $this->slotsByActivity[$key] ??= $this->buildSlotsFor(
            $activity->getListItem(),
            $activity->getSubmissionScope(),
            $this->access->getFolderUploadRows($folder),
            $activity->isSubmissionNameFullPath(),
            array_map(static fn (\App\Entity\ActivityDimension $d): ListItem => $d->getList(), $activity->getDimensions()),
            $activity->isSplitByElement(),
            $activity->isTeachersDeliver() ? $activity->getCategory()->getEducationalCentre() : null,
        );
    }

    /**
     * What the activity asks of each profile and subprofile, whoever has it — even nobody: the slots of the shared scope, also for an
     * individual one (whose buildSlots() are one per teacher). For what is said of the profiles and not of the people.
     *
     * @return ActivitySubmissionSlot[]
     */
    public function buildSlotsByRow(Activity $activity): array
    {
        $folder = $activity->getFolder();
        if ($folder === null || $activity->getSubmissionScope() !== ActivitySubmissionScope::Individual) {
            return $this->buildSlots($activity);
        }

        return $this->buildSlotsFor(
            $activity->getListItem(),
            ActivitySubmissionScope::ByProfile,
            $this->access->getFolderUploadRows($folder),
            $activity->isSubmissionNameFullPath(),
            array_map(static fn (\App\Entity\ActivityDimension $d): ListItem => $d->getList(), $activity->getDimensions()),
            $activity->isSplitByElement(),
        );
    }

    /**
     * The slots for an activity described by plain values instead of a saved one — what the
     * activity form uses to say how many submissions the settings being edited would ask for.
     *
     * With dimensions, every slot is one combination of its element with one value of each dimension (ActivityDimension): of an
     * associated one (the activity's list declares its list associated), the values the element is linked to — none, no slot —; of a
     * free one, all of them. Without $splitByElement, the elements an owner owes are gathered: one slot per owner and combination.
     *
     * Individual: one slot per teacher who holds the row's profile — and, with $teachersOf (the activity asks the teachers associated
     * with each element, Activity::isTeachersDeliver(); the centre whose active course counts), one more per teacher associated with
     * the slot's element, own or inherited, who does not hold it: each delivers their own.
     *
     * @param ProfileAssignmentRow[] $uploadRows see DocumentTreeAccessChecker::getFolderUploadRows()
     * @param bool                   $fullPath   how the leaves are named, see submissionName()
     * @param list<ListItem>         $dimensions the lists of the dimensions, in order
     *
     * @return ActivitySubmissionSlot[]
     */
    public function buildSlotsFor(?ListItem $listItem, ActivitySubmissionScope $scope, array $uploadRows, bool $fullPath = true, array $dimensions = [], bool $splitByElement = true, ?\App\Entity\EducationalCentre $teachersOf = null): array
    {
        $rowSlots = $listItem === null
            ? $this->plainRowSlots($uploadRows, $dimensions)
            : $this->listItemRowSlots($listItem, $uploadRows, $fullPath, $dimensions, $splitByElement);

        if ($scope !== ActivitySubmissionScope::Individual) {
            return $rowSlots;
        }

        $this->warmTeachersHoldingCache($rowSlots);

        $slots = [];
        foreach ($rowSlots as $slot) {
            $key      = ProfileAssignmentRow::keyFor($slot->profile, $slot->listItem);
            $teachers = [];
            foreach ($this->teachersHoldingCache[$key] ?? [] as $teacher) {
                $teachers[$teacher->getId()->toRfc4122()] = $teacher;
            }
            if ($teachersOf !== null && $slot->nameListItem !== null) {
                foreach ($this->leafTeachers->ofLeaf($slot->nameListItem, $teachersOf) as $teacher) {
                    $teachers[$teacher->getId()->toRfc4122()] ??= $teacher;
                }
            }
            foreach ($teachers as $teacher) {
                $slots[] = new ActivitySubmissionSlot($slot->profile, $slot->listItem, $slot->nameListItem, $slot->displayName, $teacher, $slot->ownerLabel, $slot->combination);
            }
        }

        return $slots;
    }

    /** @param ActivitySubmissionSlot[] $rowSlots */
    private function warmTeachersHoldingCache(array $rowSlots): void
    {
        $pending = [];
        foreach ($rowSlots as $slot) {
            $key = ProfileAssignmentRow::keyFor($slot->profile, $slot->listItem);
            if (!isset($this->teachersHoldingCache[$key])) {
                $pending[$key] = [$slot->profile, $slot->listItem];
            }
        }

        if ($pending === []) {
            return;
        }

        foreach ($this->assignments->findTeachersHoldingProfileAndListItemForPairs(array_values($pending)) as $key => $teachers) {
            $this->teachersHoldingCache[$key] = $teachers;
        }
    }

    /**
     * One shared slot per folder upload row, named after the row's profile/subprofile — the shape
     * an activity's submissions take when it isn't pinned to a list element.
     *
     * With dimensions, one per row and combination. There is no element of the activity's own, but the row's subprofile is one (a
     * group, for «Tutor/a»): when its list declares a dimension's list associated, the row gets the values its associations cover,
     * own or inherited (valuesOf(), as an element would: «1ª, 2ª, Ord.» for the ESO groups, other ones for FP) — none, no slot. A
     * dimension its list does not declare, and a row of a plain profile (no subprofile), take all of them.
     *
     * @param  ProfileAssignmentRow[] $uploadRows
     * @param  list<ListItem>         $dimensions
     * @return ActivitySubmissionSlot[]
     */
    private function plainRowSlots(array $uploadRows, array $dimensions = []): array
    {
        $all   = array_map(fn (ListItem $dimension): array => array_values($this->listItems->findLeafDescendants($dimension)), $dimensions);
        $slots = [];
        foreach ($uploadRows as $row) {
            $values = $row->listItem === null || $dimensions === [] ? $all : $this->valuesOf($row->listItem, $row->listItem, $dimensions);
            foreach (self::product($values) as $combination) {
                $slots[] = new ActivitySubmissionSlot($row->profile, $row->listItem, null, $this->combinationName($row->displayName, $combination, $dimensions), null, null, $combination);
            }
        }

        return $slots;
    }

    /**
     * One slot per leaf descendant of the activity's selected list element (so selecting a branch
     * pulls in every leaf under it) and per folder upload row that owns it, each named with its
     * path below that element — see uploadRowsForLeaf() for who owns a leaf. With dimensions, one
     * per combination of each, and without $splitByElement one per owner and combination.
     *
     * @param  ProfileAssignmentRow[] $uploadRows
     * @param  list<ListItem>         $dimensions
     * @return ActivitySubmissionSlot[]
     */
    private function listItemRowSlots(ListItem $listItem, array $uploadRows, bool $fullPath, array $dimensions = [], bool $splitByElement = true): array
    {
        $slots   = [];
        $perName = [];
        $grouped = [];
        foreach ($this->listItems->findLeafDescendants($listItem) as $leaf) {
            $combinations = self::product($this->valuesOf($leaf, $listItem, $dimensions));
            $name         = $this->submissionName($listItem, $leaf, $fullPath);
            foreach ($this->uploadRowsForLeaf($leaf, $uploadRows) as $row) {
                foreach ($combinations as $combination) {
                    if (!$splitByElement) {
                        $key = $row->key() . '|' . implode('+', array_map(static fn (ListItem $v): string => $v->identityKey(), $combination));
                        if (!isset($grouped[$key])) {
                            $grouped[$key] = true;
                            $groupName     = $this->combinationName($dimensions === [] ? $row->displayName : '', $combination, $dimensions);
                            $slots[]       = new ActivitySubmissionSlot($row->profile, $row->listItem, null, $groupName, null, $row->displayName, $combination);
                            $perName[$groupName] = ($perName[$groupName] ?? 0) + 1;
                        }

                        continue;
                    }
                    $fullName           = $this->combinationName($name, $combination, $dimensions);
                    $slots[]            = new ActivitySubmissionSlot($row->profile, $row->listItem, $leaf, $fullName, null, $row->displayName, $combination);
                    $perName[$fullName] = ($perName[$fullName] ?? 0) + 1;
                }
            }
        }

        // Only worth saying who owes each row when some element is owed by more than one.
        if ($perName === [] || max($perName) < 2) {
            return array_map(
                static fn (ActivitySubmissionSlot $s): ActivitySubmissionSlot => new ActivitySubmissionSlot($s->profile, $s->listItem, $s->nameListItem, $s->displayName, null, null, $s->combination),
                $slots,
            );
        }

        return $slots;
    }

    /**
     * The values of each dimension for $leaf, in order: of an associated one — the activity's list ($listItem's) declares its list
     * associated — those its associations cover (own and inherited); of a free one, all of its leaves.
     *
     * @param  list<ListItem>       $dimensions
     * @return list<list<ListItem>>
     */
    public function valuesOf(ListItem $leaf, ListItem $listItem, array $dimensions): array
    {
        $values = [];
        foreach ($dimensions as $dimension) {
            $all = array_values($this->listItems->findLeafDescendants($dimension));
            if (!$listItem->hasLinkedList($dimension)) {
                $values[] = $all;

                continue;
            }
            $linked   = $leaf->linkedLeafIdsIn($dimension, fn (ListItem $node): array => $this->listItems->findLeafIdsUnder($node));
            $values[] = array_values(array_filter($all, static fn (ListItem $value): bool => isset($linked[$value->getId()->toRfc4122()])));
        }

        return $values;
    }

    /**
     * Every combination of one value of each list, in order (the first list varies slowest); one empty combination for no lists, none
     * if any list is empty.
     *
     * @param  list<list<ListItem>> $lists
     * @return list<list<ListItem>>
     */
    private static function product(array $lists): array
    {
        $combinations = [[]];
        foreach ($lists as $values) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach ($values as $value) {
                    $next[] = [...$combination, $value];
                }
            }
            $combinations = $next;
        }

        return $combinations;
    }

    /**
     * «1º DAM › Programación · Final 1»: $name followed by the name of each value — with its path below the dimension when two values
     * of it are called the same («ESO/Bach. › 1ª»). Just the values when $name is ''.
     *
     * @param list<ListItem> $combination
     * @param list<ListItem> $dimensions
     */
    private function combinationName(string $name, array $combination, array $dimensions): string
    {
        $parts = $name === '' ? [] : [$name];
        foreach ($combination as $index => $value) {
            $dimension = $dimensions[$index] ?? null;
            $repeated  = $dimension === null ? [] : ($this->repeatedNames[$dimension->identityKey()] ??= array_flip($this->duplicateLeafNames($dimension)));
            $parts[]   = $dimension !== null && isset($repeated[$value->getName()])
                ? $this->leaves->submissionName($dimension, $value)
                : $value->getName();
        }

        return implode(' · ', $parts);
    }

    /**
     * The folder upload rows a leaf's submission is owed by — one submission per row (ListItemOwners holds the rule). Only rows the
     * folder accepts count (they come from $uploadRows).
     *
     * @param  ProfileAssignmentRow[] $uploadRows
     * @return list<ProfileAssignmentRow>
     */
    private function uploadRowsForLeaf(ListItem $leaf, array $uploadRows): array
    {
        return $this->owners->ownersOf($leaf, $uploadRows);
    }

    /** A submission's name after its leaf — see ActivityLeafResolver::submissionName(), which holds the rule. */
    public function submissionName(ListItem $selected, ListItem $leaf, bool $fullPath = true): string
    {
        return $this->leaves->submissionName($selected, $leaf, $fullPath);
    }

    /**
     * The document already delivered for $slot in the occurrence of the activity $reference belongs to ("now" if null), or null if the
     * slot is still empty: the one recorded for it (Document::getActivitySlot(), whose key is the slot's — who owes it, its element, the
     * teacher in the Individual scope, its combination). Never by name: renaming the element, or the activity's naming, does not lose
     * what was delivered.
     */
    public function resolveSlot(Activity $activity, ActivitySubmissionSlot $slot, ?\DateTimeImmutable $reference = null): ?Document
    {
        $folder = $activity->getFolder();
        if ($folder === null) {
            return null;
        }

        $cycleKey = $this->cycleKeyFor($activity, $slot, $reference);
        $key      = $folder->getId()->toRfc4122() . '|' . $cycleKey;
        // One query per (folder, cycle) instead of one per slot, indexed by the slot's key.
        $documents = $this->documentsByFolderCycle[$key] ??= self::bySlotKey($this->documents->findByFolderAndCycleYearWithRevisions($folder, $cycleKey));

        return $documents[$slot->key()] ?? null;
    }

    /**
     * @param list<Document> $documents in upload order
     *
     * @return array<string, Document> the first document recorded for each slot, by its key
     */
    private static function bySlotKey(array $documents): array
    {
        $bySlot = [];
        foreach ($documents as $document) {
            $slotKey = $document->getActivitySlot()?->getSlotKey();
            if ($slotKey !== null) {
                $bySlot[$slotKey] ??= $document;
            }
        }

        return $bySlot;
    }

    /**
     * The entity manager let go of every entity: what is cached holds them (and is keyed by their object ids, which PHP reuses once
     * an object is gone), so everything goes — a long command that clears as it goes (a load, an import) never reads a stale slot.
     */
    public function onClear(): void
    {
        $this->reset();
    }

    /**
     * Uploads and deletions change what a slot resolves to, and a renamed element, a new association or a teacher assigned change the
     * slots themselves: forget the indexed documents and the slots worked out after any flush.
     */
    public function postFlush(): void
    {
        $this->documentsByFolderCycle = [];
        $this->repeatedNames          = [];
        $this->slotsByActivity        = [];
    }

    /** «1º DAM › Programación» of «1º DAM › Programación · Final 1»: a submission's name without its last $values parts. */
    public static function withoutValues(string $name, int $values): string
    {
        if ($values === 0) {
            return $name;
        }
        $parts = explode(' · ', $name);

        return implode(' · ', array_slice($parts, 0, max(0, count($parts) - $values)));
    }

    /** The cycle key a document uploaded for $slot right now (or at $reference) would be stamped with — see resolveSlot(). */
    public function cycleKeyFor(Activity $activity, ActivitySubmissionSlot $slot, ?\DateTimeImmutable $reference = null): int
    {
        return $reference === null
            ? $this->deadline->currentCycleKey($activity, $slot->deadlineItem($activity))
            : $this->deadline->cycleKeyNear($activity, $reference, $slot->deadlineItem($activity));
    }

    /** The leaf a persisted $document was named after — see ActivityLeafResolver::findLeafForDocument(), which holds the rule. */
    public function findLeafForDocument(Activity $activity, Document $document): ?ListItem
    {
        return $this->leaves->findLeafForDocument($activity, $document);
    }

    /** The element whose dates $document's submission follows — see ActivityLeafResolver::findDeadlineItemForDocument(). */
    public function findDeadlineItemForDocument(Activity $activity, Document $document): ?ListItem
    {
        return $this->leaves->findDeadlineItemForDocument($activity, $document);
    }

    /**
     * The names that more than one leaf of $listItem would have in the leaf-only naming («Física» under «Ciencias» and under
     * «Letras»): they could not be told apart, so the activity form does not allow that setting then.
     *
     * @return list<string>
     */
    public function duplicateLeafNames(ListItem $listItem): array
    {
        $seen = [];
        foreach ($this->listItems->findLeafDescendants($listItem) as $leaf) {
            $seen[$leaf->getName()] = ($seen[$leaf->getName()] ?? 0) + 1;
        }

        return array_keys(array_filter($seen, static fn (int $n): bool => $n > 1));
    }

    /**
     * After the naming setting of $activity changed (the caller has already set the new one), the documents already delivered take the
     * name the new setting gives their element (the slot's: the name no longer identifies anything, it is only what is shown). Only
     * those that carried exactly the old name of their element; the caller flushes.
     *
     * @return int how many documents were renamed
     */
    public function renameDocumentsForNameMode(Activity $activity, bool $wasFullPath): int
    {
        $folder   = $activity->getFolder();
        $listItem = $activity->getListItem();
        if ($folder === null || $listItem === null || $wasFullPath === $activity->isSubmissionNameFullPath()) {
            return 0;
        }

        $renamed = 0;
        foreach ($this->documents->findByFolder($folder) as $document) {
            $slot     = $document->getActivitySlot();
            $leaf     = $slot?->getElement();
            if ($slot === null || $leaf === null) {
                continue;
            }
            // With dimensions only the element's part of the name changes; the values after it stay.
            $element = self::withoutValues($document->getName(), \count($slot->getValues()));
            $from    = $this->submissionName($listItem, $leaf, $wasFullPath);
            $to      = $this->submissionName($listItem, $leaf, $activity->isSubmissionNameFullPath());
            if ($from !== $to && $element === $from) {
                $document->setName($to . substr($document->getName(), strlen($element)));
                ++$renamed;
            }
        }
        $this->reset();

        return $renamed;
    }
}
