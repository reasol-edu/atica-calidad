<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySubmissionScope;
use App\Entity\ApprovalStepType;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ImprovementAction;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Model\ActivitySubmissionSlot;
use App\Model\ApprovalStepPlan;
use App\Model\ProfileAssignmentRow;
use App\Model\ProfileDuty;
use App\Model\ProfileDutySection;
use App\Repository\ActivityRepository;
use App\Repository\DocumentRepository;
use App\Repository\DocumentSectionRepository;
use App\Repository\FolderRepository;
use App\Repository\FormModelRevisionRepository;
use App\Repository\ImprovementActionRepository;
use App\Repository\SchoolEventRepository;
use App\Service\Approval\ApprovalCircuit;
use App\Service\Form\FormDefinition;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The report «Responsabilidades por perfil»: what each profile has to do during the academic year, whoever has it — not whether it is
 * done. By month, from the day the centre starts its year, what has a date (activities, their reviews, documents to look over, actions,
 * indicators, events); then what lasts the whole year (folders, documents to read). What everybody has to do comes once, in a section of
 * its own.
 *
 * The academic year is the active one of the centre, whatever the day: a new one, once active, is told before it starts. Until then the
 * teachers' own lists, which go by the date, are still in the one that ends.
 *
 * A section is always of what a person can hold: a plain profile or a subprofile. A whole profile or an intermediate element stands for
 * the subprofiles under it, and what is asked of them is asked of each (DocumentTreeAccessChecker::coversRow()).
 *
 * The rules are the ones the teachers' own lists go by: the submissions and dates of an activity (ActivitySubmissionSlotBuilder,
 * ActivityDeadlineChecker), who owes each (SlotResponsibility), who decides a step (ApprovalCircuit). Everything is read once for the
 * centre, so asking for every profile costs about the same as asking for one.
 */
final class ProfileDutyReportBuilder
{
    /** Where the duties of everybody are gathered. */
    private const string EVERYBODY = '';

    /** @var array<string, array<string, array{duty: ProfileDuty, details: array<string, true>}>> by row key, then by what makes it the same duty */
    private array $found = [];

    /** @var list<ProfileAssignmentRow> the rows of the report being built */
    private array $rows = [];

    /** First day of the academic year reported (ActivityDeadlineChecker::courseOf()). */
    private \DateTimeImmutable $courseStart;

