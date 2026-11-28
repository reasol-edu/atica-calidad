<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\Teacher;
use App\Search\TextNormalizer;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\ListItemEditor;
use App\Repository\ListItemRepository;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * The bar of the catalogue's bulk-selection mode: what to do with the items checked in the tree — mark them by name, associate
 * them, give them teachers, move or delete them. Its own component, with its own state: the tree (ListItemTreeComponent) only holds
 * which items are checked (its checkboxes are in its nodes) and passes them in ($selectedIds); this bar tells it back by events —
 * EVENT_SELECT when «Marcar por nombre» replaces the selection, EVENT_DONE when an action has changed the items (the tree then empties
 * the selection and draws itself again).
 */
#[AsLiveComponent]
class ListItemBulkBarComponent extends AbstractController
{
    use AuthorizedOnEveryRequest;
    use DefaultActionTrait;
    use ComponentToolsTrait;

    public const string EVENT_SELECT = 'listItemBulk:select';
    public const string EVENT_DONE   = 'listItemBulk:done';

    #[LiveProp]
    public EducationalCentre $centre;

    /** The list being managed (null in the centre-wide view, where there is nothing to mark by name nor associate). */
    #[LiveProp]
    public ?ListItem $root = null;

    /**
     * The ids checked in the tree: the tree's own, passed in on every one of its renders — never written from the browser here.
     *
     * @var list<string>
     */
    #[LiveProp(updateFromParent: true)]
    public array $selectedIds = [];

    /** «Marcar por nombre»: the name, the branch it looks in ('' = the whole list) and «Búsqueda parcial». */
    #[LiveProp(writable: true)]
    public string $markName = '';

    #[LiveProp(writable: true)]
    public string $markWithinId = '';

    #[LiveProp(writable: true)]
    public bool $markPartial = false;

    /** What the association does with the picked ones on the checked items: 'add', 'replace' (those of the same lists) or 'remove'. */
    #[LiveProp(writable: true)]
    public string $bulkAssociationMode = 'add';

    /** @var string[] keys of the associations picked (ListItemAssociation::key()) */
    #[LiveProp(writable: true)]
    public array $bulkAssociationKeys = [];

    /**
     * Bumped after each association action: the picker lives in a data-live-ignore wrapper keyed by it, so a new key swaps in a fresh,
     * empty picker — emptying the keys alone left the previous profiles on screen, and the next pick sent them again with the new one.
     */
    #[LiveProp]
    public int $bulkAssociationRound = 0;

    /** @var string[] the teachers picked, and what to do with them on the checked items: 'add', 'remove' or 'replace' */
    #[LiveProp(writable: true)]
    public array $bulkTeacherIds = [];

    #[LiveProp(writable: true)]
    public string $bulkTeacherMode = 'add';

    /** Bumped after each teacher action, like $bulkAssociationRound. */
    #[LiveProp]
    public int $bulkTeacherRound = 0;

    #[LiveProp(writable: true)]
    public bool $confirmingBulkDelete = false;

    /** '' = root level (no parent). Destination picker for moving. */
    #[LiveProp(writable: true)]
    public string $bulkMoveTargetId = '';

    /** Set by a move that would change the profiles applying to the moved items (see getBulkMoveKey()): it waits for a confirmation. */
    #[LiveProp]
    public string $bulkMoveConfirmKey = '';

    /** @var array<string, string> */
    #[LiveProp]
    public array $errors = [];

    /**
     * What stood in the way of the last deletion, listed with links (DeletionBlockers::ofListItems()).
     *
     * @var list<array{group: string, label: string, count: int, url: string}>
     */
    #[LiveProp]
    public array $deleteBlockers = [];

    /** @var list<Teacher>|null the teachers of the active course, read once per request when first needed */
    private ?array $courseTeachers = null;

