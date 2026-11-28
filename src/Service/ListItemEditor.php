<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Model\ListItemAssociation;
use App\Repository\FormValueRepository;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileRepository;
use App\Repository\TeacherRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the catalogue's two live components share — the tree with its detail panel (ListItemTreeComponent) and the bulk-selection bar
 * (ListItemBulkBarComponent): the options an element can be associated with and the teachers it can be given, resolving what a
 * picker sent back into them, and what stands in the way of deleting a branch.
 */
final class ListItemEditor
{
    public function __construct(
        private readonly ListItemRepository $items,
        private readonly SpecificProfileRepository $profiles,
        private readonly TeacherRepository $teachers,
        private readonly FormValueRepository $formValues,
        private readonly ListItemUsage $usage,
        private readonly DeletionBlockers $blockers,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * Every item of the centre by id, in ONE fresh query (not the repository's per-request tree, which an action that has just removed
     * or moved items leaves stale): what the loops over many checked ids use instead of a query per id.
     *
     * @return array<string, ListItem>
     */
    public function itemIndex(EducationalCentre $centre): array
    {
        $index = [];
        foreach ($this->items->findAllByCentre($centre) as $item) {
            $index[$item->getId()->toRfc4122()] = $item;
        }

        return $index;
    }

    /**
     * What an element of $list can be associated with: every node of each list it declares associated (a node stands for every leaf
     * under it), labelled with its path inside that list, then the active plain profiles (those without a list).
     *
     * @return list<array{key: string, label: string, group: string}>
     */
    public function associationOptions(EducationalCentre $centre, ?ListItem $list): array
    {
        $options = [];
        foreach ($list?->getLinkedLists() ?? [] as $linkedList) {
            foreach ($this->items->findSubtree($linkedList) as $node) {
                if ($node === $linkedList) {
                    continue;
                }
                $options[] = ['key' => ListItemAssociation::link($node)->key(), 'label' => self::pathBelow($node, $linkedList), 'group' => $linkedList->getName()];
            }
        }
        $group = $this->translator->trans('responsibilities.lists.association.profiles_group', [], 'admin');
        foreach ($this->plainProfiles($centre) as $profile) {
            $options[] = ['key' => ListItemAssociation::profile($profile)->key(), 'label' => $profile->getName(), 'group' => $group];
        }

        return $options;
    }

    /** @return list<array{name: string, options: list<array{key: string, label: string, group: string}>}> associationOptions() by list, for the pickers' groups */
    public function associationGroups(EducationalCentre $centre, ?ListItem $list): array
    {
        $groups = [];
        foreach ($this->associationOptions($centre, $list) as $option) {
            $groups[$option['group']] ??= ['name' => $option['group'], 'options' => []];
            $groups[$option['group']]['options'][] = $option;
        }

        return array_values($groups);
    }

    /**
     * The associations $keys name (`l:<item id>`, `p:<profile id>`), in the order given — stale or tampered keys (no such option any
     * more) are dropped.
     *
     * @param  array<mixed>              $keys
     * @return list<ListItemAssociation>
     */
    public function associationsFor(EducationalCentre $centre, ?ListItem $list, array $keys): array
    {
        $known = [];
        foreach ($this->associationOptions($centre, $list) as $option) {
            $known[$option['key']] = true;
        }
        $index    = null;
        $profiles = null;
        $result   = [];
        foreach (array_unique(array_filter($keys, 'is_string')) as $key) {
            if (!isset($known[$key])) {
                continue;
            }
            $id = substr($key, 2);
            if (str_starts_with($key, 'l:')) {
                $index ??= $this->itemIndex($centre);
                if (isset($index[$id])) {
                    $result[] = ListItemAssociation::link($index[$id]);
                }
            } else {
                $profiles ??= array_column(array_map(static fn (SpecificProfile $p): array => [$p->getId()->toRfc4122(), $p], $this->plainProfiles($centre)), 1, 0);
                if (isset($profiles[$id])) {
                    $result[] = ListItemAssociation::profile($profiles[$id]);
                }
            }
        }

        return $result;
    }

    public static function associate(ListItem $item, ListItemAssociation $association): void
    {
        if ($association->linked !== null) {
            $item->addLink($association->linked);
        } elseif ($association->profile !== null) {
            $item->addProfileAssociation($association->profile);
        }
    }

    /** «FP › Informática» for an element of «Departamento»: the path below the list's root. */
    public static function pathBelow(ListItem $node, ListItem $list): string
    {
        $names = [];
        for ($n = $node; $n !== null && $n !== $list; $n = $n->getParent()) {
            array_unshift($names, $n->getName());
        }

        return implode(' › ', $names);
    }

    /**
     * @return list<Teacher> who can be associated: the active teachers of the centre's active course, by name — the same rule that
     *                       makes an association count (LeafTeachers::isInCourse()), so nobody can be picked who would count for nothing
     */
    public function teacherOptions(EducationalCentre $centre): array
    {
        $year = $centre->getActiveAcademicYear();

        return $year === null ? [] : array_values(array_filter(
            $this->teachers->findByAcademicYearOrderedByName($year),
            static fn (Teacher $teacher): bool => $teacher->isActive(),
        ));
    }

    /**
     * Resolves picked ids to teachers that may be associated: one of $options or of $already (those the item has now, so keeping an
     * out-of-course one is possible). Unknown or tampered ids are dropped.
     *
     * @param  list<Teacher> $options
     * @param  array<mixed>  $ids
     * @param  list<Teacher> $already
     * @return list<Teacher>
     */
    public static function teachersFor(array $options, array $ids, array $already = []): array
    {
        $allowed = [];
        foreach ([...$options, ...$already] as $teacher) {
            $allowed[$teacher->getId()->toRfc4122()] = $teacher;
        }

        $result = [];
        foreach (array_unique(array_filter($ids, 'is_string')) as $id) {
            if (isset($allowed[$id])) {
                $result[] = $allowed[$id];
            }
        }

        return $result;
    }

    /**
     * Makes $item's own teachers exactly $teachers, touching only what changes (no row is deleted and inserted again).
     *
     * @param list<Teacher> $teachers
     */
    public static function setTeachers(ListItem $item, array $teachers): void
    {
        $wanted = [];
        foreach ($teachers as $teacher) {
            $wanted[$teacher->getId()->toRfc4122()] = $teacher;
        }
        foreach ($item->getTeachers() as $current) {
            if (!isset($wanted[$current->getId()->toRfc4122()])) {
                $item->removeTeacher($current);
            }
        }
        foreach ($wanted as $teacher) {
            $item->addTeacher($teacher);
        }
    }

    /**
     * How many delivered documents (of the models filled in online) have an answer in these branches: what a deletion or a move
     * confirmation tells. Zero (and no query) for none.
     *
     * @param iterable<ListItem> $roots
     */
    public function formUsageOf(iterable $roots): int
    {
        $ids = [];
        foreach ($roots as $root) {
            foreach ($this->items->findSubtree($root) as $node) {
                $ids[$node->getId()->toRfc4122()] = true;
            }
        }

        return $ids === [] ? 0 : $this->formValues->countDocumentsUsingItems(array_keys($ids));
    }

    /**
     * What stands in the way of deleting these items (whole branches): nothing (an empty list) or what to show, with links
     * (DeletionBlockers::ofListItems()). The details are only worked out when something is in the way.
     *
     * @param array<ListItem> $nodes
     *
     * @return list<array{group: string, label: string, count: int, url: string}>
     */
    public function deletionBlockers(EducationalCentre $centre, array $nodes): array
    {
        $ids      = array_values(array_map(static fn (ListItem $node): string => $node->getId()->toRfc4122(), $nodes));
        $blocking = $this->usage->blocking($centre);
        if (array_filter($ids, static fn (string $id): bool => isset($blocking[$id])) === []) {
            return [];
        }

        return $this->blockers->ofListItems($centre, $ids);
    }

    /** @return array<string, true> the items a profile takes its list from */
    public function profileLists(EducationalCentre $centre): array
    {
        return $this->usage->profileLists($centre);
    }

    /** @return list<SpecificProfile> the active profiles of the centre that have no list, by name */
    private function plainProfiles(EducationalCentre $centre): array
    {
        $profiles = array_values(array_filter(
            $this->profiles->findByCentre($centre),
            static fn (SpecificProfile $p): bool => $p->isActive() && $p->getListItem() === null,
        ));
        usort($profiles, static fn (SpecificProfile $a, SpecificProfile $b): int => strnatcasecmp($a->getName(), $b->getName()));

        return $profiles;
    }
}
