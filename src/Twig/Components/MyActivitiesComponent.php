<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityObligationGroup;
use App\Model\AgendaEntry;
use App\Model\ActivityObligationStatus;
use App\Repository\ActivityRepository;
use App\Service\ActivityObligationFinder;
use App\Service\OwnCompletionManager;
use App\Service\TeacherAgendaBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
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
 *
 * The "Mejora continua" tasks and the documents to read (TeacherAgendaBuilder::besidesActivities())
 * are listed with them, as things to do: by date, those without one after what is overdue or due this week, as on the dashboard.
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

    /** @var list<AgendaEntry>|null */
    private ?array $others = null;

    public function __construct(
        private readonly ActivityObligationFinder $finder,
        private readonly TeacherAgendaBuilder $agenda,
        private readonly TranslatorInterface $translator,
        private readonly OwnCompletionManager $ownCompletions,
        private readonly ActivityRepository $activities,
        private readonly ClockInterface $clock,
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
        return count($this->getItems()) + count($this->getOthers());
    }

    /** How many obligations fall in each ActivityObligationStatus group ("todo", "waiting"…); tasks and readings are always to do. */
    public function countInGroup(string $group): int
    {
        return count(array_filter($this->getItems(), static fn (ActivityDashboardItem $i): bool => $i->status->group() === $group))
            + ($group === ActivityObligationStatus::GROUP_TODO ? count($this->getOthers()) : 0);
    }

    /** Of the actionable ones, how many are past their deadline. */
    public function getOverdueCount(): int
    {
        return count(array_filter($this->getItems(), static fn (ActivityDashboardItem $i): bool => $i->status->isOverdue()))
            + count(array_filter($this->getOthers(), static fn (AgendaEntry $e): bool => $e->bucket === AgendaEntry::OVERDUE));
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
     * The flat view's rows: getFilteredItems(), one row per activity, and the tasks and documents to read.
     *
     * @return list<ActivityObligationGroup|AgendaEntry>
     */
    public function getRows(): array
    {
        return $this->byDate(ActivityObligationGroup::fold($this->getFilteredItems()), $this->getFilteredOthers());
    }

    /** @return list<AgendaEntry> tasks and documents to read, under the same search and filters as the activities */
    private function getFilteredOthers(): array
    {
        if (in_array($this->statusFilter, self::FILTERABLE_GROUPS, true) && $this->statusFilter !== ActivityObligationStatus::GROUP_TODO) {
            return [];
        }

        $query = mb_strtolower(trim($this->searchQuery));
        if ($query === '') {
            return $this->getOthers();
        }

        return array_values(array_filter($this->getOthers(), fn (AgendaEntry $e): bool => array_filter([
            $e->task?->label(),
            $e->task?->code(),
            $e->reading?->getName(),
            $e->reading?->getFolder()->getName(),
            $this->kindLabel($e),
        ], static fn (?string $text): bool => $text !== null && str_contains(mb_strtolower($text), $query)) !== []));
    }

    /**
     * Merges both kinds of row by date.
     *
     * @param list<ActivityObligationGroup> $rows
     * @param list<AgendaEntry>             $others
     *
     * @return list<ActivityObligationGroup|AgendaEntry>
     */
    private function byDate(array $rows, array $others): array
    {
        $merged = [...$others, ...$rows];
        usort($merged, fn (ActivityObligationGroup|AgendaEntry $a, ActivityObligationGroup|AgendaEntry $b): int => $this->dateOf($a) <=> $this->dateOf($b));

        return $merged;
    }

    /** Without a date, right after what is due this week: the same place as on the dashboard (AgendaEntry::ANYTIME). */
    private function dateOf(ActivityObligationGroup|AgendaEntry $row): \DateTimeImmutable
    {
        return $row instanceof AgendaEntry ? $row->dueDate ?? $this->clock->now()->modify('+7 days') : $row->items[0]->deadline;
    }

    /**
     * Only meaningful when $groupBy !== 'deadline' — the flat view renders getRows() instead. Groups are themselves ordered by their most urgent (soonest-deadline)
     * item, except the 'status' grouping, which always follows whose move it is: to do, waiting
     * for approval, not open yet, closed, done — regardless of individual deadlines.
     *
     * @return list<array{label: string, items: list<ActivityDashboardItem>, count: int, rows: non-empty-list<ActivityObligationGroup|AgendaEntry>}>
     */
    public function getGroups(): array
    {
        /** @var array<string, list<ActivityDashboardItem>> $items */
        $items = [];
        foreach ($this->getFilteredItems() as $item) {
            $items[$this->groupLabel($item)][] = $item;
        }
        /** @var array<string, list<AgendaEntry>> $others */
        $others = [];
        foreach ($this->getFilteredOthers() as $entry) {
            $others[$this->groupLabelOfOther($entry)][] = $entry;
        }

        $groups = [];
        foreach (array_keys($items + $others) as $label) {
            $ownItems  = $items[$label] ?? [];
            $ownOthers = $others[$label] ?? [];
            $rows      = $this->byDate($this->groupBy === 'category' ? ActivityObligationGroup::fold($ownItems) : $this->unfolded($ownItems), $ownOthers);
            if ($rows === []) {
                continue;
            }
            // A label can be a number ("2026"), which PHP turns into an int key.
            $groups[] = ['label' => (string) $label, 'items' => $ownItems, 'count' => \count($ownItems) + \count($ownOthers), 'rows' => $rows];
        }

        if ($this->groupBy === 'status') {
            $order = array_flip(array_map(fn (string $group): string => $this->translator->trans('mine.group.' . $group, [], 'activity_content'), self::STATUS_GROUP_ORDER));
            usort($groups, static fn (array $a, array $b): int => ($order[$a['label']] ?? 0) <=> ($order[$b['label']] ?? 0));
        } else {
            usort($groups, fn (array $a, array $b): int => $this->dateOf($a['rows'][0]) <=> $this->dateOf($b['rows'][0]));
        }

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

    private function groupLabelOfOther(AgendaEntry $entry): string
    {
        return match ($this->groupBy) {
            'category' => $this->kindLabel($entry),
            'profile'  => $this->translator->trans('mine.no_owner_label', [], 'activity_content'),
            'status'   => $this->translator->trans('mine.group.' . ActivityObligationStatus::GROUP_TODO, [], 'activity_content'),
            default => '',
        };
    }

    /** What stands for the category of a row that isn't an activity: the section it belongs to. */
    private function kindLabel(AgendaEntry $entry): string
    {
        return $this->translator->trans($entry->reading !== null ? 'document_tree' : 'quality', [], 'navigation');
    }

    /** @return list<AgendaEntry> */
    private function getOthers(): array
    {
        return $this->others ??= $this->agenda->besidesActivities($this->teacher(), $this->centre);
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
