<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Document;
use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\FindingStatus;
use App\Entity\ImprovementAction;
use App\Entity\Teacher;
use App\Model\ActivityComplianceRow;
use App\Model\ActivityStatusReportRow;
use App\Model\DocumentMasterListRow;
use App\Model\ProfileAssignmentRow;
use App\Model\ProfileDuty;
use App\Model\ProfileDutySection;
use App\Model\ReadAcknowledgementStatus;
use App\Repository\AcademicYearRepository;
use App\Repository\DocumentRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\FindingRepository;
use App\Repository\ImprovementActionRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\ActivityComplianceReportBuilder;
use App\Service\ActivityDeadlineChecker;
use App\Service\ActivityStatusReportBuilder;
use App\Service\DocumentMasterListBuilder;
use App\Service\DocumentReviewSchedule;
use App\Service\Form\FormDataExplorer;
use App\Service\IndicatorBoardBuilder;
use App\Service\PdfRenderer;
use App\Service\ProfileAssignmentRowBuilder;
use App\Service\ProfileDutyReportBuilder;
use App\Service\ReadAcknowledgementService;
use App\Service\XlsxExporter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Informes": reports on the quality system as a whole, each available as a PDF (with the
 * centre's letterhead template, see PdfRenderer) or an Excel sheet:
 *
 * - the document master list (DocumentMasterListBuilder);
 * - documents whose review is overdue or coming up (DocumentMasterListBuilder::reviewsDue());
 * - how every activity stands this academic year (ActivityStatusReportBuilder);
 * - who has read the documents that require it (ReadAcknowledgementService);
 * - every profile/subprofile and the teachers assigned to it (ProfileAssignmentRowBuilder);
 * - the nonconformity log, each year's improvement plan and its indicators board ("Mejora continua").
 *
 * For the centre's admins, quality managers and internal auditors (EducationalCentreVoter::REPORTS),
 * who can already see every document.
 */
#[Route('/centro/{centreId}/informes')]
class ReportsController extends AbstractController
{
    private const string FORMATS = 'pdf|xlsx';

    public function __construct(
        private readonly EducationalCentreRepository $centres,
        private readonly DocumentMasterListBuilder $masterList,
        private readonly ActivityStatusReportBuilder $activityStatus,
        private readonly ActivityComplianceReportBuilder $compliance,
        private readonly ReadAcknowledgementService $readAcknowledgements,
        private readonly ProfileAssignmentRowBuilder $assignmentRowBuilder,
        private readonly DocumentRepository $documents,
        private readonly FindingRepository $findingRepository,
        private readonly ImprovementActionRepository $actionRepository,
        private readonly AcademicYearRepository $academicYears,
        private readonly IndicatorBoardBuilder $indicatorBoard,
        private readonly PdfRenderer $pdf,
        private readonly XlsxExporter $xlsx,
        private readonly FormDataExplorer $formData,
        private readonly ProfileDutyReportBuilder $profileDuties,
        private readonly TranslatorInterface $translator,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('', name: 'app_reports_index')]
    public function index(string $centreId): Response
    {
        $centre     = $this->requireCentre($centreId);
        $rows       = $this->masterList->build($centre);
        $reviewsDue = $this->masterList->reviewsDue($centre, $rows);

        return $this->render('reports/index.html.twig', [
            'centre'          => $centre,
            'documentCount'   => \count($rows),
            'reviewsDueCount' => \count($reviewsDue),
            'reviewsOverdue'  => \count(array_filter($reviewsDue, static fn (DocumentMasterListRow $r): bool => $r->reviewState === DocumentReviewSchedule::OVERDUE)),
            'activityCount'   => \count($this->activityStatus->build($centre)),
            'profileCount'    => \count($this->assignmentRowBuilder->buildAllRows($centre)),
            'readAckCount'    =>\count($this->documents->findRequiringReadAcknowledgementByCentre($centre)),
            'findingCounts'   => $this->findingRepository->countByStatus($centre),
            'planActions'     => $centre->getActiveAcademicYear() === null ? [] : $this->actionRepository->findPlan($centre, $centre->getActiveAcademicYear()),
            'indicatorGroups' => $centre->getActiveAcademicYear() === null ? [] : $this->indicatorBoard->board($centre, $centre->getActiveAcademicYear()),
            'reviewHorizon'   => DocumentMasterListBuilder::REVIEW_HORIZON_DAYS,
        ]);
    }

