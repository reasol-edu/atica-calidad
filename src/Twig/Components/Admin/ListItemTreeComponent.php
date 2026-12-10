<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\Teacher;
use App\Model\ListItemAssociation;
use App\Repository\ListItemRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\LeafTeachers;
use App\Service\ListItemEditor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Editor for a centre's custom lists: a full nested drag-and-drop tree for desktop, and a
 * breadcrumb drill-down fallback (one level at a time, up/down reordering instead of dragging)
 * for small screens — same state and LiveActions, two renderings picked by CSS breakpoint (see
 * the component's template), mirroring DocumentSectionTreeComponent's own split. Selecting an
 * item (from either view) opens the single detail panel below, shared by both views, where
 * renaming, activation and its profile associations are edited — dragging only ever
 * reorders/reparents, it never opens that panel.
 */
#[AsLiveComponent]
class ListItemTreeComponent extends AbstractController
{
    use AuthorizedOnEveryRequest;
    use DefaultActionTrait;
    use ComponentToolsTrait;

    /**
     * Marks the desktop tree's root "add" box as open in $addingParentId — distinct from '' (no
     * box open) and from a real item id. Never passed as the actual parent id to addItem(): a
     * root item is created with parentId === ''.
     */
    private const ROOT_SENTINEL = '@root';

    #[LiveProp]
    public EducationalCentre $centre;

    /**
     * The list (root item) being managed: the tree, the mobile drill-down and every "add at the top"
     * action are scoped to its descendants, and '' as a parent id then means "this root" rather than
     * "the centre's root level". Null only for the centre-wide view (every root at once), which the
     * pages no longer use but the component still supports.
     */
    #[LiveProp]
    public ?ListItem $root = null;

    /** '' means the root level (the scoped root's own children when $root is set). Drives the mobile breadcrumb drill-down only. */
    #[LiveProp(writable: true)]
    public string $currentParentId = '';

    #[LiveProp(writable: true)]
    public string $selectedId = '';

    #[LiveProp(writable: true)]
    public string $addName = '';

    /** '' = no add box open, self::ROOT_SENTINEL = the desktop tree's root add box, otherwise an item id. Desktop tree only — the mobile view's add box is always open, tied to currentParentId instead. */
    #[LiveProp(writable: true)]
    public string $addingParentId = '';

    #[LiveProp(writable: true)]
    public string $editName = '';

    #[LiveProp(writable: true)]
    public bool $editActive = true;

    /**
     * Keys (ListItemAssociation::key(): `l:<item id>`, `p:<profile id>`) of what this item is associated with — its own, not the ones
     * it inherits from an ancestor (empty when it has none).
     *
     * @var string[]
     */
    #[LiveProp(writable: true)]
    public array $associationKeys = [];

    /**
     * Ids of the lists the managed list is associated with, as the «Listas asociadas» picker holds them.
     *
     * @var string[]
     */
    #[LiveProp(writable: true)]
    public array $linkedListIds = [];

    /** Set when saving the associated lists would remove associations of the elements: which lists go (ids), waiting for a confirmation. */
    #[LiveProp]
    public string $linkedListsConfirmKey = '';

    #[LiveProp]
    public int $linkedListsConfirmCount = 0;

    /**
     * The activities split by a list that goes («Una entrega por») over elements of this one: they would ask every element for every
     * value of it from then on. Their titles, said in the same confirmation.
     *
     * @var list<string>
     */
    #[LiveProp]
    public array $linkedListsConfirmActivities = [];

    /** The tree shows only the leaves with no element of this list (its id), own or inherited; '' = everything. */
    #[LiveProp(writable: true)]
    public string $onlyWithoutLinkTo = '';

    /** @var array<string, string> */
    #[LiveProp]
    public array $errors = [];

    #[LiveProp(writable: true)]
    public bool $confirmingDelete = false;

    /**
     * Whether checkboxes are showing instead of the normal select/rename controls, with the bulk-selection bar
     * (ListItemBulkBarComponent) to act on several items at once. Deliberately NOT scoped to "the current level"/"the current
     * branch" — a checked item stays checked while navigating (either view), so a selection can span different parents too.
     */
    #[LiveProp(writable: true)]
    public bool $bulkSelectMode = false;

    /**
     * Ids of the items currently checked in bulk-select mode: the checkboxes of this tree's nodes write them, the bar receives them
     * (and replaces them, «Marcar por nombre», or empties them after an action — by its events). Deliberately NOT `norender`: the bar's
     * count and buttons follow every (un)check.
     *
     * @var string[]
     */
    #[LiveProp(writable: true)]
    public array $bulkSelectedIds = [];

    /**
     * Ids of the teachers associated with the selected item as its own (not the ones it inherits): what the «Docentes» picker of the
     * panel holds.
     *
     * @var string[]
     */
    #[LiveProp(writable: true)]
    public array $teacherIds = [];

    /** The tree shows only the leaves with no teacher in the course (and the branches leading to them), to find what is missing. */
    #[LiveProp(writable: true)]
    public bool $onlyWithoutTeacher = false;

    /** Asking for confirmation before removing the teachers that are not in the active course from every item of the tree. */
    #[LiveProp(writable: true)]
    public bool $confirmingRemoveOffYearTeachers = false;

    /**
     * What stood in the way of the last deletion of the selected item, for the screen to list it with a link to each activity or
     * document (DeletionBlockers::ofListItems()); empty once anything else happens. (The bulk bar keeps its own.)
     *
     * @var list<array{group: string, label: string, count: int, url: string}>
     */
    #[LiveProp]
    public array $deleteBlockers = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        private readonly ListItemRepository $items,
        private readonly LeafTeachers $leafTeachers,
        private readonly ListItemEditor $editor,
    ) {}

    /**
     * How many delivered documents (of the models filled in online) have an answer that is one of the items about to be deleted —
     * what the confirmation tells before the branch goes. Zero (and no query) when nothing is being deleted.
     */
    public function getFormUsage(): int
    {
        $selected = $this->confirmingDelete ? $this->getSelected() : null;

        return $selected === null ? 0 : $this->editor->formUsageOf([$selected]);
    }

    /**
     * «Marcar por nombre» in the bar replaced the selection: these are the ones checked now.
     *
     * @param array<mixed> $ids
     */
    #[LiveListener(ListItemBulkBarComponent::EVENT_SELECT)]
    public function replaceBulkSelection(#[LiveArg] array $ids): void
    {
        $this->bulkSelectedIds = array_values(array_filter($ids, 'is_string'));
    }

    /** An action of the bar changed the items: nothing stays checked, and the tree (with its counters) is drawn again. */
    #[LiveListener(ListItemBulkBarComponent::EVENT_DONE)]
    public function afterBulkAction(): void
    {
        $this->bulkSelectedIds = [];
        $this->offCourseMemo   = null;
    }

    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::RESPONSIBILITIES, $this->centre);
    }

    public function mount(EducationalCentre $centre, ?ListItem $root = null): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::RESPONSIBILITIES, $centre);
        $this->centre = $centre;

        if ($root !== null) {
            if (!$root->isRoot() || !$root->getEducationalCentre()->isSameAs($centre)) {
                throw new NotFoundHttpException();
            }
            $this->root            = $root;
            $this->currentParentId = $root->getId()->toRfc4122();
        }
    }

    public function getRootSentinel(): string
    {
        return self::ROOT_SENTINEL;
    }

    /** Id of the item the top level of the tree hangs from: the scoped root, or '' for the centre-wide view. */
    public function getScopeParentId(): string
    {
        return $this->root?->getId()->toRfc4122() ?? '';
    }

    /** Maps the '' the views send for "the top level" onto the scoped root, when there is one. */
    private function resolveParentId(string $parentId): string
    {
        return $parentId === '' ? $this->getScopeParentId() : $parentId;
    }

    // ── Desktop: full nested tree ────────────────────────────────────────────

    /**
     * The whole centre's list-item tree, nested, for the desktop drag-and-drop editor.
     *
     * @return array<int, array{item: ListItem, children: array<mixed>}>
     */
    public function getTree(): array
    {
        $byParent = [];
        foreach ($this->items->findAllByCentre($this->centre) as $item) {
            $key              = $item->getParent()?->getId()->toRfc4122() ?? '';
            $byParent[$key][] = $item;
        }

        $nodes = $this->buildNodes($this->getScopeParentId(), $byParent);
        if ($this->onlyWithoutTeacher) {
            return $this->pruneToLeaves($nodes, fn (ListItem $leaf): bool => $this->lacksTeacherInCourse($leaf));
        }
        $linkedList = $this->withoutLinkList();
        if ($linkedList !== null) {
            return $this->pruneToLeaves($nodes, fn (ListItem $leaf): bool => !$this->hasLinkInto($leaf, $linkedList));
        }

        return $nodes;
    }

    /**
     * Only the leaves $keep accepts (nobody in the course teaches them, they have no element of a list), with the branches that lead
     * to them.
     *
     * @param array<int, array{item: ListItem, children: array<mixed>}> $nodes
     * @param callable(ListItem): bool                                  $keep
     *
     * @return array<int, array{item: ListItem, children: array<mixed>}>
     */
    private function pruneToLeaves(array $nodes, callable $keep): array
    {
        $kept = [];
        foreach ($nodes as $node) {
            if ($node['children'] === []) {
                if ($keep($node['item'])) {
                    $kept[] = $node;
                }

                continue;
            }
            /** @var array<int, array{item: ListItem, children: array<mixed>}> $children */
            $children = $node['children'];
            $children = $this->pruneToLeaves($children, $keep);
            if ($children !== []) {
                $kept[] = ['item' => $node['item'], 'children' => $children];
            }
        }

        return $kept;
    }

    /** Whether no teacher of the item (its own or inherited) is in the active course. */
    private function lacksTeacherInCourse(ListItem $item): bool
    {
        foreach ($item->getEffectiveTeachers() as $teacher) {
            if ($this->leafTeachers->isInCourse($teacher, $this->centre)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, ListItem[]> $byParent
     *
     * @return array<int, array{item: ListItem, children: array<mixed>}>
     */
    private function buildNodes(string $parentKey, array $byParent): array
    {
        $nodes = [];
        foreach ($byParent[$parentKey] ?? [] as $item) {
            $nodes[] = [
                'item'     => $item,
                'children' => $this->buildNodes($item->getId()->toRfc4122(), $byParent),
            ];
        }

        return $nodes;
    }

    // ── Mobile: breadcrumb drill-down ────────────────────────────────────────

    /** The level being browsed; null at the centre's root level (never the case once a list is scoped, where the level is the root itself or below it). */
    public function getCurrentParent(): ?ListItem
    {
        $id = $this->resolveParentId($this->currentParentId);
        if ($id === '') {
            return null;
        }

        return $this->items->findByIdAndCentre($id, $this->centre);
    }

    /** @return ListItem[] every item of the level being browsed, whatever the filters */
    private function levelItems(): array
    {
        $parent = $this->getCurrentParent();

        return $parent === null
            ? $this->items->findRootsByCentre($this->centre)
            : $this->items->findChildrenByParent($parent);
    }

    /** @return ListItem[] */
    public function getVisibleItems(): array
    {
        $visible    = $this->levelItems();
        $linkedList = $this->withoutLinkList();

        if (!$this->onlyWithoutTeacher && $linkedList === null) {
            return $visible;
        }

        return array_values(array_filter($visible, function (ListItem $item) use ($linkedList): bool {
            foreach ($this->items->findLeafDescendants($item) as $leaf) {
                if ($this->onlyWithoutTeacher ? $this->lacksTeacherInCourse($leaf) : ($linkedList !== null && !$this->hasLinkInto($leaf, $linkedList))) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Path of ancestors down to (and including) the current parent, starting below the scoped root
     * — the root itself is the breadcrumb's "home", not a crumb.
     *
     * @return ListItem[]
     */
    public function getBreadcrumb(): array
    {
        $trail = [];
        for ($item = $this->getCurrentParent(); $item !== null && !$this->isScopedRoot($item); $item = $item->getParent()) {
            array_unshift($trail, $item);
        }

        return $trail;
    }

    private function isScopedRoot(ListItem $item): bool
    {
        return $this->root !== null && $item->getId()->equals($this->root->getId());
    }

    public function getSelected(): ?ListItem
    {
        if ($this->selectedId === '') {
            return null;
        }

        return $this->items->findByIdAndCentre($this->selectedId, $this->centre);
    }

    // ── Navigation actions ───────────────────────────────────────────────────

    #[LiveAction]
    public function selectItem(#[LiveArg] string $id): void
    {
        $this->selectedId = $id;
        $this->loadDetail();
    }

    #[LiveAction]
    public function clearSelection(): void
    {
        $this->selectedId = '';
        $this->errors     = [];
    }

    #[LiveAction]
    public function openLevel(#[LiveArg] string $id): void
    {
        $this->currentParentId = $this->resolveParentId($id);
        $this->selectedId      = '';
        $this->errors          = [];
    }

    /**
     * Writes the changes and forgets the off-course pairs read from the tree: the render that follows reads them again (the repository
     * drops its own per-request tree on any flush; a deleted item left in either has lost its id, Doctrine unsets it on removal).
     */
    private function save(): void
    {
        $this->em->flush();
        $this->offCourseMemo = null;
    }

    private function loadDetail(): void
    {
        $this->errors           = [];
        $this->confirmingDelete = false;
        $this->deleteBlockers   = [];
        $selected                = $this->getSelected();
        $this->editName          = $selected?->getName() ?? '';
        $this->editActive        = $selected?->isActive() ?? true;
        $this->associationKeys   = $this->associationKeysFor($selected);
        $this->teacherIds        = array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $selected?->getTeachers() ?? []);
        $this->linkedListIds     = array_map(static fn (ListItem $l): string => $l->getId()->toRfc4122(), $this->managedList()?->getLinkedLists() ?? []);
        $this->linkedListsConfirmKey        = '';
        $this->linkedListsConfirmCount      = 0;
        $this->linkedListsConfirmActivities = [];
    }

    /** @return string[] */
    private function associationKeysFor(?ListItem $item): array
    {
        if ($item === null) {
            return [];
        }

        return array_map(static fn (ListItemAssociation $a): string => $a->key(), $item->getAssociations());
    }

    // ── Add / save / delete ──────────────────────────────────────────────────

    /** Desktop tree only: toggles the inline add-box under $parentId (or the root box, for self::ROOT_SENTINEL). */
    #[LiveAction]
    public function toggleAdd(#[LiveArg] string $parentId): void
    {
        $this->addingParentId = $this->addingParentId === $parentId ? '' : $parentId;
        $this->addName        = '';
        $this->errors         = [];
    }

    /**
     * $parentId is '' for a root item — passed explicitly by both views: the mobile add box
     * always targets $currentParentId (whichever level is being browsed), the desktop tree's
     * per-node add box targets that node.
     */
    #[LiveAction]
    public function addItem(#[LiveArg] string $parentId = ''): void
    {
        $name = trim($this->addName);
        if ($name === '') {
            $this->errors = ['add' => $this->t('responsibilities.lists.error.name_required')];

            return;
        }

        $parentId = $this->resolveParentId($parentId);
        $parent   = $parentId === '' ? null : $this->items->findByIdAndCentre($parentId, $this->centre);
        if ($parentId !== '' && $parent === null) {
            return;
        }

        $item = (new ListItem())
            ->setEducationalCentre($this->centre)
            ->setName($name)
            ->setPosition($parent === null ? $this->items->nextRootPosition($this->centre) : $this->items->nextChildPosition($parent));
        $item->setParent($parent);

        $this->em->persist($item);
        $this->save();

        $this->addName        = '';
        $this->addingParentId = '';
        $this->selectItem($item->getId()->toRfc4122());
    }

    #[LiveAction]
    public function saveDetail(): void
    {
        $selected = $this->getSelected();
        if ($selected === null) {
            return;
        }

        $name = trim($this->editName);
        if ($name === '') {
            $this->errors = ['name' => $this->t('responsibilities.lists.error.name_required')];

            return;
        }

        $selected->setName($name);
        $selected->setActive($this->editActive);
        $this->save();

        $this->errors = [];
        $this->flashSuccess($this->t('responsibilities.lists.flash.saved'));
    }

    /**
     * Whether something stands in the way of deleting these items (a whole branch, or several); if so, the error under $errorKey says so
     * and $deleteBlockers lists what, to deal with it or deactivate the item instead.
     *
     * @param array<ListItem> $nodes
     */
    private function blockedDeletion(array $nodes, string $errorKey, string $message): bool
    {
        $this->deleteBlockers = $this->editor->deletionBlockers($this->centre, $nodes);
        if ($this->deleteBlockers === []) {
            return false;
        }
        $this->errors = [$errorKey => $this->t($message)];

        return true;
    }

    #[LiveAction]
    public function askDelete(): void
    {
        $this->confirmingDelete = true;
        $this->deleteBlockers   = [];
    }

    /** Also closes what a refused deletion showed (its error and what was in the way). */
    #[LiveAction]
    public function cancelDelete(): void
    {
        $this->confirmingDelete = false;
        $this->deleteBlockers   = [];
        unset($this->errors['delete']);
    }

    /**
     * Deletes the selected item, along with its whole subtree if it has children — a list item is
     * just a node in a tree the centre defines for itself, so "delete this branch" is a normal,
     * expected operation, not something that should force clearing out every child by hand first.
     * Blocked if the item itself or ANY descendant is still in use (ListItemUsage::blocking(): a profile's list source, a teacher's
     * assignment, an activity's configuration, a delivery) — deleting through that would silently orphan it; the screen then lists
     * what is in the way (blockedDeletion()).
     */
    #[LiveAction]
    public function deleteSelected(): ?Response
    {
        $this->confirmingDelete = false;
        $selected               = $this->getSelected();
        if ($selected === null) {
            return null;
        }

        $subtree = $this->items->findSubtree($selected);
        if ($this->blockedDeletion($subtree, 'delete', 'responsibilities.lists.error.delete_in_use')) {
            return null;
        }

        // Deleting the managed list itself leaves this screen with nothing to show: back to the lists.
        $wasScopedRoot = $this->isScopedRoot($selected);

        $parent = $selected->getParent();

        // Remove deepest descendants first: findSubtree() walks pre-order (parent before its
        // children), so reversing it guarantees every node is removed only after all of its own
        // descendants already are.
        foreach (array_reverse($subtree) as $node) {
            $this->em->remove($node);
        }
        $this->save();

        if ($wasScopedRoot) {
            $this->addFlash('success', $this->t('responsibilities.lists.flash.deleted'));

            return $this->redirectToRoute('app_responsibilities_lists', ['centreId' => $this->centre->getId()]);
        }

        $this->selectedId      = '';
        $this->currentParentId = $parent?->getId()->toRfc4122() ?? '';
        $this->loadDetail();
        $this->flashSuccess($this->t('responsibilities.lists.flash.deleted'));

        return null;
    }

    // ── Reordering ───────────────────────────────────────────────────────────

    #[LiveAction]
    public function moveUp(#[LiveArg] string $id): void
    {
        $this->move($id, -1);
    }

    #[LiveAction]
    public function moveDown(#[LiveArg] string $id): void
    {
        $this->move($id, 1);
    }

    private function move(string $id, int $direction): void
    {
        $target = $this->items->findByIdAndCentre($id, $this->centre);
        if ($target === null) {
            return;
        }

        $parent   = $target->getParent();
        $siblings = array_values($parent === null
            ? $this->items->findRootsByCentre($this->centre)
            : $this->items->findChildrenByParent($parent));

        $index = null;
        foreach ($siblings as $i => $sibling) {
            if ($sibling === $target) {
                $index = $i;

                break;
            }
        }

        $swapWith = $index === null ? null : ($siblings[$index + $direction] ?? null);
        if ($swapWith === null) {
            return;
        }

        $targetPosition = $target->getPosition();
        $target->setPosition($swapWith->getPosition());
        $swapWith->setPosition($targetPosition);

        $this->save();
    }

    /**
     * Desktop drag-and-drop: called once per drop with the id of the dragged item, the id of the
     * list it was dropped into ('' for the root list) and the full ordered list of item ids now
     * in that destination list (including the dragged one), read straight from the DOM by the
     * SortableJS wrapper. Handles same-level reordering and reparenting in one call — mirrors
     * DocumentSectionTreeComponent::moveSection().
     *
     * @param string[] $orderedIds
     */
    #[LiveAction]
    public function moveListItem(#[LiveArg] string $id, #[LiveArg] string $newParentId, #[LiveArg] array $orderedIds): void
    {
        $target = $this->items->findByIdAndCentre($id, $this->centre);
        // With «Sin docente» on, the siblings sent are only the visible ones: numbering them would scramble the hidden ones.
        if ($target === null || $this->isFiltered()) {
            return;
        }

        $newParentId = $this->resolveParentId($newParentId);
        $newParent   = $newParentId === '' ? null : $this->items->findByIdAndCentre($newParentId, $this->centre);
        if ($newParentId !== '' && $newParent === null) {
            return;
        }

        $oldParent   = $target->getParent();
        $oldParentId = $oldParent?->getId()->toRfc4122() ?? '';

        try {
            $target->setParent($newParent);
        } catch (\LogicException) {
            return;
        }

        // The centre's tree is read once for all the siblings (not one query per id).
        $index = $this->editor->itemIndex($this->centre);
        foreach ($orderedIds as $position => $siblingId) {
            $sibling = $siblingId === $id ? $target : ($index[(string) $siblingId] ?? null);
            $sibling?->setPosition($position);
        }

        if ($oldParentId !== $newParentId) {
            $remaining = $oldParent === null
                ? $this->items->findRootsByCentre($this->centre)
                : $this->items->findChildrenByParent($oldParent);

            $position = 0;
            foreach ($remaining as $sibling) {
                if ($sibling === $target) {
                    continue;
                }
                $sibling->setPosition($position);
                ++$position;
            }
        }

        $this->save();
    }

    #[LiveAction]
    public function sortAlphabetically(): void
    {
        $items = $this->levelItems();
        usort($items, static fn (ListItem $a, ListItem $b) => strcmp($a->getName(), $b->getName()));

        foreach ($items as $position => $item) {
            $item->setPosition($position);
        }

        $this->save();
    }

    // ── Associations: elements of the associated lists, plain profiles ───────

    /** The list being managed: the scoped root, or the selected item's own list in the centre-wide view. */
    private function managedList(): ?ListItem
    {
        return $this->root ?? $this->getSelected()?->getRoot();
    }

    /** @return list<array{key: string, label: string, group: string}> what an element of the managed list can be associated with (ListItemEditor) */
    public function getAssociationOptions(): array
    {
        return $this->editor->associationOptions($this->centre, $this->managedList());
    }

    /** @return list<array{name: string, options: list<array{key: string, label: string, group: string}>}> the same, by list, for the picker's groups */
    public function getAssociationGroups(): array
    {
        return $this->editor->associationGroups($this->centre, $this->managedList());
    }

    #[LiveAction]
    public function saveAssociation(): void
    {
        $selected = $this->getSelected();
        if ($selected === null) {
            return;
        }

        // The item ends up with exactly the picked ones.
        $associations = $this->editor->associationsFor($this->centre, $this->managedList(), $this->associationKeys);
        $selected->clearAssociations();
        foreach ($associations as $association) {
            ListItemEditor::associate($selected, $association);
        }
        $this->save();
        $this->flashSuccess($this->t($associations === [] ? 'responsibilities.lists.association.flash.cleared' : 'responsibilities.lists.association.flash.saved'));
    }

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

    // ── Associated teachers ──────────────────────────────────────────────────

    /** @var list<Teacher>|null the teachers of the active course by name, read once per request when first needed */
    private ?array $courseTeachers = null;

    /**
     * @return list<Teacher> who can be associated: the active teachers of the centre's active course, by name — the same rule that
     *                       makes an association count (LeafTeachers::isInCourse()), so nobody can be picked who would count for nothing
     */
    public function getTeacherOptions(): array
    {
        return $this->courseTeachers ??= $this->editor->teacherOptions($this->centre);
    }

    /**
     * The options of the panel's picker for $item: the course's teachers plus those it already has as its own that are no longer in the
     * course — so saving does not silently drop them (they show in red; «Quitar docentes fuera de curso» is how they go).
     *
     * @return list<Teacher>
     */
    public function getTeacherOptionsFor(ListItem $item): array
    {
        $options = $this->getTeacherOptions();
        $known   = array_fill_keys(array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $options), true);
        foreach ($item->getTeachers() as $teacher) {
            if (!isset($known[$teacher->getId()->toRfc4122()])) {
                $options[] = $teacher;
            }
        }

        return $options;
    }

    /** Whether $teacher is outside the active course (or inactive): their association counts for nothing — red, like in Asignar perfiles. */
    public function isTeacherOutOfCourse(Teacher $teacher): bool
    {
        return !$this->leafTeachers->isInCourse($teacher, $this->centre);
    }

    /**
     * The teachers behind the badge of an item in the tree: its own and those it inherits, with the names for the tooltip.
     *
     * @return array{own: list<Teacher>, inherited: list<Teacher>, count: int, names: string, allOutOfCourse: bool}
     */
    public function teacherBadge(ListItem $item): array
    {
        $own       = $item->getTeachers();
        $inherited = array_map(static fn (array $pair): Teacher => $pair['teacher'], $item->getInheritedTeachers());
        $all       = [...$own, ...$inherited];
        $names     = array_map(
            fn (Teacher $t): string => $t->getName()->full() . ($this->isTeacherOutOfCourse($t) ? ' (' . $this->t('responsibilities.lists.teachers.out_of_course') . ')' : ''),
            $all,
        );
        $outOfCourse = \count(array_filter($all, fn (Teacher $t): bool => $this->isTeacherOutOfCourse($t)));

        return ['own' => $own, 'inherited' => $inherited, 'count' => \count($names), 'names' => implode(', ', $names), 'allOutOfCourse' => $all !== [] && $outOfCourse === \count($all)];
    }

    #[LiveAction]
    public function saveTeachers(): void
    {
        $selected = $this->getSelected();
        if ($selected === null) {
            return;
        }

        ListItemEditor::setTeachers($selected, ListItemEditor::teachersFor($this->getTeacherOptions(), $this->teacherIds, $selected->getTeachers()));
        $this->save();
        $this->teacherIds = array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $selected->getTeachers());
        $this->flashSuccess($this->t('responsibilities.lists.teachers.flash.saved'));
    }

    /**
     * Every item of this list (of the centre, in the centre-wide view) with an own teacher that is outside the active course, as the
     * associations to remove — what «Quitar docentes fuera de curso (N)» counts and removes.
     *
     * @return list<array{item: ListItem, teacher: Teacher}>
     */
    private function offCourseAssociations(): array
    {
        return $this->offCourseMemo ??= $this->findOffCourseAssociations();
    }

    /** @var list<array{item: ListItem, teacher: Teacher}>|null read once per render (both headers ask), forgotten whenever teachers change */
    private ?array $offCourseMemo = null;

    /** @return list<array{item: ListItem, teacher: Teacher}> */
    private function findOffCourseAssociations(): array
    {
        // From the tree the repository already holds for this request (no query of its own on every render).
        $items = $this->root !== null ? $this->items->findSubtree($this->root) : $this->items->findAllInTree($this->centre);

        $found = [];
        foreach ($items as $item) {
            foreach ($item->getTeachers() as $teacher) {
                if ($this->isTeacherOutOfCourse($teacher)) {
                    $found[] = ['item' => $item, 'teacher' => $teacher];
                }
            }
        }

        return $found;
    }

    public function getOffCourseTeacherCount(): int
    {
        return \count($this->offCourseAssociations());
    }

    #[LiveAction]
    public function askRemoveOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = true;
    }

    #[LiveAction]
    public function cancelRemoveOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = false;
    }

    #[LiveAction]
    public function removeOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = false;
        $removed = 0;
        foreach ($this->offCourseAssociations() as $pair) {
            $pair['item']->removeTeacher($pair['teacher']);
            ++$removed;
        }
        $this->offCourseMemo = null;
        $this->save();
        $this->loadDetail();
        $this->flashSuccess($this->translator->trans('responsibilities.lists.teachers.flash.off_course_removed', ['%count%' => $removed], 'admin'));
    }

    #[LiveAction]
    public function toggleOnlyWithoutTeacher(): void
    {
        $this->onlyWithoutTeacher = !$this->onlyWithoutTeacher;
        $this->onlyWithoutLinkTo  = '';
    }

    // ── «No heredar» ──────────────────────────────────────────────────────────

    /**
     * Turns the selected item's inheritance off or on («No heredar»). Off, it keeps only its own associations and teachers, and its
     * branch inherits from it, nothing from above: the way to cover what an ancestor gives (inheritance accumulates).
     */
    #[LiveAction]
    public function toggleInherits(): void
    {
        $selected = $this->getSelected();
        if ($selected === null || $selected->getParent() === null) {
            return; // a root has nothing above to inherit
        }

        $selected->setInheritsAssociations(!$selected->inheritsAssociations());
        $this->save();
        $this->flashSuccess($this->t($selected->inheritsAssociations() ? 'responsibilities.lists.inherit.flash.on' : 'responsibilities.lists.inherit.flash.off'));
    }

    /**
     * What «No heredar» means for an item, to say it beside the box: what comes from above (cut while it does not inherit) and how
     * many elements of its branch — itself included when it is a leaf — that reaches.
     *
     * @return array{associations: list<array{item: ListItem, association: \App\Model\ListItemAssociation}>, teachers: list<array{item: ListItem, teacher: \App\Entity\Teacher}>, leaves: int}
     */
    public function inheritanceFor(ListItem $item): array
    {
        return $item->getInheritanceFromAbove() + ['leaves' => \count($this->items->findLeafIdsUnder($item))];
    }

    /** Whether the tree shows only part of each list («Sin docente», «sin Departamento»): then nothing can be dragged. */
    public function isFiltered(): bool
    {
        return $this->onlyWithoutTeacher || $this->withoutLinkList() !== null;
    }

    // ── Bulk selection (the bar is ListItemBulkBarComponent) ─────────────────

    /** «Desmarcar todo»: nothing checked, still selecting (the bar keeps what was chosen in it). */
    #[LiveAction]
    public function uncheckAll(): void
    {
        $this->bulkSelectedIds = [];
        $this->deleteBlockers  = [];
    }

    #[LiveAction]
    public function toggleBulkSelectMode(): void
    {
        $this->bulkSelectMode  = !$this->bulkSelectMode;
        $this->bulkSelectedIds = [];
        $this->deleteBlockers  = [];
        $this->errors          = [];
        // Editing one item's own detail panel while bulk-selecting several others would be a confusing overlap — close it.
        $this->selectedId = '';
    }

    private function t(string $key): string
    {
        return $this->translator->trans($key, [], 'admin');
    }

    /**
     * LiveAction responses only re-render this component's fragment, not the
     * layout, so a plain addFlash() never reaches the page until the next
     * full navigation. Dispatch a browser event instead so the layout's JS
     * can render the flash immediately.
     */
    private function flashSuccess(string $message): void
    {
        $this->dispatchBrowserEvent('flash:show', ['type' => 'success', 'message' => $message]);
    }
}