    /** @var array<string, true>|null the items a profile takes its list from, read once per request when first needed */
    private ?array $profileListIds = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ListItemRepository $items,
        private readonly ListItemEditor $editor,
    ) {}

    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::RESPONSIBILITIES, $this->centre);
    }

    /** @param list<string> $selectedIds */
    public function mount(EducationalCentre $centre, ?ListItem $root = null, array $selectedIds = []): void
    {
        $this->centre      = $centre;
        $this->root        = $root;
        $this->selectedIds = $selectedIds;
        $this->authorize();
    }

    /** @return list<array{name: string, options: list<array{key: string, label: string, group: string}>}> */
    public function getAssociationGroups(): array
    {
        return $this->editor->associationGroups($this->centre, $this->root);
    }

    /** @return list<Teacher> */
    public function getTeacherOptions(): array
    {
        return $this->courseTeachers ??= $this->editor->teacherOptions($this->centre);
    }

    // ── Marking by name ──────────────────────────────────────────────────────

    /** @return list<array{id: string, label: string}> where «Marcar por nombre» looks: the list, or one of its branches */
    public function getMarkWithinOptions(): array
    {
        if ($this->root === null) {
            return [];
        }
        $options = [['id' => '', 'label' => $this->root->getName()]];
        foreach ($this->items->findSubtree($this->root) as $node) {
            if ($node !== $this->root && !$node->isLeaf()) {
                $options[] = ['id' => $node->getId()->toRfc4122(), 'label' => $this->root->getName() . ' › ' . ListItemEditor::pathBelow($node, $this->root)];
            }
        }

        return $options;
    }

    /**
     * Checks every leaf under the chosen branch whose name is $markName — exactly or, with $markPartial, containing it —, ignoring case
     * and accents (TextNormalizer::normalize()). The found ones REPLACE what was checked: adding them on top left the leaves of
     * earlier searches checked (often in collapsed branches, out of sight), and the next «Asignar» reached them too. The selection is
     * the tree's: it is told (EVENT_SELECT) and passes it back in.
     */
    #[LiveAction]
    public function markByName(): void
    {
        $name = TextNormalizer::normalize($this->markName);
        if ($name === '' || $this->root === null) {
            return;
        }
        $within = $this->markWithinId === '' ? $this->root : $this->items->findByIdAndCentre($this->markWithinId, $this->centre);
        if ($within === null || !$within->isUnder($this->root)) {
            return;
        }

        $ids = [];
        foreach ($this->items->findLeafDescendants($within) as $leaf) {
            $leafName = TextNormalizer::normalize($leaf->getName());
            if ($this->markPartial ? str_contains($leafName, $name) : $leafName === $name) {
                $ids[] = $leaf->getId()->toRfc4122();
            }
        }
        $this->selectedIds = $ids;
        $this->emitUp(self::EVENT_SELECT, ['ids' => $ids]);
        $this->flashSuccess($this->translator->trans('responsibilities.lists.bulk.mark.flash', ['%count%' => \count($ids)], 'admin'));
    }

    // ── Associations ─────────────────────────────────────────────────────────

    /**
     * Applies the associations in $bulkAssociationKeys to every checked item at once, as $bulkAssociationMode says: 'add' them on top
     * of what each has, 'replace' what each has of the same lists with them — the plain profiles count as one more list: picking one
     * replaces all of an item's plain profiles, as picking an element of «Departamento» replaces its departments —, or 'remove' them.
     * Only the items' own ones: what they inherit is their ancestors'.
     */
    #[LiveAction]
    public function bulkSaveAssociation(): void
    {
        $associations = $this->editor->associationsFor($this->centre, $this->root, $this->bulkAssociationKeys);
        $checked      = $this->checkedItems();
        if ($checked === [] || $associations === []) {
            return;
        }
        $mode = \in_array($this->bulkAssociationMode, ['add', 'replace', 'remove'], true) ? $this->bulkAssociationMode : 'add';

        foreach ($checked as $item) {
            if ($mode === 'replace') {
                foreach ($associations as $association) {
                    $list = $association->list();
                    if ($list !== null) {
                        $item->clearLinks($list);
                    } else {
                        foreach ($item->getProfileAssociations()->toArray() as $own) {
                            $item->removeProfileAssociation($own);
                        }
                    }
                }
            }
            foreach ($associations as $association) {
                if ($mode === 'remove') {
                    if ($association->linked !== null) {
                        $item->removeLink($association->linked);
                    }
                    foreach ($item->getProfileAssociations()->toArray() as $own) {
                        if ($association->profile !== null && $own->getSpecificProfile()->getId()->equals($association->profile->getId())) {
                            $item->removeProfileAssociation($own);
                        }
                    }
                } else {
                    ListItemEditor::associate($item, $association);
                }
            }
        }

        $this->em->flush();
        $this->bulkAssociationKeys = [];
        ++$this->bulkAssociationRound;
        $this->done($this->translator->trans('responsibilities.lists.bulk.flash.saved', ['%count%' => \count($checked)], 'admin'));
    }

    /** Removes every association from every checked item (their own: what they inherit from an ancestor is not theirs to remove). */
    #[LiveAction]
    public function bulkClearAssociations(): void
    {
        $checked = $this->checkedItems();
        if ($checked === []) {
            return;
        }
        foreach ($checked as $item) {
            $item->clearAssociations();
        }

        $this->em->flush();
        $this->bulkAssociationKeys = [];
        ++$this->bulkAssociationRound;
        $this->done($this->translator->trans('responsibilities.lists.bulk.flash.cleared', ['%count%' => \count($checked)], 'admin'));
    }

    // ── Teachers ─────────────────────────────────────────────────────────────

    /**
     * What the teachers action would do, said in words before it is pressed («Se añadirá a Noelia Bravo Escudero en 6 elementos.»);
     * null with nothing picked or nothing checked.
     */
    public function getBulkTeacherSummary(): ?string
    {
        $teachers = ListItemEditor::teachersFor($this->getTeacherOptions(), $this->bulkTeacherIds);
        if ($teachers === [] || $this->selectedIds === []) {
            return null;
        }

        return $this->translator->trans('responsibilities.lists.teachers.bulk.summary.' . $this->teacherMode(), [
            '%names%' => implode(', ', array_map(static fn (Teacher $t): string => $t->getName()->full(), $teachers)),
            '%count%' => \count($this->selectedIds),
        ], 'admin');
    }

    /** Adds, removes or replaces the picked teachers on every checked item (their own: the inherited ones are not theirs to touch). */
    #[LiveAction]
    public function bulkApplyTeachers(): void
    {
        $teachers = ListItemEditor::teachersFor($this->getTeacherOptions(), $this->bulkTeacherIds);
        $checked  = $this->checkedItems();
        if ($checked === [] || $teachers === []) {
            return;
        }
        $mode = $this->teacherMode();

        foreach ($checked as $item) {
            if ($mode === 'replace') {
                ListItemEditor::setTeachers($item, $teachers);
            } else {
                foreach ($teachers as $teacher) {
                    if ($mode === 'remove') {
                        $item->removeTeacher($teacher);
                    } else {
                        $item->addTeacher($teacher);
                    }
                }
            }
        }

        $this->em->flush();
        $this->bulkTeacherIds = [];
        ++$this->bulkTeacherRound;
        $this->done($this->translator->trans('responsibilities.lists.teachers.bulk.flash.' . $mode, ['%count%' => \count($checked)], 'admin'));
    }

    private function teacherMode(): string
    {
        return \in_array($this->bulkTeacherMode, ['add', 'remove', 'replace'], true) ? $this->bulkTeacherMode : 'add';
    }

    // ── Deleting ─────────────────────────────────────────────────────────────

    #[LiveAction]
    public function askBulkDelete(): void
    {
        if ($this->selectedIds === []) {
            return;
        }
        $this->confirmingBulkDelete = true;
        $this->errors               = [];
        $this->deleteBlockers       = [];
    }

    #[LiveAction]
    public function cancelBulkDelete(): void
    {
        $this->confirmingBulkDelete = false;
        $this->deleteBlockers       = [];
    }

    /** How many delivered documents have an answer in the branches about to be deleted, for the confirmation; 0 when not confirming. */
    public function getFormUsage(): int
    {
        return $this->confirmingBulkDelete ? $this->editor->formUsageOf($this->topLevelSelectedItems()) : 0;
    }

    /**
     * Deletes every checked item at once, each along with its own subtree — checking both a branch and one of its own descendants is
     * fine: only the ancestor is actually removed (removing it already takes the descendant with it), so nothing is double-deleted.
     * Refused as a whole, with nothing removed, if anything in the combined branches is in use (ListItemEditor::deletionBlockers()):
     * the bar then lists what is in the way, and the selection stays, to deal with it and try again.
     */
    #[LiveAction]
    public function bulkDeleteSelected(): void
    {
        $this->confirmingBulkDelete = false;
        $roots                      = $this->topLevelSelectedItems();
        if ($roots === []) {
            return;
        }

        $subtree = [];
        foreach ($roots as $root) {
            foreach ($this->items->findSubtree($root) as $node) {
                $subtree[$node->getId()->toRfc4122()] = $node;
            }
        }

        $this->deleteBlockers = $this->editor->deletionBlockers($this->centre, $subtree);
        if ($this->deleteBlockers !== []) {
            $this->errors = ['bulkDelete' => $this->t('responsibilities.lists.bulk.error.delete_in_use')];

            return;
        }

        // Deepest descendants first: $subtree is built one root's whole (pre-order) subtree at a time and the roots never overlap
        // (topLevelSelectedItems()), so reversing it removes every node only after all of its own descendants.
        foreach (array_reverse($subtree) as $node) {
            $this->em->remove($node);
        }
        $this->em->flush();

        $this->done($this->translator->trans('responsibilities.lists.bulk.flash.deleted', ['%count%' => \count($roots)], 'admin'));
    }

    // ── Moving ───────────────────────────────────────────────────────────────

    /**
     * The whole centre's tree, flattened depth-first for the destination picker, minus every checked item's own subtree — moving a
     * branch into itself, or into one of its own descendants, is never valid, so it is never offered.
     *
     * @return list<array{id: string, label: string}>
     */
    public function getBulkMoveTargetOptions(): array
    {
        $excluded = [];
        foreach ($this->topLevelSelectedItems() as $root) {
            foreach ($this->items->findSubtree($root) as $node) {
                $excluded[$node->getId()->toRfc4122()] = true;
            }
        }

        $byParent = [];
        foreach ($this->items->findAllByCentre($this->centre) as $item) {
            $byParent[$item->getParent()?->getId()->toRfc4122() ?? ''][] = $item;
        }

        $options = [];
        $this->collectMoveOptions('', 0, $byParent, $excluded, $options);

        return $options;
    }

    /**
     * @param array<string, list<ListItem>>          $byParent
     * @param array<string, true>                    $excluded
     * @param list<array{id: string, label: string}> $options
     */
    private function collectMoveOptions(string $parentKey, int $depth, array $byParent, array $excluded, array &$options): void
    {
        foreach ($byParent[$parentKey] ?? [] as $item) {
            $id = $item->getId()->toRfc4122();
            if (isset($excluded[$id])) {
                continue;
            }
            $options[] = ['id' => $id, 'label' => str_repeat('— ', $depth) . $item->getName()];
            $this->collectMoveOptions($id, $depth + 1, $byParent, $excluded, $options);
        }
    }

    /**
     * What a pending move would change: whether the profiles that apply to the moved items change, and in how many delivered
     * documents of the models filled in online they appear.
     *
     * @return array{profiles: bool, forms: int}
     */
    public function getMoveImpact(): array
    {
        $roots  = array_values($this->topLevelSelectedItems());
        $target = $this->bulkMoveTargetId === '' ? null : $this->items->findByIdAndCentre($this->bulkMoveTargetId, $this->centre);

        return ['profiles' => $roots !== [] && $this->moveChangesProfiles($roots, $target), 'forms' => $this->editor->formUsageOf($roots)];
    }

    /**
     * Moves every checked item at once into $bulkMoveTargetId ('' = root level), keeping the hierarchy each one already has: only the
     * top-level checked items are reparented — a checked descendant of another checked item travels along with it. Relative order is
     * kept; they go after the destination's existing children.
     */
    #[LiveAction]
    public function bulkMoveSelected(): void
    {
        $this->moveSelected(false);
    }

    /** Moves for real after the warning bulkMoveSelected() raised — only if the selection and target are still the ones warned about. */
    #[LiveAction]
    public function confirmBulkMove(): void
    {
        $this->moveSelected($this->bulkMoveConfirmKey !== '' && $this->bulkMoveConfirmKey === $this->getBulkMoveKey());
    }

    #[LiveAction]
    public function cancelBulkMove(): void
    {
        $this->bulkMoveConfirmKey = '';
    }

    /** Identifies the pending move (destination + checked items), so a confirmation never carries over to a different one. */
    public function getBulkMoveKey(): string
    {
        $ids = $this->selectedIds;
        sort($ids);

        return $this->bulkMoveTargetId . '|' . implode(',', $ids);
    }

    private function moveSelected(bool $confirmed): void
    {
        $this->bulkMoveConfirmKey = '';
        $roots                    = $this->topLevelSelectedItems();
        if ($roots === []) {
            return;
        }

        $target = $this->bulkMoveTargetId === '' ? null : $this->items->findByIdAndCentre($this->bulkMoveTargetId, $this->centre);
        if ($this->bulkMoveTargetId !== '' && $target === null) {
            return;
        }

        $ordered = array_values($roots);
        usort($ordered, static fn (ListItem $a, ListItem $b): int => $a->getPosition() <=> $b->getPosition());

        if (!$confirmed && ($this->moveChangesProfiles($ordered, $target) || $this->editor->formUsageOf($ordered) > 0)) {
            $this->bulkMoveConfirmKey = $this->getBulkMoveKey();
            $this->errors             = [];

            return;
        }

        foreach ($ordered as $item) {
            try {
                $item->setParent($target);
            } catch (\LogicException) {
                $this->errors = ['bulkMove' => $this->t('responsibilities.lists.bulk.error.move_invalid')];

                return;
            }
        }

        $position = $target === null ? $this->items->nextRootPosition($this->centre) : $this->items->nextChildPosition($target);
        foreach ($ordered as $item) {
            $item->setPosition($position);
            ++$position;
        }
        $this->em->flush();

        $count                  = \count($ordered);
        $this->bulkMoveTargetId = '';
        $this->done($target === null
            ? $this->translator->trans('responsibilities.lists.bulk.flash.moved_to_root', ['%count%' => $count], 'admin')
            : $this->translator->trans('responsibilities.lists.bulk.flash.moved', ['%count%' => $count, '%target%' => $target->getName()], 'admin'));
    }

    /**
     * Whether moving these branches under $target changes which profiles — or which teachers — apply to anything in them: everything
     * in the branch inherits the associations and the teachers of all its ancestors, and a profile's subprofiles are the descendants
     * of the item it takes its list from — either one differs once the branch has a different chain of ancestors.
     *
     * @param list<ListItem> $roots
     */
    private function moveChangesProfiles(array $roots, ?ListItem $target): bool
    {
        $targetKeys     = self::associationKeysOfChain($target);
        $targetTeachers = self::teacherIdsOfChain($target);
        $targetLists    = $this->profileListAncestors($target);
        /** @var array<string, array<string, true>> $chains the chain of each current parent, computed once */
        $chains = [];
        /** @var array<string, array<string, true>> $teacherChains same, for the teachers */
        $teacherChains = [];

        foreach ($roots as $root) {
            $parent = $root->getParent();
            if ($this->profileListAncestors($parent) !== $targetLists) {
                return true;
            }

            $chain             = $chains[$parent?->getId()->toRfc4122() ?? ''] ??= self::associationKeysOfChain($parent);
            $differing         = array_diff_key($chain, $targetKeys) + array_diff_key($targetKeys, $chain);
            $teacherChain      = $teacherChains[$parent?->getId()->toRfc4122() ?? ''] ??= self::teacherIdsOfChain($parent);
            $differingTeachers = array_diff_key($teacherChain, $targetTeachers) + array_diff_key($targetTeachers, $teacherChain);
            if ($differing === [] && $differingTeachers === []) {
                continue;
            }

            // A node's own associations (and teachers), and those of its ancestors inside the branch, are there before and after: only
            // a node missing some of the keys that differ changes.
            $base         = [];
            $baseTeachers = [];
            foreach ($this->items->findSubtree($root) as $node) {
                $parentId = spl_object_id($node->getParent() ?? $node);
                $mine     = $node === $root ? [] : ($base[$parentId] ?? []);
                foreach ($node->getAssociations() as $association) {
                    $mine[$association->key()] = true;
                }
                $base[spl_object_id($node)] = $mine;

                $mineTeachers = $node === $root ? [] : ($baseTeachers[$parentId] ?? []);
                foreach ($node->getTeachers() as $teacher) {
                    $mineTeachers[$teacher->getId()->toRfc4122()] = true;
                }
                $baseTeachers[spl_object_id($node)] = $mineTeachers;

                if (array_diff_key($differing, $mine) !== [] || array_diff_key($differingTeachers, $mineTeachers) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return array<string, true> the ids of the teachers of $item and of all its ancestors: who a branch hung under $item inherits */
    private static function teacherIdsOfChain(?ListItem $item): array
    {
        $ids = [];
        foreach ($item?->getEffectiveTeachers() ?? [] as $teacher) {
            $ids[$teacher->getId()->toRfc4122()] = true;
        }

        return $ids;
    }

    /** @return array<string, true> the keys of $item's and all its ancestors' associations: what a branch hung under $item inherits */
    private static function associationKeysOfChain(?ListItem $item): array
    {
        $keys = [];
        foreach ($item?->getEffectiveAssociations() ?? [] as $association) {
            $keys[$association->key()] = true;
        }

        return $keys;
    }

    /** @return list<string> ids of $item and its ancestors that a profile takes its list from, in a stable order */
    private function profileListAncestors(?ListItem $item): array
    {
        $this->profileListIds ??= $this->editor->profileLists($this->centre);
        $ids = [];
        for ($node = $item; $node !== null; $node = $node->getParent()) {
            if (isset($this->profileListIds[$node->getId()->toRfc4122()])) {
                $ids[] = $node->getId()->toRfc4122();
            }
        }
        sort($ids);

        return $ids;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return list<ListItem> the checked items that still exist in the centre (stale or foreign ids are dropped) */
    private function checkedItems(): array
    {
        $index   = $this->editor->itemIndex($this->centre);
        $checked = [];
        foreach ($this->selectedIds as $id) {
            if (isset($index[$id])) {
                $checked[] = $index[$id];
            }
        }

        return $checked;
    }

    /**
     * The checked items minus any that is a descendant of another checked item — the ancestor already takes its whole subtree, so
     * keeping both would delete or move the same row twice.
     *
     * @return array<string, ListItem> keyed by id
     */
    private function topLevelSelectedItems(): array
    {
        $checked = [];
        foreach ($this->checkedItems() as $item) {
            $checked[$item->getId()->toRfc4122()] = $item;
        }

        return array_filter($checked, static function (ListItem $item) use ($checked): bool {
            for ($ancestor = $item->getParent(); $ancestor !== null; $ancestor = $ancestor->getParent()) {
                if (isset($checked[$ancestor->getId()->toRfc4122()])) {
                    return false;
                }
            }

            return true;
        });
    }

    /** After an action that changed the items: the tree empties its selection and draws itself again (EVENT_DONE); then the flash. */
    private function done(string $message): void
    {
        $this->selectedIds = [];
        $this->errors      = [];
        $this->emitUp(self::EVENT_DONE);
        $this->flashSuccess($message);
    }

    private function t(string $key): string
    {
        return $this->translator->trans($key, [], 'admin');
    }

    /** Live responses re-render only this fragment, not the layout: a browser event shows the flash (see the layout's JS). */
    private function flashSuccess(string $message): void
    {
        $this->dispatchBrowserEvent('flash:show', ['type' => 'success', 'message' => $message]);
    }
}