    #[Route('/listado-maestro.{_format}', name: 'app_reports_master_list', requirements: ['_format' => self::FORMATS])]
    public function masterList(string $centreId, string $_format): Response
    {
        $centre = $this->requireCentre($centreId);
        $rows   = $this->masterList->build($centre);

        return $_format === 'pdf'
            ? $this->pdfResponse('reports/pdf/master_list.html.twig', 'document_master_list', 'master_list', $centre, ['rows' => $rows])
            : $this->xlsx->createResponse($this->filename('master_list', 'xlsx'), $this->documentHeaders(), $this->documentCells($rows));
    }

    #[Route('/revisiones-de-documentos.{_format}', name: 'app_reports_document_reviews', requirements: ['_format' => self::FORMATS])]
    public function documentReviews(string $centreId, string $_format): Response
    {
        $centre = $this->requireCentre($centreId);
        $rows   = $this->masterList->reviewsDue($centre);

        return $_format === 'pdf'
            ? $this->pdfResponse('reports/pdf/document_reviews.html.twig', 'document_reviews', 'document_reviews', $centre, [
                'rows'    => $rows,
                'horizon' => DocumentMasterListBuilder::REVIEW_HORIZON_DAYS,
            ])
            : $this->xlsx->createResponse($this->filename('document_reviews', 'xlsx'), $this->documentHeaders(), $this->documentCells($rows));
    }

    #[Route('/estado-de-actividades.{_format}', name: 'app_reports_activity_status', requirements: ['_format' => self::FORMATS])]
    public function activityStatus(string $centreId, string $_format): Response
    {
        $centre = $this->requireCentre($centreId);
        $rows   = $this->activityStatus->build($centre);

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/activity_status.html.twig', 'activity_status', 'activity_status', $centre, ['rows' => $rows]);
        }

        $headers = array_map(fn (string $key): string => $this->t('activity_status.col.' . $key), ['category', 'activity', 'opens', 'deadline', 'kind', 'expected', 'delivered', 'done', 'in_review', 'rejected', 'overdue', 'percent']);

