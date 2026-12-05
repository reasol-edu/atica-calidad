<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityObligationGroup;
use App\Model\ActivityObligationStatus;
use App\Repository\ActivityRepository;
use App\Service\ActivityObligationFinder;
use App\Service\OwnCompletionManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use App\Security\Voter\EducationalCentreVoter;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * "Mis actividades" tab: every activity obligation the current teacher owns in the centre — pending
 * (in time), overdue, or completed — in one place, always sorted by deadline within whatever view
 * is active. $groupBy switches between a flat deadline-ordered list (the default) and three grouped
 * views (by profile/owner label, by category, by done/not-done status); grouping never changes the
 * within-group order, which stays deadline-ascending throughout — including for overdue items,
 * whose deadline already sits in the past, so they naturally surface first without special-casing.
 *
 * In the deadline and category views, the obligations of one activity (several owner rows of a
 * ByProfile activity) fold into one expandable row with an "X/Y" count (ActivityObligationGroup).
 * The profile and status views keep them apart: that's precisely what they group by.
 */
#[AsLiveComponent]
class MyActivitiesComponent extends AbstractController
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use AuthorizedOnEveryRequest;
    use MarksActivitiesDoneTrait;

    private const array GROUP_MODES = ['deadline', 'profile', 'category', 'status'];

    /** The groups the statistic tiles show, i.e. the ones that can be picked as a filter. */
    private const array FILTERABLE_GROUPS = [
        ActivityObligationStatus::GROUP_TODO,
        ActivityObligationStatus::GROUP_WAITING,
        ActivityObligationStatus::GROUP_DONE,
        ActivityObligationStatus::GROUP_UPCOMING,
    ];

    private const array STATUS_GROUP_ORDER = [
        ActivityObligationStatus::GROUP_TODO,
        ActivityObligationStatus::GROUP_WAITING,
        ActivityObligationStatus::GROUP_UPCOMING,
        ActivityObligationStatus::GROUP_CLOSED,
        ActivityObligationStatus::GROUP_DONE,
    ];

    #[LiveProp]
    public EducationalCentre $centre;

    #[LiveProp(writable: true, url: true)]
    public string $searchQuery = '';

    #[LiveProp(writable: true, url: true)]
    public string $groupBy = 'deadline';

    /** When true, getFilteredItems()/getGroups() keep only what the teacher can act on right now (ActivityObligationStatus::isActionable()). */
    #[LiveProp(writable: true, url: true)]
    public bool $onlyPending = false;

    /**
     * The statistic tile picked as a filter: one of FILTERABLE_GROUPS ("todo", "waiting"…), or ''
     * for all. Narrower than $onlyPending, so choosing one switches that off (and vice versa).
     */
    #[LiveProp(writable: true, url: true)]
    public string $statusFilter = '';

    /** @var list<ActivityDashboardItem>|null */
    private ?array $items = null;

    public function __construct(
        private readonly ActivityObligationFinder $finder,
        private readonly TranslatorInterface $translator,
        private readonly OwnCompletionManager $ownCompletions,
        private readonly ActivityRepository $activities,
    ) {}

    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::MEMBER, $this->centre);
    }

    public function mount(EducationalCentre $centre): void
    {
        $this->centre = $centre;
        $this->authorize();
    }

    #[LiveAction]
    public function setGroupBy(#[LiveArg] string $mode): void
    {
        $this->groupBy = in_array($mode, self::GROUP_MODES, true) ? $mode : 'deadline';
    }

    #[LiveAction]
    public function clearSearch(): void
    {
        $this->searchQuery = '';
    }

    #[LiveAction]
    public function toggleOnlyPending(): void
    {
        $this->onlyPending = !$this->onlyPending;
        if ($this->onlyPending) {
            $this->statusFilter = '';
        }
    }

    /** A statistic tile: show only that group, or all again when it is already the one picked. */
    #[LiveAction]
    public function filterByGroup(#[LiveArg] string $group): void
    {
        $this->statusFilter = $this->statusFilter === $group || !in_array($group, self::FILTERABLE_GROUPS, true) ? '' : $group;
        if ($this->statusFilter !== '') {
            $this->onlyPending = false;
        }
    }

    public function getTotal(): int
    {
        return count($this->getItems());
    }

    /** How many obligations fall in each ActivityObligationStatus group ("todo", "waiting"…). */
    public function countInGroup(string $group): int
    {
        return count(array_filter($this->getItems(), static fn (ActivityDashboardItem $i): bool => $i->status->group() === $group));
    }

    /** Of the actionable ones, how many are past their deadline. */
    public function getOverdueCount(): int
    {
        return count(array_filter($this->getItems(), static fn (ActivityDashboardItem $i): bool => $i->status->isOverdue()));
    }

    /**
     * @return list<ActivityDashboardItem> filtered by searchQuery and (when $onlyPending) status,
     *         sorted by deadline ascending — the flat view, and the base order every group's own
     *         items keep too.
     */
    public function getFilteredItems(): array
    {
        $items = $this->getItems();

        if ($this->onlyPending) {
            $items = array_values(array_filter($items, static fn (ActivityDashboardItem $i): bool => $i->status->isActionable()));
        }

        // statusFilter is writable, so it can arrive as anything: an unknown value filters nothing.
        if (in_array($this->statusFilter, self::FILTERABLE_GROUPS, true)) {
            $items = array_values(array_filter($items, fn (ActivityDashboardItem $i): bool => $i->status->group() === $this->statusFilter));
        }

        $query = mb_strtolower(trim($this->searchQuery));
        if ($query !== '') {
            $items = array_values(array_filter(
                $items,
                static fn (ActivityDashboardItem $i): bool => str_contains(mb_strtolower($i->activity->getTitle()), $query)
                    || str_contains(mb_strtolower($i->categoryPath), $query)
                    || ($i->ownerLabel !== null && str_contains(mb_strtolower($i->ownerLabel), $query)),
            ));
        }

        usort($items, static fn (ActivityDashboardItem $a, ActivityDashboardItem $b): int => $a->deadline <=> $b->deadline);

        return $items;
    }

    /**
     * The flat view's rows: getFilteredItems(), one row per activity.
     *
     * @return list<ActivityObligationGroup>
     */
    public function getRows(): array
    {
        return ActivityObligationGroup::fold($this->getFilteredItems());
    }

    /**
     * Only meaningful when $groupBy !== 'deadline' — the flat view renders getFilteredItems()
     * directly instead. Groups are themselves ordered by their most urgent (soonest-deadline)
     * item, except the 'status' grouping, which always follows whose move it is: to do, waiting
     * for approval, not open yet, closed, done — regardless of individual deadlines.
     *
     * @return list<array{label: string, items: list<ActivityDashboardItem>, rows: list<ActivityObligationGroup>}>
     */
    public function getGroups(): array
    {
        $items = $this->getFilteredItems();

        /** @var array<string, list<ActivityDashboardItem>> $buckets */
        $buckets = [];
        foreach ($items as $item) {
            $buckets[$this->groupLabel($item)][] = $item;
        }

        if ($this->groupBy === 'status') {
            $groups = [];
            foreach (self::STATUS_GROUP_ORDER as $group) {
                $label = $this->translator->trans('mine.group.' . $group, [], 'activity_content');
                if (isset($buckets[$label])) {
                    $groups[] = ['label' => $label, 'items' => $buckets[$label], 'rows' => $this->unfolded($buckets[$label])];
                }
            }

            return $groups;
        }

        $groups = [];
        foreach ($buckets as $label => $groupItems) {
            $groups[] = [
                'label' => $label,
                'items' => $groupItems,
                'rows'  => $this->groupBy === 'category' ? ActivityObligationGroup::fold($groupItems) : $this->unfolded($groupItems),
            ];
        }

        usort($groups, static fn (array $a, array $b): int => $a['items'][0]->deadline <=> $b['items'][0]->deadline);

        return $groups;
    }

    /**
     * @param list<ActivityDashboardItem> $items
     *
     * @return list<ActivityObligationGroup> one single-item row per obligation
     */
    private function unfolded(array $items): array
    {
        return array_map(static fn (ActivityDashboardItem $i): ActivityObligationGroup => new ActivityObligationGroup([$i]), $items);
    }

    private function groupLabel(ActivityDashboardItem $item): string
    {
        return match ($this->groupBy) {
            'category' => $item->categoryPath,
            'profile'  => $item->ownerLabel ?? $this->translator->trans('mine.no_owner_label', [], 'activity_content'),
            'status'   => $this->translator->trans('mine.group.' . $item->status->group(), [], 'activity_content'),
            default => '',
        };
    }

    /** @return list<ActivityDashboardItem> */
    private function getItems(): array
    {
        if ($this->items !== null) {
            return $this->items;
        }

        return $this->items = $this->finder->forTeacher($this->teacher(), $this->centre);
    }

    private function teacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