    public function __construct(
        private readonly ProfileAssignmentRowBuilder $rowBuilder,
        private readonly DocumentTreeAccessChecker $access,
        private readonly ActivityRepository $activities,
        private readonly ActivitySubmissionSlotBuilder $slots,
        private readonly SlotResponsibility $responsibility,
        private readonly ActivityDeadlineChecker $deadline,
        private readonly FormModelRevisionRepository $models,
        private readonly ApprovalCircuit $circuit,
        private readonly FolderRepository $folders,
        private readonly DocumentSectionRepository $sections,
        private readonly DocumentRepository $documents,
        private readonly ImprovementActionRepository $actions,
        private readonly IndicatorBoardBuilder $indicators,
        private readonly SchoolEventRepository $events,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * The profiles and subprofiles that the picked rows of the centre stand for, in the order of the picker, once each. Keys that are
     * not of the centre are ignored.
     *
     * @param list<string>|null $keys keys of ProfileAssignmentRowBuilder::buildActiveRowsForPicker(); null for all
     *
     * @return list<ProfileAssignmentRow>
     */
    public function rowsFor(EducationalCentre $centre, ?array $keys): array
    {
        $picker = $this->rowBuilder->buildActiveRowsForPicker($centre);
        $leaves = [];
        foreach ($this->rowBuilder->buildActiveRows($centre) as $row) {
            $leaves[$row->key()] = $row;
        }
        $picked = array_filter($picker, static fn (ProfileAssignmentRow $row): bool => $keys === null || \in_array($row->key(), $keys, true));

        $rows = [];
        foreach ($picker as $candidate) {
            $leaf = $leaves[$candidate->key()] ?? null;
            if ($leaf !== null && array_any($picked, fn (ProfileAssignmentRow $row): bool => $this->access->pairCoversRow($row->profile, $row->listItem, $leaf))) {
                $rows[] = $leaf;
            }
        }

        return $rows;
    }

    /** The name of the academic year the report is of: the active one, or else the one today falls in. */
    public function courseName(EducationalCentre $centre): string
    {
        return $centre->getActiveAcademicYear()?->getName()
            ?? ActivityDeadlineChecker::academicYearLabel((int) $this->deadline->currentCourse($centre)[0]->format('Y'));
    }

    /**
     * @param list<ProfileAssignmentRow> $rows see rowsFor()
     *
     * @return list<ProfileDutySection> one per row, and the one of everybody at the end
     */
    public function build(EducationalCentre $centre, array $rows): array
    {
        $this->rows  = $rows;
        $this->found = [];
        try {
            // The whole tree of sections at once: the paths and restrictions of each folder walk up it.
            $this->sections->findAllByCentre($centre);
            [$from, $to] = $this->deadline->courseOf($centre, $centre->getActiveAcademicYear());
            $this->courseStart = $from;

            $this->addActivities($centre);
            $this->addFolders($centre);
            $this->addDocuments($centre, $from, $to);
            $this->addActions($centre, $from, $to);
            $this->addIndicatorsAndEvents($centre);

            return [...array_map(fn (ProfileAssignmentRow $row): ProfileDutySection => $this->section($row), $rows), $this->section(null)];
        } finally {
            $this->rows  = [];
            $this->found = [];
        }
    }

    private function addActivities(EducationalCentre $centre): void
    {
        $inForce  = $this->models->findAllInForceByCentre($centre);
        foreach ($this->activities->findAllByCentre($centre) as $activity) {
            if ($activity->requiresSubmissions()) {
                $model = $activity->isForm() ? $activity->getFormModel() : null;
                $plan  = $model === null ? [] : $this->circuit->planOf(($inForce[$model->getId()->toRfc4122()] ?? null)?->getDefinition() ?? [], $centre);
                $this->addDeliveries($activity, $plan !== [] ? $plan : ($activity->getFolder()?->getApprovalPlan() ?? []));

                continue;
            }
            $duty = $this->activityDuty('do', $activity, null);
            if ($activity->isGeneral()) {
                $this->add(self::EVERYBODY, $duty, '', $activity->getId()->toRfc4122());
            } else {
                $this->addToRows($duty, fn (ProfileAssignmentRow $row): bool => $this->access->coversRow($activity->getProfileRestrictions(), $row), '', $activity->getId()->toRfc4122());
            }
        }
    }

    /**
     * The deliveries of an activity for whoever owes them, one duty per dates with its elements together, and their review for whoever
     * decides it: the steps of its circuit, the model's or else the folder's.
     *
     * @param list<ApprovalStepPlan> $plan
     */
    private function addDeliveries(Activity $activity, array $plan): void
    {
        $folder = $activity->getFolder();
        if ($folder === null) {
            return;
        }
        $id    = $activity->getId()->toRfc4122();
        $slots = $this->slots->buildSlotsByRow($activity);
        $individual = $activity->getSubmissionScope() === ActivitySubmissionScope::Individual;
        // With dates of their own, each review says which elements or evaluation it is of.
        $ownDates = \count(array_unique(array_map(fn (ActivitySubmissionSlot $s): string => $this->activityDuty('deliver', $activity, $s->deadlineItem($activity))->when(), $slots))) > 1;

        foreach ($slots as $slot) {
            $dated  = $slot->deadlineItem($activity);
            $detail = $slot->nameListItem !== null
                ? $slot->displayName
                : implode(' · ', array_map(static fn (ListItem $value): string => $value->getName(), $slot->combination));

            $byTeachers = $this->responsibility->teachersOf($activity, $slot) !== [];
            if ($byTeachers) {
                $this->add(self::EVERYBODY, $this->activityDuty('deliver', $activity, $dated), $this->t('of_their_elements'), $id);
            }
            // Shared and with teachers of its own, it is theirs and not the profile's (SlotResponsibility::owns()).
            if (!$byTeachers || $individual) {
                $this->add(ProfileAssignmentRow::keyFor($slot->profile, $slot->listItem), $this->activityDuty('deliver', $activity, $dated), $detail, $id);
            }

            $of = $ownDates && $dated !== null && $activity->getDeadlineOverride($dated) !== null ? $dated->getName() : '';
            foreach ($plan as $step) {
                $scoped = $step->elementScoped ? self::limited($step->people, $slot) : [];
                $duty   = $this->activityDuty($step->type->value, $activity, $dated, $step->name);
                $people = $scoped === [] ? $step->people : $scoped;
                $this->addToRows(
                    $duty,
                    fn (ProfileAssignmentRow $row): bool => array_any($people, fn (array $pair): bool => $this->access->pairCoversRow($pair[0], $pair[1], $row)),
                    $scoped === [] ? $of : $detail,
                    $id,
                );
            }
        }
    }

    /**
     * The people of a step limited to the element for the delivery of $slot, as ApprovalCircuit works them out for a document; empty when
     * the element has no subprofile of theirs: then the step is anyone's who holds its profiles.
     *
     * @param list<array{SpecificProfile, ?ListItem}> $people
     *
     * @return list<array{SpecificProfile, ?ListItem}>
     */
    private static function limited(array $people, ActivitySubmissionSlot $slot): array
    {
        $limited = $fixed = [];
        foreach ($people as [$profile, $listItem]) {
            if ($listItem !== null || $profile->getListItem() === null) {
                $fixed[] = [$profile, $listItem];

                continue;
            }
            foreach (ApprovalCircuit::subprofilesFor($profile, $slot->nameListItem, $slot->profile === $profile ? $slot->listItem : null) as $subprofile) {
                $limited[] = [$profile, $subprofile];
            }
        }

        return $limited === [] ? [] : [...$fixed, ...$limited];
    }

    private function addFolders(EducationalCentre $centre): void
    {
        foreach ($this->folders->findInUseByCentreWithProfiles($centre) as $folder) {
            $roles = ['responsible' => $folder->getResponsibleProfiles()];
            if ($folder->getActivity() === null) {
                // Of an activity's folder, uploading and reviewing are already said, with their dates.
                $roles += ['upload' => $folder->getUploadProfiles()];
                foreach ($folder->getApprovalSteps() as $step) {
                    $roles[$step->getType()->value] = [...$roles[$step->getType()->value] ?? [], ...$step->getApprovers()];
                }
            }
            $duty = new ProfileDuty('folder', $folder->getName(), place: self::sectionPath($folder->getDocumentSection()));
            foreach ($roles as $role => $profiles) {
                $this->addToRows($duty, fn (ProfileAssignmentRow $row): bool => $this->access->coversRow($profiles, $row), $this->t('role.' . $role), $folder->getId()->toRfc4122());
            }
        }
    }

    private function addDocuments(EducationalCentre $centre, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        foreach ($this->documents->findWithNextReviewUpTo($centre, $to) as $document) {
            $folder = $document->getFolder();
            $this->addToRows(
                new ProfileDuty('document_review', $document->getName(), place: self::folderPath($folder), deadline: $document->getNextReviewAt()),
                fn (ProfileAssignmentRow $row): bool => $this->access->coversRow($folder->getResponsibleProfiles(), $row),
                ($document->getNextReviewAt() ?? $from) < $from ? $this->t('overdue_from_before') : '',
                $document->getId()->toRfc4122(),
            );
        }

        foreach ($this->documents->findRequiringReadAcknowledgementByCentre($centre) as $document) {
            $folder = $document->getFolder();
            $duty   = new ProfileDuty('read', $document->getName(), place: self::folderPath($folder));
            if ($this->access->isFolderOpenToEveryone($folder)) {
                $this->add(self::EVERYBODY, $duty, '', $document->getId()->toRfc4122());
            } else {
                $this->addToRows($duty, fn (ProfileAssignmentRow $row): bool => $this->access->rowReachesFolder($row, $folder), '', $document->getId()->toRfc4122());
            }
        }
    }

    private function addActions(EducationalCentre $centre, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        // Due this year, done or not; and what is still open from before, or has no date (the same as QualityTaskFinder asks for).
        $actions = [
            ...array_filter($this->actions->findDueBetween($centre, $from, $to), static fn (ImprovementAction $a): bool => $a->isDone() || $a->getFinding()?->getStatus()->isOpen() !== false),
            ...array_filter($this->actions->findOpenByCentre($centre), static fn (ImprovementAction $a): bool => ($a->getDueDate() === null || $a->getDueDate() < $from) && $a->getFinding()?->getStatus()->isOpen() !== false),
        ];
        foreach ($actions as $action) {
            $profile = $action->getResponsibleProfile();
            if ($profile === null || $action->getResponsibleTeacher() !== null) {
                continue;
            }
            $this->addToRows(
                new ProfileDuty('action', $action->getDescription(), $action->getCode() ?? $action->getFinding()?->getCode() ?? '', $action->getSection()?->getName() ?? $action->getFinding()?->getSection()?->getName() ?? '', $action->getDueDate()),
                fn (ProfileAssignmentRow $row): bool => $this->access->pairCoversRow($profile, null, $row),
                $action->getDueDate() !== null && $action->getDueDate() < $from ? $this->t('overdue_from_before') : '',
                $action->getId()->toRfc4122(),
            );
        }
    }

    private function addIndicatorsAndEvents(EducationalCentre $centre): void
    {
        $year = $centre->getActiveAcademicYear();
        if ($year === null) {
            return;
        }
        foreach ($this->indicators->board($centre, $year) as $process => $indicators) {
            foreach ($indicators as $indicator) {
                $profile = $indicator->indicator->getResponsibleProfile();
                if ($profile === null || $indicator->indicator->getResponsibleTeacher() !== null) {
                    continue;
                }
                $id     = $indicator->indicator->getId()->toRfc4122();
                $duties = array_map(
                    static fn (\App\Model\IndicatorCell $cell): ProfileDuty => new ProfileDuty('indicator', $indicator->indicator->getName(), $cell->period->getName(), $process, $cell->dueDate),
                    $indicator->cells,
                );
                foreach ($duties === [] ? [new ProfileDuty('indicator', $indicator->indicator->getName(), place: $process)] : $duties as $duty) {
                    $this->addToRows($duty, fn (ProfileAssignmentRow $row): bool => $this->access->pairCoversRow($profile, null, $row), '', $id . $duty->detail);
                }
            }
        }

        foreach ($this->events->findAllForAcademicYear($year) as $event) {
            $duty = new ProfileDuty('event', $event->getName(), deadline: $event->getDate(), time: $event->getStartTime()->format('H:i') . '–' . $event->getEndTime()->format('H:i'));
            if ($event->isGeneral()) {
                $this->add(self::EVERYBODY, $duty, '', $event->getId()->toRfc4122());
            } else {
                $this->addToRows($duty, fn (ProfileAssignmentRow $row): bool => $this->access->coversRow($event->getProfileRestrictions(), $row), '', $event->getId()->toRfc4122());
            }
        }
    }

    /**
     * With the dates of the year reported, whatever the day it is asked for: what runs across the start of the year (1–30 September when it
     * starts on the 15th) would otherwise jump to the next one in January (ActivityDeadlineChecker anchors it to the calendar year).
     *
     * @param 'do'|'deliver'|'review'|'approve' $kind
     */
    private function activityDuty(string $kind, Activity $activity, ?ListItem $dated, string $step = ''): ProfileDuty
    {
        return new ProfileDuty(
            $kind,
            $activity->getTitle(),
            $step === '' ? '' : $this->translator->trans('profile_duties.step', ['%step%' => $step], 'reports'),
            self::categoryPath($activity->getCategory()),
            $this->deadline->cycleEndDateNear($activity, $this->courseStart, $dated),
            $this->deadline->cycleStartDateNear($activity, $this->courseStart, $dated),
        );
    }

    /** @param \Closure(ProfileAssignmentRow): bool $isTheirs */
    private function addToRows(ProfileDuty $duty, \Closure $isTheirs, string $detail = '', string $id = ''): void
    {
        foreach ($this->rows as $row) {
            if ($isTheirs($row)) {
                $this->add($row->key(), $duty, $detail, $id);
            }
        }
    }

    /** The same duty twice is one, with the details of both. $id tells apart two things that are called the same. */
    private function add(string $rowKey, ProfileDuty $duty, string $detail = '', string $id = ''): void
    {
        $key = implode('|', [$duty->kind, $id, $duty->title, $duty->place, $duty->detail, $duty->when()]);
        $this->found[$rowKey][$key] ??= ['duty' => $duty, 'details' => []];
        if ($detail !== '') {
            $this->found[$rowKey][$key]['details'][$detail] = true;
        }
    }

    private function section(?ProfileAssignmentRow $row): ProfileDutySection
    {
        $months  = [];
        $allYear = [];
        foreach ($this->found[$row?->key() ?? self::EVERYBODY] ?? [] as ['duty' => $duty, 'details' => $details]) {
            // «Paso «Jefatura del departamento»: Matemáticas; Física».
            $detail = implode(': ', array_filter([$duty->detail, implode('; ', array_keys($details))], static fn (string $part): bool => $part !== ''));
            $duty   = new ProfileDuty($duty->kind, $duty->title, $detail, $duty->place, $duty->deadline, $duty->from, $duty->time);
            // What was due before this year and is still to be done has no month of its own.
            if ($duty->deadline === null || (\in_array($duty->kind, ['document_review', 'action'], true) && $duty->deadline < $this->courseStart)) {
                $allYear[] = $duty;
            } else {
                $months[$this->monthOf($duty->deadline)][] = $duty;
            }
        }
        ksort($months);
        foreach ($months as &$duties) {
            usort($duties, ProfileDuty::compare(...));
        }
        unset($duties);
        usort($allYear, static fn (ProfileDuty $a, ProfileDuty $b): int => array_search($a->kind, ProfileDuty::KINDS, true) <=> array_search($b->kind, ProfileDuty::KINDS, true)
            ?: strnatcasecmp($a->place, $b->place) ?: strnatcasecmp($a->title, $b->title));

        return new ProfileDutySection($row, $months, $allYear, array_map($this->monthTitle(...), array_combine(array_keys($months), array_keys($months))));
    }

    /**
     * The month a date is told in: «2026-10». The one the year starts in, when it is not on the 1st, is two: its first days are the end of
     * the year before («2027-09») and the rest the start of this one («2026-09-15»). In order as they are.
     */
    private function monthOf(\DateTimeImmutable $date): string
    {
        $month = $date->format('Y-m');

        return $this->isSplit($month) && $date->format('d') >= $this->courseStart->format('d') ? $month . $this->courseStart->format('-d') : $month;
    }

    private function isSplit(string $month): bool
    {
        return $this->courseStart->format('j') !== '1' && substr($month, 5, 2) === $this->courseStart->format('m');
    }

    /** «octubre 2026»; of a month in two, which days: «septiembre 2026, desde el día 15». */
    private function monthTitle(string $month): string
    {
        $title = $this->translator->trans('month.' . (int) substr($month, 5, 2), [], 'calendar') . ' ' . substr($month, 0, 4);
        if (!$this->isSplit($month)) {
            return $title;
        }
        $first = (int) $this->courseStart->format('j');
        $from  = \strlen($month) > 7;

        return $this->translator->trans($from ? 'profile_duties.month_from' : 'profile_duties.month_until', ['%month%' => $title, '%day%' => $from ? $first : $first - 1], 'reports');
    }

    private static function folderPath(Folder $folder): string
    {
        return self::sectionPath($folder->getDocumentSection()) . ' › ' . $folder->getName();
    }

    private static function sectionPath(DocumentSection $section): string
    {
        $names = [];
        for ($s = $section; $s !== null; $s = $s->getParent()) {
            array_unshift($names, $s->getName());
        }

        return implode(' › ', $names);
    }

    private static function categoryPath(ActivityCategory $category): string
    {
        $names = [];
        for ($c = $category; $c !== null; $c = $c->getParent()) {
            array_unshift($names, $c->getName());
        }

        return implode(' › ', $names);
    }

    private function t(string $key): string
    {
        return $this->translator->trans('profile_duties.' . $key, [], 'reports');
    }
}