        return $this->xlsx->createResponse($this->filename('activity_status', 'xlsx'), $headers, array_map(
            fn (ActivityStatusReportRow $r): array => [
                $r->categoryPath,
                $r->title,
                $r->startsAt->format('d/m/Y'),
                $r->deadline->format('d/m/Y'),
                $this->t($r->withSubmissions ? 'activity_status.kind.submissions' : 'activity_status.kind.manual'),
                $r->expected,
                $r->delivered,
                $r->done,
                $r->inReview,
                $r->rejected,
                $r->overdue,
                $r->donePercentage(),
            ],
            $rows,
        ));
    }

    /**
     * How each activity went in a chosen academic year, against another one if asked
     * (ActivityComplianceReportBuilder) — on screen, with the same figures as PDF and Excel.
     */
    #[Route('/cumplimiento-de-actividades', name: 'app_reports_compliance')]
    public function compliance(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$cycle, $compare, $available] = $this->complianceCycles($centre, $request);

        return $this->render('reports/compliance.html.twig', [
            'centre'    => $centre,
            'cycle'     => $cycle,
            'compare'   => $compare,
            'available' => $available,
            'labels'    => array_combine($available, array_map(ActivityDeadlineChecker::academicYearLabel(...), $available)),
            'rows'      => $this->compliance->build($centre, $cycle, $compare),
        ]);
    }

    #[Route('/cumplimiento-de-actividades.{_format}', name: 'app_reports_compliance_export', requirements: ['_format' => self::FORMATS])]
    public function complianceExport(string $centreId, string $_format, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$cycle, $compare] = $this->complianceCycles($centre, $request);
        $rows = $this->compliance->build($centre, $cycle, $compare);

        if ($_format === 'pdf') {
            // Printed on the activity-status letterhead: the PDF templates are configured per report type.
            return $this->pdfResponse('reports/pdf/activity_compliance.html.twig', 'activity_status', 'compliance', $centre, [
                'rows'         => $rows,
                'compare'      => $compare,
                'cycleLabel'   => ActivityDeadlineChecker::academicYearLabel($cycle),
                'compareLabel' => $compare === null ? '' : ActivityDeadlineChecker::academicYearLabel($compare),
            ]);
        }

        $headers = [$this->t('compliance.col.category'), $this->t('compliance.col.activity'), $this->t('compliance.col.kind'), $this->t('compliance.col.expected'), $this->t('compliance.col.done'), $this->t('compliance.col.percent'), $this->t('compliance.col.on_time')];
        if ($compare !== null) {
            array_push($headers, $this->t('compliance.col.compare_percent') . ' ' . ActivityDeadlineChecker::academicYearLabel($compare), $this->t('compliance.col.delta'));
        }

        return $this->xlsx->createResponse($this->filename('compliance', 'xlsx'), $headers, array_map(
            fn (ActivityComplianceRow $r): array => array_merge([
                $r->categoryPath,
                $r->title,
                $this->t($r->withSubmissions ? 'activity_status.kind.submissions' : 'activity_status.kind.manual'),
                $r->current->expected,
                $r->current->done,
                $r->current->percentage(),
                $r->current->onTimePercentage(),
            ], $compare === null ? [] : [$r->previous?->percentage(), $r->delta()]),
            $rows,
        ));
    }

    /**
     * The chosen year and the one to compare it with, from ?curso= and ?comparar=: the current one
     * and the next older one that has something by default, "0" for no comparison.
     *
     * @return array{0: int, 1: ?int, 2: list<int>} year, comparison year, every year there is data for
     */
    private function complianceCycles(EducationalCentre $centre, Request $request): array
    {
        $available = $this->compliance->availableCycles($centre);
        $asked     = $request->query->getInt('curso');
        $cycle     = \in_array($asked, $available, true) ? $asked : $this->compliance->currentCycle($centre);

        if ($request->query->has('comparar')) {
            $compareAsked = $request->query->getInt('comparar');
            $compare      = $compareAsked !== $cycle && \in_array($compareAsked, $available, true) ? $compareAsked : null;
        } else {
            $older   = array_values(array_filter($available, static fn (int $y): bool => $y < $cycle));
            $compare = $older[0] ?? null;
        }

        return [$cycle, $compare, $available];
    }

    /**
     * Who has read, and who hasn't, the version in force of every document that requires it
     * (ReadAcknowledgementService), in tree order.
     */
    #[Route('/acuses-de-lectura.{_format}', name: 'app_reports_read_acknowledgements', requirements: ['_format' => self::FORMATS])]
    public function readAcknowledgements(string $centreId, string $_format): Response
    {
        $centre   = $this->requireCentre($centreId);
        $statuses = array_values($this->readAcknowledgements->statusOf($this->documents->findRequiringReadAcknowledgementByCentre($centre)));

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/read_acknowledgements.html.twig', 'read_acknowledgements', 'read_acknowledgements', $centre, [
                'statuses' => $statuses,
                'paths'    => array_map(fn (ReadAcknowledgementStatus $s): string => $this->sectionPath($s->document), $statuses),
            ]);
        }

        $headers = array_map(fn (string $key): string => $this->t('read_acknowledgements.col.' . $key), ['section', 'folder', 'document', 'version', 'read', 'total', 'percent', 'pending']);

        return $this->xlsx->createResponse($this->filename('read_acknowledgements', 'xlsx'), $headers, array_map(
            fn (ReadAcknowledgementStatus $s): array => [
                $this->sectionPath($s->document),
                $s->document->getFolder()->getName(),
                $s->document->getName(),
                $s->document->getActiveRevision()?->getVersion(),
                $s->readCount(),
                $s->total(),
                $s->total() > 0 ? (int) round(100 * $s->readCount() / $s->total()) : 100,
                implode('; ', array_map(static fn (Teacher $t): string => $t->getName()->getLastName() . ', ' . $t->getName()->getFirstName(), $s->pending)),
            ],
            $statuses,
        ));
    }

    /**
     * Every profile and subprofile of the centre with the teachers assigned to it
     * (ProfileAssignmentRowBuilder, the same rows as Responsabilidades > Quién hace qué).
     */
    #[Route('/perfiles-asignados.{_format}', name: 'app_reports_profile_assignments', requirements: ['_format' => self::FORMATS])]
    public function profileAssignments(string $centreId, string $_format): Response
    {
        $centre = $this->requireCentre($centreId);
        $rows   = $this->profileAssignmentRows($centre);

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/profile_assignments.html.twig', 'profile_assignments', 'profile_assignments', $centre, ['rows' => $rows]);
        }

        $headers = array_map(fn (string $key): string => $this->t('profile_assignments.col.' . $key), ['profile', 'subprofile', 'status', 'count', 'teachers']);

        return $this->xlsx->createResponse($this->filename('profile_assignments', 'xlsx'), $headers, array_map(
            fn (ProfileAssignmentRow $r): array => [
                $r->profile->getName(),
                $r->listItem?->getName(),
                $this->t($r->active ? 'profile_assignments.status.active' : 'profile_assignments.status.inactive'),
                \count($r->teachers),
                implode('; ', array_map(static fn (Teacher $t): string => $t->getName()->getLastName() . ', ' . $t->getName()->getFirstName(), $r->teachers)),
            ],
            $rows,
        ));
    }

    /**
     * Profiles and subprofiles alphabetically by profile, then by subprofile (teachers are already
     * sorted by last name, then first name, by the builder).
     *
     * @return list<ProfileAssignmentRow>
     */
    private function profileAssignmentRows(EducationalCentre $centre): array
    {
        $rows = $this->assignmentRowBuilder->buildAllRows($centre);
        usort($rows, static fn (ProfileAssignmentRow $a, ProfileAssignmentRow $b): int => [mb_strtolower($a->profile->getName()), mb_strtolower($a->listItem?->getName() ?? '')]
            <=> [mb_strtolower($b->profile->getName()), mb_strtolower($b->listItem?->getName() ?? '')]);

        return $rows;
    }

    /**
     * What each profile has to do during the academic year (ProfileDutyReportBuilder), for the ones picked: ?perfiles[]= (keys of the
     * picker), or ?todos=1; ?personas=1 says who has each. On screen, with the same as PDF and Excel.
     */
    #[Route('/responsabilidades-por-perfil', name: 'app_reports_profile_duties')]
    public function profileDuties(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$keys, $people] = self::profileDutiesChoice($request);
        $sections = $this->profileDutySections($centre, $keys);

        return $this->render('reports/profile_duties.html.twig', [
            'centre'   => $centre,
            'picker'   => $this->assignmentRowBuilder->buildActiveRowsForPicker($centre),
            'keys'     => $keys ?? [],
            'all'      => $keys === null,
            'people'   => $people,
            'sections' => $sections,
            'course'   => $this->profileDuties->courseName($centre),
        ]);
    }

    #[Route('/responsabilidades-por-perfil.{_format}', name: 'app_reports_profile_duties_export', requirements: ['_format' => self::FORMATS])]
    public function profileDutiesExport(string $centreId, string $_format, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$keys, $people] = self::profileDutiesChoice($request);
        $sections = $this->profileDutySections($centre, $keys);
        if ($sections === []) {
            // Nothing picked (or nothing of this centre): back to where it is picked.
            return $this->redirectToRoute('app_reports_profile_duties', ['centreId' => $centreId]);
        }
        $course = $this->profileDuties->courseName($centre);

        if ($_format === 'pdf') {
            // Printed on the letterhead of the other report of profiles: the templates are configured per report type.
            return $this->pdfResponse('reports/pdf/profile_duties.html.twig', 'profile_assignments', 'profile_duties', $centre, ['sections' => $sections, 'people' => $people, 'course' => $course]);
        }

        $headers = array_map(fn (string $key): string => $this->t('profile_duties.col.' . $key), ['course', 'profile', 'subprofile', 'month', 'kind', 'what', 'detail', 'when', 'place', ...($people ? ['people'] : [])]);

        return $this->xlsx->createResponse($this->filename('profile_duties', 'xlsx'), $headers, $this->profileDutyCells($sections, $people, $course));
    }

    /** @return array{0: list<string>|null, 1: bool} the picked keys (null for all) and whether to say who has each profile */
    private static function profileDutiesChoice(Request $request): array
    {
        $keys = array_values(array_filter($request->query->all('perfiles'), \is_string(...)));

        return [$request->query->getBoolean('todos') ? null : $keys, $request->query->getBoolean('personas')];
    }

    /**
     * @param list<string>|null $keys
     *
     * @return list<ProfileDutySection> empty when nothing (of the centre) is picked
     */
    private function profileDutySections(EducationalCentre $centre, ?array $keys): array
    {
        $rows = $this->profileDuties->rowsFor($centre, $keys);

        return $rows === [] ? [] : $this->profileDuties->build($centre, $rows);
    }

    /**
     * @param list<ProfileDutySection> $sections
     *
     * @return \Generator<list<string|null>>
     */
    private function profileDutyCells(array $sections, bool $people, string $course): \Generator
    {
        foreach ($sections as $section) {
            $row    = $section->row;
            $who    = $people ? [$row === null ? null : ($row->teachers === [] ? $this->t('profile_duties.nobody') : implode('; ', array_map(static fn (Teacher $t): string => $t->getName()->getLastName() . ', ' . $t->getName()->getFirstName(), $row->teachers)))] : [];
            $whose  = [$course, $row === null ? $this->t('profile_duties.everybody') : $row->profile->getName(), $row?->listItem?->getName()];
            $cells  = fn (ProfileDuty $duty, string $month): array => [...$whose, $month, $this->t('profile_duties.kind.' . $duty->kind), $duty->title, $duty->detail, $duty->when(), $duty->place, ...$who];
            foreach ($section->months as $month => $duties) {
                foreach ($duties as $duty) {
                    yield $cells($duty, $section->titles[$month]);
                }
            }
            foreach ($section->allYear as $duty) {
                yield $cells($duty, $this->t('profile_duties.all_year'));
            }
            if ($section->isEmpty()) {
                yield [...$whose, null, null, $this->t('profile_duties.none'), null, null, null, ...$who];
            }
        }
    }

    /**
     * Every finding of the centre but the discarded ones, most recent first: kind, process,
     * status, dates, actions and effectiveness — the nonconformity log an audit asks for.
     */
    #[Route('/no-conformidades.{_format}', name: 'app_reports_findings', requirements: ['_format' => self::FORMATS])]
    public function findings(string $centreId, string $_format): Response
    {
        $centre   = $this->requireCentre($centreId);
        $findings = array_values(array_filter(
            $this->findingRepository->createFilteredQuery($centre)->getResult(),
            static fn (Finding $f): bool => $f->getStatus() !== FindingStatus::Discarded,
        ));

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/findings.html.twig', 'findings', 'findings', $centre, ['findings' => $findings]);
        }

        $headers = array_map(fn (string $key): string => $this->t('findings.col.' . $key), ['code', 'title', 'kind', 'section', 'origin', 'status', 'reported', 'actions', 'closed', 'effective']);

        return $this->xlsx->createResponse($this->filename('findings', 'xlsx'), $headers, array_map(
            fn (Finding $f): array => [
                $f->getCode(),
                $f->getTitle(),
                $f->getKind() === null ? null : $this->translator->trans('kind.' . $f->getKind()->value, [], 'quality')
                    . ($f->getSeverity() === null ? '' : ' · ' . $this->translator->trans('severity.' . $f->getSeverity()->value, [], 'quality')),
                $f->getSection()?->getName(),
                $this->translator->trans('origin.' . $f->getOrigin()->value, [], 'quality'),
                $this->translator->trans('status.' . $f->getStatus()->value, [], 'quality'),
                $f->getReportedAt()->format('d/m/Y'),
                ($f->getActions()->count() - $f->countPendingActions()) . '/' . $f->getActions()->count(),
                $f->getClosedAt()?->format('d/m/Y'),
                match ($f->isEffective()) {
                    true    => $this->t('findings.effective.yes'),
                    false   => $this->t('findings.effective.no'),
                    default => null,
                },
            ],
            $findings,
        ));
    }

    /**
     * An academic year's improvement plan — the active one, or ?curso= — soonest due first: its
     * preventive and improvement actions with their goal, process, responsible, due date, status
     * and what was done.
     */
    #[Route('/plan-de-mejora.{_format}', name: 'app_reports_improvement_plan', requirements: ['_format' => self::FORMATS])]
    public function improvementPlan(string $centreId, string $_format, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        $yearId = $request->query->getString('curso');
        $year   = $yearId !== '' ? $this->academicYears->findByCentreAndId($centre, $yearId) : $centre->getActiveAcademicYear();
        if ($year === null) {
            throw $this->createNotFoundException();
        }
        $actions = $this->actionRepository->findPlan($centre, $year);
        $today   = $this->clock->now();

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/improvement_plan.html.twig', 'improvement_plan', 'improvement_plan', $centre, [
                'actions' => $actions,
                'year'    => $year,
                'today'   => $today,
            ]);
        }

        $headers = array_map(fn (string $key): string => $this->t('improvement_plan.col.' . $key), ['code', 'type', 'action', 'goal', 'section', 'responsible', 'due', 'status', 'done', 'result']);

        return $this->xlsx->createResponse($this->filename('improvement_plan', 'xlsx'), $headers, array_map(
            fn (ImprovementAction $a): array => [
                $a->getCode(),
                $this->translator->trans('action_type.' . $a->getType()->value, [], 'quality'),
                $a->getDescription(),
                $a->getGoal(),
                $a->getSection()?->getName(),
                $a->getResponsibleTeacher() !== null
                    ? $a->getResponsibleTeacher()->getName()->getFirstName() . ' ' . $a->getResponsibleTeacher()->getName()->getLastName()
                    : $a->getResponsibleProfile()?->getName(),
                $a->getDueDate()?->format('d/m/Y'),
                $this->translator->trans($a->isOverdue($today) ? 'action_status.overdue' : 'action_status.' . $a->getStatus()->value, [], 'quality'),
                $a->getDoneAt()?->format('d/m/Y'),
                $a->getResult(),
            ],
            $actions,
        ));
    }

    /**
     * The indicators board of an academic year — the active one, or ?curso= — by process: each
     * indicator's target, its value for every period and how it stands, and last year's value.
     * The Excel has a row per indicator and period, to work with the data.
     */
    #[Route('/indicadores.{_format}', name: 'app_reports_indicators', requirements: ['_format' => self::FORMATS])]
    public function indicators(string $centreId, string $_format, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        $yearId = $request->query->getString('curso');
        $year   = $yearId !== '' ? $this->academicYears->findByCentreAndId($centre, $yearId) : $centre->getActiveAcademicYear();
        if ($year === null) {
            throw $this->createNotFoundException();
        }
        $groups = $this->indicatorBoard->board($centre, $year);

        if ($_format === 'pdf') {
            return $this->pdfResponse('reports/pdf/indicators.html.twig', 'indicators', 'indicators', $centre, ['groups' => $groups, 'year' => $year]);
        }

        $headers = array_map(fn (string $key): string => $this->t('indicators.col.' . $key), ['process', 'indicator', 'unit', 'target', 'threshold', 'period', 'value', 'status', 'recorded']);
        $rows    = [];
        foreach ($groups as $process => $indicatorRows) {
            foreach ($indicatorRows as $row) {
                foreach ($row->cells as $cell) {
                    $status = $cell->status();
                    $rows[] = [
                        $process,
                        $row->indicator->getName(),
                        $row->indicator->getUnit(),
                        $row->target?->getTarget(),
                        $row->target?->getAlertThreshold(),
                        $cell->period->getName(),
                        $cell->measurement?->getValue(),
                        $status === null ? null : $this->translator->trans('indicator.status.' . $status->value, [], 'quality'),
                        $cell->measurement?->getRecordedAt()->format('d/m/Y'),
                    ];
                }
            }
        }

        return $this->xlsx->createResponse($this->filename('indicators', 'xlsx'), $headers, $rows);
    }

    /**
     * The data explorer: the values of the documents filled in online for an activity and a cycle, as flat rows to look at and
     * export (CSV, Excel). Only approved deliveries count, as in the indicators.
     */
    #[Route('/datos-de-modelos', name: 'app_reports_form_data')]
    public function formData(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$activity, $cycle, $activities, $available] = $this->formDataChoice($centre, $request);

        return $this->render('reports/form_data.html.twig', [
            'centre'     => $centre,
            'activities' => $activities,
            'activity'   => $activity,
            'cycle'      => $cycle,
            'available'  => $available,
            'labels'     => array_combine($available, array_map(ActivityDeadlineChecker::academicYearLabel(...), $available)),
            'columns'    => FormDataExplorer::COLUMNS,
            'rows'       => $activity === null ? [] : $this->formData->rows($activity, $cycle),
        ]);
    }

    #[Route('/datos-de-modelos.{_format}', name: 'app_reports_form_data_export', requirements: ['_format' => 'csv|xlsx'])]
    public function formDataExport(string $centreId, string $_format, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);
        [$activity, $cycle] = $this->formDataChoice($centre, $request);
        if ($activity === null) {
            throw $this->createNotFoundException();
        }

        $headers = array_map(fn (string $c): string => $this->t('form_data.col.' . $c), FormDataExplorer::COLUMNS);
        $rows    = array_map(static fn (array $r): array => array_values($r), $this->formData->rows($activity, $cycle));

        if ($_format === 'xlsx') {
            return $this->xlsx->createResponse($this->filename('form_data', 'xlsx'), $headers, $rows);
        }

        $response = new StreamedResponse(static function () use ($headers, $rows): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF"); // so Excel opens the accents right
            fputcsv($out, $headers, ';', escape: '');
            foreach ($rows as $row) {
                // A text starting with = + - @ would be read as a formula by a spreadsheet.
                fputcsv($out, array_map(static fn (mixed $v): string => preg_match('/^[=+\-@]/', (string) $v) === 1 && !is_numeric($v) ? "'" . $v : (string) $v, $row), ';', escape: '');
            }
            fclose($out);
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $this->filename('form_data', 'csv') . '"');

        return $response;
    }

    /** @return array{0: ?\App\Entity\Activity, 1: int, 2: list<\App\Entity\Activity>, 3: list<int>} the activity asked for (the first by default), the cycle, the choices */
    private function formDataChoice(EducationalCentre $centre, Request $request): array
    {
        $activities = $this->formData->activities($centre);
        $available  = $this->compliance->availableCycles($centre);
        $askedId    = $request->query->getString('actividad');
        $activity   = $activities[0] ?? null;
        foreach ($activities as $candidate) {
            if ($candidate->getId()->toRfc4122() === $askedId) {
                $activity = $candidate;
            }
        }
        $asked = $request->query->getInt('curso');
        $cycle = \in_array($asked, $available, true) ? $asked : $this->compliance->currentCycle($centre);

        return [$activity, $cycle, $activities, $available];
    }

    /** "8. Operación › 8.1 Planificación" for the document's section and its ancestors. */
    private function sectionPath(Document $document): string
    {
        $names = [];
        for ($section = $document->getFolder()->getDocumentSection(); $section !== null; $section = $section->getParent()) {
            array_unshift($names, $section->getName());
        }

        return implode(' › ', $names);
    }

    /**
     * @param 'document_master_list'|'document_reviews'|'activity_status'|'read_acknowledgements'|'profile_assignments'|'findings'|'improvement_plan'|'indicators' $reportType
     * @param array<string, mixed>                                                                $context
     */
    private function pdfResponse(string $template, string $reportType, string $key, EducationalCentre $centre, array $context): Response
    {
        return $this->pdf->render(
            $template,
            $context + ['centre' => $centre, 'reviewSoonDays' => DocumentReviewSchedule::SOON_DAYS],
            $this->t($key . '.title'),
            $this->filename($key, 'pdf'),
            inline: true,
            orientation: 'L',
            centre: $centre,
            reportType: $reportType,
        );
    }

    /** @return list<string> */
    private function documentHeaders(): array
    {
        return array_map(fn (string $key): string => $this->t('master_list.col.' . $key), ['section', 'folder', 'document', 'version', 'version_date', 'status', 'uploaded_by', 'responsibles', 'next_review']);
    }

    /**
     * @param list<DocumentMasterListRow> $rows
     *
     * @return list<list<string|int|null>>
     */
    private function documentCells(array $rows): array
    {
        return array_map(
            fn (DocumentMasterListRow $r): array => [
                $r->sectionPath,
                $r->folderName,
                $r->documentName,
                $r->version,
                $r->versionDate?->format('d/m/Y'),
                $this->t('master_list.status.' . $r->status),
                $r->uploadedBy,
                $r->responsibles,
                $r->nextReviewAt?->format('d/m/Y'),
            ],
            $rows,
        );
    }

    /** ASCII only: the Content-Disposition fallback name can't carry accents. */
    private function filename(string $key, string $extension): string
    {
        return $this->t($key . '.filename') . '-' . $this->clock->now()->format('Y-m-d') . '.' . $extension;
    }

    private function t(string $key): string
    {
        return $this->translator->trans($key, [], 'reports');
    }

    private function requireCentre(string $centreId): EducationalCentre
    {
        $centre = $this->centres->findById($centreId);
        if ($centre === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(EducationalCentreVoter::REPORTS, $centre);

        return $centre;
    }
}
