<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\FormSubmission;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\FormSubmissionRepository;
use App\Service\ActivityDeadlineChecker;
use App\Service\Form\FormDefinition;
use App\Service\Form\FormDeliveredData;
use App\Service\Form\FormDeliveredRows;
use App\Service\Form\FormModelService;
use App\Service\Form\FormSubmissionService;
use App\Tests\Integration\ControllerTestCase;

/**
 * A table with a row per delivery of another activity (fase 1): the department's report reads the reviews of its subjects — only
 * those of its department —, with their state, the values of the named fields its columns read and what the head writes in its own
 * column; what a browser sends for the cells read is ignored, and «Actualizar» reads them again.
 */
final class FormDeliveredRowsTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private SpecificProfile $head;
    private ListItem $informatica;
    private ListItem $matematicas;
    private ListItem $lengua;
    private ListItem $programacion;
    private ListItem $bases;
    private ListItem $algebra;
    private Activity $reviews;
    private Activity $report;
    private Teacher $claudia;
    private Teacher $pablo;
    private Teacher $admin;

    /** @var array<string, string> */
    private array $keys = [];

    /** @var array<int, string> the keys of the rows of the timing table, by position */
    private array $rowKeys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $section      = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Sección');
        $models       = (new Folder())->setDocumentSection($section)->setName('Modelos');
        $reviewFolder = (new Folder())->setDocumentSection($section)->setName('Revisiones');
        $reportFolder = (new Folder())->setDocumentSection($section)->setName('Informes');

        $departamento      = (new ListItem())->setEducationalCentre($this->centre)->setName('Departamento');
        $this->informatica = (new ListItem())->setEducationalCentre($this->centre)->setName('Informática')->setParent($departamento);
        $this->matematicas = (new ListItem())->setEducationalCentre($this->centre)->setName('Matemáticas')->setParent($departamento);
        $this->lengua      = (new ListItem())->setEducationalCentre($this->centre)->setName('Lengua')->setParent($departamento);
        $subjects          = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $this->head        = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Jefe/a de Departamento')->setListItem($departamento);

        $this->programacion = (new ListItem())->setEducationalCentre($this->centre)->setName('Programación')->setParent($subjects)->setPosition(0);
        $this->programacion->setAssociation($this->head, $this->informatica);
        $this->bases = (new ListItem())->setEducationalCentre($this->centre)->setName('Bases de datos')->setParent($subjects)->setPosition(1);
        $this->bases->setAssociation($this->head, $this->informatica);
        $this->algebra = (new ListItem())->setEducationalCentre($this->centre)->setName('Álgebra')->setParent($subjects)->setPosition(2);
        $this->algebra->setAssociation($this->head, $this->matematicas);

        $reviewFolder->addUploadProfile($this->head);
        $reportFolder->addUploadProfile($this->head);
        $category      = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Categoría');
        $this->reviews = (new Activity())->setCategory($category)->setTitle('Revisión trimestral PD')->setStart(1, 9)->setEnd(30, 6)->setFolder($reviewFolder)->setListItem($subjects);
        $this->report  = (new Activity())->setCategory($category)->setTitle('Informe de evaluación')->setStart(1, 9)->setEnd(30, 6)->setFolder($reportFolder);

        $this->claudia = (new Teacher(new PersonName('Claudia', 'Núñez')))->setUsername('claudia');
        $this->pablo   = (new Teacher(new PersonName('Pablo', 'Sánchez')))->setUsername('pablo');
        $this->admin   = (new Teacher(new PersonName('Ada', 'Admin')))->setUsername('admin')->setAdmin(true);

        $this->persist(
            $this->centre, $section, $models, $reviewFolder, $reportFolder, $departamento, $this->informatica, $this->matematicas, $this->lengua,
            $subjects, $this->head, $this->programacion, $this->bases, $this->algebra, $category, $this->reviews, $this->report,
            $this->claudia, $this->pablo, $this->admin,
            new SpecificProfileAssignment($this->head, $this->informatica, $this->claudia),
            new SpecificProfileAssignment($this->head, $this->matematicas, $this->pablo),
        );
        // The course the heads are in: a profile row only counts with somebody of the active course in it.
        $year = (new \App\Entity\AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre)->addTeacher($this->claudia)->addTeacher($this->pablo);
        $this->persist($year);
        $this->centre->setActiveAcademicYear($year);
        $this->flush();

        $service = self::getContainer()->get(FormModelService::class);
        $this->keys = [
            'hours' => FormDefinition::newKey(), 'done' => FormDefinition::newKey(), 'notes' => FormDefinition::newKey(),
            'table' => FormDefinition::newKey(), 'colHours' => FormDefinition::newKey(), 'colDone' => FormDefinition::newKey(), 'colOwn' => FormDefinition::newKey(),
            // The timing table of the reviews (piece 3: its rows are read by another document).
            'timing' => FormDefinition::newKey(), 'timingUnit' => FormDefinition::newKey(), 'timingHours' => FormDefinition::newKey(),
            'rows' => FormDefinition::newKey(), 'rowUnit' => FormDefinition::newKey(), 'rowHours' => FormDefinition::newKey(), 'rowOwn' => FormDefinition::newKey(),
        ];
        $source = $service->create($models, 'Revisión trimestral PD', 'REV');
        $service->saveDraft($source, ['version' => 1, 'sections' => [['key' => FormDefinition::newKey(), 'title' => 'Datos', 'blocks' => [
            ['key' => $this->keys['hours'], 'type' => 'field', 'fieldType' => 'number', 'name' => 'horas_previstas', 'label' => 'Horas previstas'],
            ['key' => $this->keys['done'], 'type' => 'field', 'fieldType' => 'number', 'name' => 'horas_impartidas', 'label' => 'Horas impartidas'],
            ['key' => $this->keys['notes'], 'type' => 'field', 'fieldType' => 'long', 'name' => 'observaciones', 'label' => 'Observaciones'],
            ['key' => $this->keys['timing'], 'type' => 'table', 'mode' => 'free', 'name' => 'temporalizacion', 'label' => 'Temporalización', 'columns' => [
                ['key' => $this->keys['timingUnit'], 'name' => 'unidad', 'label' => 'Unidad', 'fieldType' => 'short'],
                ['key' => $this->keys['timingHours'], 'name' => 'horas', 'label' => 'Horas', 'fieldType' => 'number'],
            ]],
        ]]]], $source->getDraftVersion(), $this->admin);
        $service->sendToReview($source, $this->admin, null);

        $target = $service->create($models, 'Informe de evaluación', 'INF');
        $service->saveDraft($target, ['version' => 1, 'sections' => [['key' => FormDefinition::newKey(), 'title' => 'Resultados', 'blocks' => [
            ['key' => $this->keys['table'], 'type' => 'table', 'mode' => 'delivered', 'label' => 'Resultados de las materias', 'sourceModel' => $source->getId()->toRfc4122(), 'sourceScope' => 'own', 'columns' => [
                ['key' => $this->keys['colHours'], 'label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas', 'total' => 'sum'],
                ['key' => $this->keys['colDone'], 'label' => 'Impartidas', 'fieldType' => 'number', 'sourceField' => 'horas_impartidas'],
                ['key' => $this->keys['colOwn'], 'label' => 'Valoración', 'fieldType' => 'long', 'required' => true],
            ]],
        ]]]], $target->getDraftVersion(), $this->admin);
        $service->sendToReview($target, $this->admin, null);

        $this->reviews->setFormModel($source);
        $this->report->setFormModel($target);
        $this->report->setDeliverySource($this->keys['table'], $this->reviews);
        $this->flush();
        $this->clear();
    }

    /**
     * Forgets the entities, and what the services remember of them (the centre's tree and profile rows, kept per request): with the
     * old instances there, a profile would not be the same object as the one just loaded.
     */
    private function clear(): void
    {
        $this->em->clear();
        self::getContainer()->get(\App\Service\ProfileAssignmentRowBuilder::class)->reset();
        self::getContainer()->get(\App\Repository\ListItemRepository::class)->reset();
        self::getContainer()->get(\App\Service\ActivitySubmissionSlotBuilder::class)->reset();
    }

    private function slotKey(ListItem $subprofile, ?ListItem $leaf = null): string
    {
        return implode(':', [$this->head->getId()->toRfc4122(), $subprofile->getId()->toRfc4122(), $leaf?->getId()->toRfc4122() ?? '', '']);
    }

    private function fresh(Activity $activity): Activity
    {
        $found = $this->em->getRepository(Activity::class)->find($activity->getId());
        self::assertNotNull($found);

        return $found;
    }

    /** Fills the review of a subject (as Claudia, the head of Informática) and delivers it unless $draftOnly. */
    private function review(ListItem $subprofile, ListItem $subject, int $hours, bool $draftOnly = false): void
    {
        $service    = self::getContainer()->get(FormSubmissionService::class);
        $teacher    = $this->em->getRepository(Teacher::class)->find($subprofile === $this->informatica ? $this->claudia->getId() : $this->pablo->getId());
        $slot       = $service->slotFor($this->fresh($this->reviews), $this->slotKey($subprofile, $subject));
        $sl = self::getContainer()->get(\App\Service\ActivitySubmissionSlotBuilder::class)->buildSlots($this->fresh($this->reviews));
        self::assertNotNull($slot);
        self::assertNotNull($teacher);
        $submission = $service->open($this->fresh($this->reviews), $slot);
        $service->save($submission, ['fields' => [$this->keys['hours'] => $hours, $this->keys['done'] => $hours - 2, $this->keys['notes'] => '<p>Bien</p>']], $submission->getDraftVersion(), $teacher);
        if (!$draftOnly) {
            $service->deliver($submission, $slot, $teacher);
        }
        $this->clear();
    }

    /**
     * Both activities split by «Evaluación» (associated with «Materia»): the reviews one per subject and evaluation, the report one per
     * department and evaluation (the subjects gathered). Programación has the 1ª, the 2ª and Final 1; Bases de datos and Álgebra, the 1ª
     * and the 2ª.
     *
     * @return array<string, ListItem> the evaluations by name
     */
    private function byEvaluation(): array
    {
        $centre = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        self::assertNotNull($centre);
        $evals  = (new ListItem())->setEducationalCentre($centre)->setName('Evaluación');
        $values = [];
        foreach (['1ª', '2ª', 'Final 1'] as $i => $name) {
            $values[$name] = (new ListItem())->setEducationalCentre($centre)->setName($name)->setParent($evals)->setPosition($i);
        }
        $this->persist($evals, ...array_values($values));

        $find = fn (ListItem $i): ListItem => $this->em->getRepository(ListItem::class)->find($i->getId()) ?? throw new \LogicException();
        $find($this->programacion)->getRoot()->addLinkedList($evals);
        foreach (['1ª', '2ª', 'Final 1'] as $name) {
            $find($this->programacion)->addLink($values[$name]);
        }
        foreach ([$this->bases, $this->algebra] as $subject) {
            $find($subject)->addLink($values['1ª'])->addLink($values['2ª']);
        }
        $this->fresh($this->reviews)->setDimensions([$evals], 0);
        $this->fresh($this->report)->setListItem($find($this->programacion)->getRoot())->setSplitByElement(false)->setDimensions([$evals], 0);
        $this->flush();
        $this->clear();

        return $values;
    }

    /** Fills (and delivers, unless $draftOnly) the review of $subject in $evaluation; returns the submission. */
    private function reviewIn(ListItem $subprofile, ListItem $subject, ListItem $evaluation, int $hours, bool $draftOnly = false): FormSubmission
    {
        $service = self::getContainer()->get(FormSubmissionService::class);
        $teacher = $this->em->getRepository(Teacher::class)->find($subprofile === $this->informatica ? $this->claudia->getId() : $this->pablo->getId());
        $slot    = $service->slotFor($this->fresh($this->reviews), $this->slotKey($subprofile, $subject) . ':' . $evaluation->getId()->toRfc4122());
        self::assertNotNull($slot, 'the review of ' . $subject->getName() . ' in the ' . $evaluation->getName());
        self::assertNotNull($teacher);
        $submission = $service->open($this->fresh($this->reviews), $slot);
        if ($hours > 0) {
            $service->save($submission, ['fields' => [$this->keys['hours'] => $hours, $this->keys['done'] => $hours - 2]], $submission->getDraftVersion(), $teacher);
        }
        if (!$draftOnly) {
            $service->deliver($submission, $slot, $teacher);
        }
        $this->clear();

        return $submission;
    }

    public function testTheReportOfAnEvaluationReadsOnlyTheReviewsOfThatEvaluationOfItsDepartment(): void
    {
        $values = $this->byEvaluation();
        $this->reviewIn($this->informatica, $this->programacion, $values['1ª'], 30);
        $this->reviewIn($this->informatica, $this->programacion, $values['2ª'], 25);
        $this->reviewIn($this->matematicas, $this->algebra, $values['1ª'], 40);

        $report = $this->fresh($this->report);
        $definition = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($report->getFormModel())->getDefinition();
        $cycle      = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $read       = fn (ListItem $subprofile, ListItem $evaluation): array => self::getContainer()->get(FormDeliveredRows::class)
            ->read($definition, $report, $cycle, $this->slotKey($subprofile) . ':' . $evaluation->getId()->toRfc4122())[$this->keys['table']];

        $first = $read($this->informatica, $values['1ª']);
        self::assertSame(['Programación', 'Bases de datos'], array_column($first['sources']['rows'], 'label'), 'its subjects in the 1ª, named without «· 1ª»');
        self::assertSame(['delivered', 'none'], array_column($first['sources']['rows'], 'status'));
        self::assertSame(['1ª'], $first['sources']['within']);
        self::assertSame([$values['1ª']->getId()->toRfc4122()], array_values($first['sources']['match']));
        self::assertSame(30, array_values($first['values'])[0][$this->keys['colHours']] ?? null, 'the 1ª\'s figures, not the 2ª\'s');

        self::assertSame(['Programación'], array_column($read($this->informatica, $values['Final 1'])['sources']['rows'], 'label'), 'only Programación has Final 1');

        $none = $read($this->matematicas, $values['Final 1']);
        self::assertSame([], $none['sources']['rows'], 'no subject of Matemáticas in Final 1: nothing, not every delivery');
        self::assertFalse($none['sources']['assumedAll']);
        $kept = FormDeliveredData::clean([$this->keys['table'] => $first['sources']]);
        self::assertSame(['1ª'], $kept[$this->keys['table']]['within'] ?? null, 'saving keeps what the header says');
    }

    public function testTheDraftOfAnEvaluationStartsFromWhatWasDeliveredInTheSubjectsPreviousOne(): void
    {
        $values = $this->byEvaluation();
        $this->reviewIn($this->informatica, $this->programacion, $values['1ª'], 30);

        $second = $this->reviewIn($this->informatica, $this->programacion, $values['2ª'], 0, true);
        $found  = $this->em->getRepository(FormSubmission::class)->find($second->getId());
        self::assertNotNull($found);
        self::assertSame('previous_value', $found->getPrefilledFrom()['kind'] ?? null);
        self::assertSame('1ª', $found->getPrefilledFrom()['label'] ?? null);
        self::assertSame(30, $found->getDraftData()['fields'][$this->keys['hours']] ?? null);

        // Final 1 starts from the last one delivered before it: the 1ª (the 2ª is only a draft).
        $final = $this->reviewIn($this->informatica, $this->programacion, $values['Final 1'], 0, true);
        $found = $this->em->getRepository(FormSubmission::class)->find($final->getId());
        self::assertSame('1ª', $found?->getPrefilledFrom()['label'] ?? null);

        // Without the box, as before: nothing to copy from (no earlier year, no activity to copy from).
        $reviews = $this->fresh($this->reviews)->setFormPrefillPrevious(false);
        $this->flush();
        $this->clear();
        $bases = $this->reviewIn($this->informatica, $this->bases, $values['2ª'], 0, true);
        self::assertNull($this->em->getRepository(FormSubmission::class)->find($bases->getId())?->getPrefilledFrom());
        unset($reviews);
    }

    /** @return array<string, array{sources: array<string, mixed>, values: array<string, array<string, mixed>>, columns: list<string>}> */
    private function read(ListItem $subprofile): array
    {
        $report     = $this->fresh($this->report);
        $definition = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($report->getFormModel())->getDefinition();
        $cycle      = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);

        return self::getContainer()->get(FormDeliveredRows::class)->read($definition, $report, $cycle, $this->slotKey($subprofile));
    }

    /**
     * The block of a table of the report that reads the rows of the timing table of the reviews: one row per unit of each subject,
     * the delivery (the subject) as the origin of each.
     *
     * @return array<string, mixed>
     */
    private function timingDefinition(): array
    {
        $report = $this->fresh($this->report);
        $report->setDeliverySource($this->keys['rows'], $this->fresh($this->reviews));
        $this->flush();

        return ['sections' => [['blocks' => [[
            'key' => $this->keys['rows'], 'type' => 'table', 'mode' => 'delivered', 'sourceTable' => 'temporalizacion', 'sourceScope' => 'own', 'rows' => [],
            'columns' => [
                ['key' => $this->keys['rowUnit'], 'fieldType' => 'short', 'sourceField' => 'unidad'],
                ['key' => $this->keys['rowHours'], 'fieldType' => 'number', 'sourceField' => 'horas'],
                ['key' => $this->keys['rowOwn'], 'fieldType' => 'long'],
            ],
        ]], 'children' => []]]];
    }

    /** @param list<array{string, int}> $units */
    private function reviewWithTiming(ListItem $subprofile, ListItem $subject, array $units): void
    {
        $service    = self::getContainer()->get(FormSubmissionService::class);
        $teacher    = $this->em->getRepository(Teacher::class)->find($subprofile === $this->informatica ? $this->claudia->getId() : $this->pablo->getId());
        $slot       = $service->slotFor($this->fresh($this->reviews), $this->slotKey($subprofile, $subject));
        self::assertNotNull($slot);
        self::assertNotNull($teacher);
        $rows = [];
        foreach ($units as $at => [$unit, $hours]) {
            // The key of a row is its own for good (the browser makes one for each row it adds): the same unit, the same key.
            $rows[] = ['_key' => $this->rowKeys[$at] ??= FormDefinition::newKey(), $this->keys['timingUnit'] => $unit, $this->keys['timingHours'] => $hours];
        }
        $submission = $service->open($this->fresh($this->reviews), $slot);
        if (!$submission->hasDraft()) {
            $service->startCorrection($submission);
        }
        $service->save($submission, ['fields' => [$this->keys['hours'] => 10], 'tables' => [$this->keys['timing'] => $rows]], $submission->getDraftVersion(), $teacher);
        $service->deliver($submission, $slot, $teacher);
        $this->clear();
    }

    public function testATableOfTheSourceGivesARowPerRowOfEachDeliveryWithItsOriginAndKeepsWhatIsTypedInItsOwnColumns(): void
    {
        $this->reviewWithTiming($this->informatica, $this->programacion, [['Unidad 1', 12], ['Unidad 2', 8]]);
        $this->review($this->informatica, $this->bases, 20, draftOnly: true);
        $definition = $this->timingDefinition();
        $report     = $this->fresh($this->report);
        $cycle      = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $rowsService = self::getContainer()->get(FormDeliveredRows::class);

        $readings = $rowsService->read($definition, $report, $cycle, $this->slotKey($this->informatica));
        $reading  = $readings[$this->keys['rows']];
        $rows     = $reading['sources']['rows'];

        // Programación: its two units; Bases de datos: nothing delivered, one empty row so it still shows.
        self::assertSame(['Programación', 'Programación', 'Bases de datos'], array_column($rows, 'label'));
        self::assertSame([$this->rowKeys[0], $this->rowKeys[1], ''], array_column($rows, 'source'));
        self::assertSame(['delivered', 'delivered', 'draft'], array_column($rows, 'status'));
        self::assertSame([$this->keys['rowUnit'] => 'Unidad 1', $this->keys['rowHours'] => 12], $reading['values'][$rows[0]['key']]);
        self::assertSame([$this->keys['rowUnit'] => 'Unidad 2', $this->keys['rowHours'] => 8], $reading['values'][$rows[1]['key']]);
        self::assertArrayNotHasKey($rows[2]['key'], $reading['values']);
        self::assertSame(FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion) . '|' . $this->rowKeys[0]), $rows[0]['key']);

        // What the head typed in their own column stays with its row when it is read again; the cells read come back from the origin.
        $data = FormDeliveredData::inject([], $readings);
        $data['tables'][$this->keys['rows']][1][$this->keys['rowOwn']] = 'Más tiempo';
        $again = FormDeliveredData::inject($data, $rowsService->read($definition, $report, $cycle, $this->slotKey($this->informatica)));
        self::assertSame('Más tiempo', $again['tables'][$this->keys['rows']][1][$this->keys['rowOwn']]);
        self::assertSame(0, FormDeliveredData::changes($data, $again, $readings)['count']);

        // A row more in the origin is one change; the delivery counts once for «hay datos más recientes».
        $this->reviewWithTiming($this->informatica, $this->programacion, [['Unidad 1', 12], ['Unidad 2', 8], ['Unidad 3', 6]]);
        $report  = $this->fresh($this->report);
        $newer   = $rowsService->read($this->timingDefinition(), $report, $cycle, $this->slotKey($this->informatica));
        self::assertSame(1, FormDeliveredData::changes($again, FormDeliveredData::inject($again, $newer), $newer)['count']);
    }

    public function testTheModelSaysWhenTheTableOfTheSourceOrItsColumnsAreGone(): void
    {
        $definition = $this->timingDefinition();
        $service    = self::getContainer()->get(FormModelService::class);
        $centre     = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        $target     = $this->fresh($this->report)->getFormModel();
        $block      = $definition['sections'][0]['blocks'][0];
        $block['sourceModel'] = $this->fresh($this->reviews)->getFormModel()?->getId()->toRfc4122();

        // (Only the problems of the table of deliveries: the sample has no titles or labels.)
        $codes = fn (array $block): array => array_values(array_filter(
            array_column($service->problems(['sections' => [['blocks' => [$block], 'children' => []]]], $centre, $target), 'code'),
            static fn (string $c): bool => str_starts_with($c, 'delivered'),
        ));

        self::assertSame([], $codes($block));
        self::assertSame(['delivered_table_gone'], $codes(['sourceTable' => 'otra'] + $block));
        $block['columns'][1]['sourceField'] = 'minutos';
        self::assertSame(['delivered_field_gone'], $codes($block));
    }

    public function testTheHeadSeesTheDeliveriesOfTheSubjectsOfTheirDepartmentWithTheirStateAndValues(): void
    {
        $this->review($this->informatica, $this->programacion, 30);
        $this->review($this->informatica, $this->bases, 20, draftOnly: true);
        $this->review($this->matematicas, $this->algebra, 40);

        $reading = $this->read($this->informatica)[$this->keys['table']];
        $rows    = $reading['sources']['rows'];

        self::assertSame('Revisión trimestral PD', $reading['sources']['title']);
        self::assertFalse($reading['sources']['assumedAll']);
        self::assertSame(['Programación', 'Bases de datos'], array_column($rows, 'label'), 'not Álgebra: another department');
        self::assertSame(['delivered', 'draft'], array_column($rows, 'status'));
        self::assertSame(['approved', null], array_column($rows, 'approval'));
        self::assertSame(FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion)), $rows[0]['key']);
        self::assertSame([$rows[0]['key'] => [$this->keys['colHours'] => 30, $this->keys['colDone'] => 28]], $reading['values'], 'only what was delivered');
    }

    public function testASubjectSharedByTwoDepartmentsShowsEachHeadTheirOwnDelivery(): void
    {
        $algebra = $this->em->getRepository(ListItem::class)->find($this->algebra->getId());
        $algebra->addProfileAssociation($this->em->getRepository(SpecificProfile::class)->find($this->head->getId()), $this->em->getRepository(ListItem::class)->find($this->informatica->getId()));
        $this->flush();
        $this->clear();
        $this->review($this->matematicas, $this->algebra, 40);

        $rows = $this->read($this->informatica)[$this->keys['table']]['sources']['rows'];
        self::assertSame(['Programación', 'Bases de datos', 'Álgebra'], array_column($rows, 'label'), 'Álgebra once: the one asked of Informática');
        self::assertSame($this->slotKey($this->informatica, $this->algebra), $rows[2]['slot']);
        self::assertSame('none', $rows[2]['status'], 'what Matemáticas delivered is Matemáticas\' row, not this one');
    }

    public function testAllTheDeliveriesOrAllOfThemWhenTheHeadHasNoSubjectOrNoActivityIsChosen(): void
    {
        $this->review($this->matematicas, $this->algebra, 40);

        $reading = $this->read($this->lengua)[$this->keys['table']];
        self::assertTrue($reading['sources']['assumedAll'], 'Lengua has no subject: it sees them all, and is told so');
        self::assertCount(3, $reading['sources']['rows']);

        $report = $this->fresh($this->report);
        $report->setDeliverySource($this->keys['table'], null);
        $this->flush();
        $this->clear();
        $none = $this->read($this->informatica)[$this->keys['table']];
        self::assertNull($none['sources']['activity']);
        self::assertSame([], $none['sources']['rows']);

        // A source in the trash counts as none chosen.
        $report  = $this->fresh($this->report);
        $reviews = $this->fresh($this->reviews);
        $report->setDeliverySource($this->keys['table'], $reviews);
        $reviews->moveToTrash(new \DateTimeImmutable(), $this->em->getRepository(Teacher::class)->find($this->admin->getId()));
        $this->flush();
        $this->clear();
        self::assertNull($this->read($this->informatica)[$this->keys['table']]['sources']['activity']);
    }

    public function testTheModelSaysWhatItsTablesOfDeliveriesCannotRead(): void
    {
        $service    = self::getContainer()->get(FormModelService::class);
        $normalizer = self::getContainer()->get(\App\Service\Form\FormDefinitionNormalizer::class);
        $centre     = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        $source     = $this->fresh($this->reviews)->getFormModel();
        $target     = $this->fresh($this->report)->getFormModel();
        $table      = static fn (array $extra): array => ['type' => 'table', 'mode' => 'delivered', 'label' => 'Resultados'] + $extra;
        $codes      = static fn (array $blocks, ?\App\Entity\FormModel $model = null): array => array_column($service->problems($normalizer->normalize(['sections' => [['title' => 'S', 'blocks' => $blocks], ['title' => 'R', 'repeat' => ['mode' => 'manual', 'min' => 0, 'max' => 3], 'blocks' => [$table(['sourceModel' => $source->getId()->toRfc4122(), 'columns' => [['label' => 'H', 'fieldType' => 'number', 'sourceField' => 'horas_previstas']]])]]]]), $centre, $model), 'code');

        self::assertSame(['delivered_without_model', 'delivered_in_repeat'], $codes([$table(['columns' => []])]));
        self::assertSame(['delivered_model_gone', 'delivered_in_repeat'], $codes([$table(['sourceModel' => FormDefinition::newKey()])]));
        self::assertContains('delivered_without_columns', $codes([$table(['sourceModel' => $source->getId()->toRfc4122(), 'columns' => [['label' => 'Propia', 'fieldType' => 'short']]])]));
        self::assertContains('delivered_field_gone', $codes([$table(['sourceModel' => $source->getId()->toRfc4122(), 'columns' => [
            ['label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas'],
            ['label' => 'Ya no', 'fieldType' => 'number', 'sourceField' => 'no_existe'],
        ]])]));
        self::assertSame(['delivered_in_repeat'], $codes([$table(['sourceModel' => $source->getId()->toRfc4122(), 'columns' => [['label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas']]])]));
        self::assertContains('delivered_field_gone', $codes([$table(['sourceModel' => $source->getId()->toRfc4122(), 'columns' => [['label' => 'Previstas', 'fieldType' => 'short', 'sourceField' => 'horas_previstas']]])]), 'a number shown as text is not the type it gets');

        // The reviews' model reading the report's deliveries: the report already reads the reviews'.
        self::assertContains('delivered_cycle', $codes([$table(['sourceModel' => $target->getId()->toRfc4122(), 'columns' => [['label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas']]])], $source));
    }

    public function testColumnsPinnedToEvaluationsGiveOneRowPerSubjectAndAColumnPerEvaluation(): void
    {
        $values = $this->byEvaluation();
        // The final report: one per department, without evaluations (it compares them).
        $this->fresh($this->report)->setListItem(null)->setDimensions([]);
        $this->flush();
        $this->clear();
        $this->reviewIn($this->informatica, $this->programacion, $values['1ª'], 30);
        $this->reviewIn($this->informatica, $this->programacion, $values['2ª'], 25);
        $this->reviewIn($this->informatica, $this->bases, $values['1ª'], 20);

        $report     = $this->fresh($this->report);
        $definition = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($report->getFormModel())->getDefinition();
        foreach ($definition['sections'][0]['blocks'][0]['columns'] as $c => $column) {
            $pin = ['colHours' => '1ª', 'colDone' => '2ª'][array_search($column['key'], $this->keys, true)] ?? null;
            if ($pin !== null) {
                $definition['sections'][0]['blocks'][0]['columns'][$c]['sourceValue'] = $values[$pin]->getId()->toRfc4122();
            }
        }
        $normalizer = self::getContainer()->get(\App\Service\Form\FormDefinitionNormalizer::class);
        $definition = $normalizer->normalize($definition);
        self::assertSame([$this->keys['colHours'] => $values['1ª']->getId()->toRfc4122(), $this->keys['colDone'] => $values['2ª']->getId()->toRfc4122()], FormDeliveredRows::pinnedValues($definition['sections'][0]['blocks'][0]), 'the model keeps them');

        $cycle = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $read  = self::getContainer()->get(FormDeliveredRows::class)->read($definition, $report, $cycle, $this->slotKey($this->informatica))[$this->keys['table']];
        $rows  = array_column($read['sources']['rows'], null, 'label');

        self::assertSame(['Programación', 'Bases de datos'], array_keys($rows), 'one row per subject, not per subject and evaluation');
        self::assertSame('delivered', $rows['Programación']['status'], 'the 1ª and the 2ª delivered');
        self::assertSame('partial', $rows['Bases de datos']['status'], 'only the 1ª');
        self::assertSame('', $rows['Programación']['slot'], 'no single delivery: nothing to remind or open');
        self::assertCount(2, $rows['Programación']['revisions']);
        self::assertNull($rows['Bases de datos']['revisions'][$values['2ª']->getId()->toRfc4122()]);

        $prog = $read['values'][$rows['Programación']['key']];
        self::assertSame(30, $prog[$this->keys['colHours']], 'planned hours of the 1ª');
        self::assertSame(23, $prog[$this->keys['colDone']], 'hours taught in the 2ª');
        self::assertSame([$this->keys['colHours'] => 20], $read['values'][$rows['Bases de datos']['key']], 'Bases de datos has no 2ª yet');

        $kept = FormDeliveredData::clean([$this->keys['table'] => $read['sources']]);
        self::assertSame($rows['Programación']['revisions'], $kept[$this->keys['table']]['rows'][0]['revisions'] ?? null, 'saving keeps what each value read');

        // A report split by «Evaluación» too: the pinned list is spread across the columns, so its own evaluation narrows nothing.
        $evaluations = $this->em->getRepository(\App\Entity\ListItem::class)->find($values['1ª']->getId())?->getParent();
        self::assertNotNull($evaluations);
        $this->fresh($this->report)->setDimensions([$evaluations], 0);
        $this->flush();
        $this->clear();
        $report = $this->fresh($this->report);
        $split  = self::getContainer()->get(FormDeliveredRows::class)->read($definition, $report, $cycle, $this->slotKey($this->informatica) . ':' . $values['1ª']->getId()->toRfc4122())[$this->keys['table']];
        $byName = array_column($split['sources']['rows'], null, 'label');
        self::assertSame('delivered', $byName['Programación']['status'] ?? null, 'the 2ª is read too');
        self::assertSame(23, $split['values'][$byName['Programación']['key']][$this->keys['colDone']] ?? null);
        self::assertArrayNotHasKey('within', $split['sources'], 'the header does not say «solo las de «1ª»»');

        // A column of «each row» beside them is a problem of the model, and so are values of two lists.
        $problems = static fn (array $columns): array => array_column(self::getContainer()->get(FormModelService::class)->problems($normalizer->normalize(['sections' => [['title' => 'S', 'blocks' => [
            ['type' => 'table', 'mode' => 'delivered', 'label' => 'Final', 'sourceModel' => $report->getFormModel()?->getId()->toRfc4122(), 'columns' => $columns],
        ]]]]), $report->getCategory()->getEducationalCentre()), 'code');
        self::assertContains('delivered_values_mixed', $problems([
            ['label' => 'A', 'fieldType' => 'number', 'sourceField' => 'horas_previstas', 'sourceValue' => $values['1ª']->getId()->toRfc4122()],
            ['label' => 'B', 'fieldType' => 'number', 'sourceField' => 'horas_impartidas'],
        ]));
        self::assertContains('delivered_values_lists', $problems([
            ['label' => 'A', 'fieldType' => 'number', 'sourceField' => 'horas_previstas', 'sourceValue' => $values['1ª']->getId()->toRfc4122()],
            ['label' => 'B', 'fieldType' => 'number', 'sourceField' => 'horas_impartidas', 'sourceValue' => $this->informatica->getId()->toRfc4122()],
        ]));
    }

    public function testAColumnPinnedToAValueTravelsAsItsPath(): void
    {
        $values  = $this->byEvaluation();
        $service = self::getContainer()->get(FormModelService::class);
        $porter  = self::getContainer()->get(\App\Service\Form\FormModelPorter::class);
        $model   = $this->fresh($this->report)->getFormModel();
        self::assertNotNull($model);
        $draft = $model->getDraftDefinition();
        $draft['sections'][0]['blocks'][0]['columns'][0]['sourceValue'] = $values['2ª']->getId()->toRfc4122();
        $service->saveDraft($model, $draft, $model->getDraftVersion(), $this->em->getRepository(Teacher::class)->find($this->admin->getId()));

        $payload = json_decode(json_encode($porter->export($model), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Evaluación › 2ª', FormDeliveredData::tables($payload['definition'])[0]['columns'][0]['sourceValue']);

        $imported = $porter->import($payload, $model->getDocument()->getFolder(), 'Copia', null);
        self::assertSame($values['2ª']->getId()->toRfc4122(), FormDeliveredData::tables($imported['model']->getDraftDefinition())[0]['columns'][0]['sourceValue']);
        self::assertSame([], $imported['unlinked']);

        $payload['definition']['sections'][0]['blocks'][0]['columns'][0]['sourceValue'] = 'Trimestre › 1T';
        $elsewhere = $porter->import($payload, $this->em->getRepository(\App\Entity\Folder::class)->find($model->getDocument()->getFolder()->getId()), 'Otra', null);
        self::assertSame('', FormDeliveredData::tables($elsewhere['model']->getDraftDefinition())[0]['columns'][0]['sourceValue'], 'not in this centre: «each row»');
        self::assertSame(['Trimestre › 1T'], $elsewhere['unlinked']);
    }

    public function testTheSameElementScopeReadsOnlyTheDeliveryOfTheDocumentsOwnElement(): void
    {
        $this->review($this->informatica, $this->programacion, 30);
        $this->review($this->informatica, $this->bases, 20);

        $report     = $this->fresh($this->report);
        $definition = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($report->getFormModel())->getDefinition();
        foreach ($definition['sections'] as $s => $section) {
            foreach ($section['blocks'] as $b => $block) {
                if (($block['mode'] ?? '') === 'delivered') {
                    $definition['sections'][$s]['blocks'][$b]['sourceScope'] = 'same';
                }
            }
        }
        $cycle = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $rows  = self::getContainer()->get(FormDeliveredRows::class);

        $bases = $rows->read($definition, $report, $cycle, $this->slotKey($this->informatica, $this->bases))[$this->keys['table']];
        self::assertSame(['Bases de datos'], array_column($bases['sources']['rows'], 'label'), 'one row: the review of its own subject');
        self::assertSame(20, array_values($bases['values'])[0][$this->keys['colHours']] ?? null);
        self::assertFalse($bases['sources']['assumedAll']);

        $none = $rows->read($definition, $report, $cycle, $this->slotKey($this->informatica))[$this->keys['table']];
        self::assertSame([], $none['sources']['rows'], 'a document without an element: none, not every delivery');

        $normalizer = self::getContainer()->get(\App\Service\Form\FormDefinitionNormalizer::class);
        self::assertSame('same', FormDeliveredData::tables($normalizer->normalize($definition))[0]['sourceScope'], 'the model keeps it');
    }

    public function testRemindingARowNotDeliveredWritesToWhoeverOwesItOnceAnHour(): void
    {
        // Claudia, the head of Informática, owes the reviews of its subjects: she needs an address to be written to.
        // (Whether the e-mail goes out is NotificationMailer's, tested with «Recordar a pendientes»: here, who is reminded of what.)
        $this->em->getRepository(Teacher::class)->find($this->claudia->getId())?->setEmail('claudia@example.test');
        $this->flush();
        $this->review($this->informatica, $this->programacion, 30);
        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        self::assertStringContainsString('remindUrl', (string) $this->client->getResponse()->getContent());
        $this->clear();
        $token = $this->csrf($this->submission());
        $prog  = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion));
        $bases = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases));

        $this->post('/recordar-entrega', ['table' => $this->keys['table'], 'row' => $prog], $token);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'delivered: nothing to remind');

        $this->post('/recordar-entrega', ['table' => $this->keys['table'], 'row' => $bases], 'wrong');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->post('/recordar-entrega', ['table' => $this->keys['table'], 'row' => $bases], $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $reminders = $this->em->getRepository(\App\Entity\ActivityReminder::class)->findAll();
        self::assertCount(1, $reminders);
        self::assertSame('claudia', $reminders[0]->getRecipient()->getUsername(), 'who owes the review of Bases de datos');
        self::assertSame($this->reviews->getId()->toRfc4122(), $reminders[0]->getActivity()->getId()->toRfc4122(), 'the reminder of the review, not of the report');

        $this->post('/recordar-entrega', ['table' => $this->keys['table'], 'row' => $bases], $token);
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertSame('too_soon', json_decode((string) $this->client->getResponse()->getContent(), true)['error']);
    }

    public function testADeliveredReportSaysWhenTheDeliveriesItReadHaveNewerDataAndANewRevisionReadsThem(): void
    {
        $this->review($this->informatica, $this->programacion, 30);
        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        $this->clear();
        $submission = $this->submission();
        $token      = $this->csrf($submission);
        $prog       = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion));
        $this->post('/guardar', ['version' => 2, 'data' => ['tables' => [$this->keys['table'] => [['_key' => $prog, $this->keys['colOwn'] => 'Bien']]]]], $token);
        $this->client->request('POST', $this->url('/entregar'), ['_token' => $this->csrf($submission, 'deliver')]);
        $this->clear();
        self::assertNotNull($this->submission()->getDocument(), 'delivered');

        // Nothing newer: no warning.
        $this->client->request('GET', $this->url());
        self::assertSelectorNotExists('[data-testid="delivered-outdated"]');

        // A draft of Bases de datos is no newer data; a new revision of Programación is.
        $this->review($this->informatica, $this->bases, 20, true);
        $this->client->request('GET', $this->url());
        self::assertSelectorNotExists('[data-testid="delivered-outdated"]', 'a draft is not data');

        $service = self::getContainer()->get(FormSubmissionService::class);
        $reviews = $this->fresh($this->reviews);
        $slot    = $service->slotFor($reviews, $this->slotKey($this->informatica, $this->programacion));
        self::assertNotNull($slot);
        $review  = $service->open($reviews, $slot);
        $service->startCorrection($review);
        $this->clear();
        $this->review($this->informatica, $this->programacion, 26);

        $filled = self::getContainer()->get(\App\Repository\FormSubmissionRevisionRepository::class)->findLatestDeliveredByActivityCycle($this->fresh($this->report), $this->submission()->getCycleYear());
        self::assertSame(['count' => 1, 'titles' => [$this->fresh($this->reviews)->getTitle()]], self::getContainer()->get(FormDeliveredRows::class)->outdated(array_values($filled)[0]));

        $this->client->request('GET', $this->url());
        self::assertSelectorTextContains('[data-testid="delivered-outdated"]', 'Hay datos más recientes en 1 entrega de «' . $this->fresh($this->reviews)->getTitle() . '»');

        // «Crear una revisión nueva» opens a draft that already shows the new figure.
        $this->client->request('POST', $this->url('/corregir'), ['_token' => $this->csrf($this->submission(), 'correct')]);
        $this->client->request('GET', $this->url());
        $this->clear();
        self::assertSame(26, $this->submission()->getDraftData()['tables'][$this->keys['table']][0][$this->keys['colHours']] ?? null);
        self::assertSame('Bien', $this->submission()->getDraftData()['tables'][$this->keys['table']][0][$this->keys['colOwn']] ?? null);
    }

    public function testAnExportedModelReadsTheModelOfTheSameTitleWhereItIsImported(): void
    {
        $porter = self::getContainer()->get(\App\Service\Form\FormModelPorter::class);
        $source = $this->fresh($this->reviews)->getFormModel();
        $target = $this->fresh($this->report)->getFormModel();
        self::assertNotNull($source);
        self::assertNotNull($target);
        $title  = $source->getDocument()->getName();
        $tables = static fn (array $definition): array => FormDeliveredData::tables($definition);

        $payload = json_decode(json_encode($porter->export($target), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$title], array_column($tables($payload['definition']), 'sourceModel'), 'it travels as the title');

        $folder   = $target->getDocument()->getFolder();
        $imported = $porter->import($payload, $folder, 'Informe importado', null);
        self::assertSame([$source->getId()->toRfc4122()], array_column($tables($imported['model']->getDraftDefinition()), 'sourceModel'));
        self::assertSame([], $imported['unsourced']);

        $elsewhere = $payload;
        foreach ($elsewhere['definition']['sections'] as $s => $section) {
            foreach ($section['blocks'] as $b => $block) {
                if (($block['mode'] ?? '') === 'delivered') {
                    $elsewhere['definition']['sections'][$s]['blocks'][$b]['sourceModel'] = 'Un modelo que aquí no hay';
                }
            }
        }
        $imported = $porter->import($elsewhere, $this->em->getRepository(\App\Entity\Folder::class)->find($folder->getId()), 'Sin origen', null);
        self::assertSame([''], array_column($tables($imported['model']->getDraftDefinition()), 'sourceModel'));
        self::assertSame(array_column($tables($payload['definition']), 'label'), $imported['unsourced']);
    }

    public function testTheEditorAsksForTheNamedFieldsOfAModel(): void
    {
        $source = $this->fresh($this->reviews)->getFormModel();
        $admin  = $this->em->getRepository(Teacher::class)->find($this->admin->getId());
        $this->loginAs($admin, $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId()));
        $this->client->request('GET', '/modelos/' . $source->getId()->toRfc4122() . '/campos-con-nombre');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $fields = json_decode((string) $this->client->getResponse()->getContent(), true)['fields'];
        self::assertSame(['horas_previstas', 'horas_impartidas', 'observaciones'], array_column($fields, 'name'));
        self::assertSame(['number', 'number', 'long'], array_column($fields, 'columnType'));
        self::assertSame('Datos', $fields[0]['section']);

        $this->loginAs($this->em->getRepository(Teacher::class)->find($this->claudia->getId()), $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId()));
        $this->client->request('GET', '/modelos/' . $source->getId()->toRfc4122() . '/campos-con-nombre');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testReadingTenDeliveriesCostsWhatReadingTwoDoes(): void
    {
        $this->review($this->informatica, $this->programacion, 30);
        $this->review($this->informatica, $this->bases, 20);
        $few = $this->queriesOfReading();

        for ($i = 0; $i < 8; ++$i) {
            $subjects = $this->em->getRepository(ListItem::class)->find($this->programacion->getId())->getParent();
            $subject  = (new ListItem())->setEducationalCentre($subjects->getEducationalCentre())->setName('Módulo ' . $i)->setParent($subjects)->setPosition(10 + $i);
            $subject->setAssociation($this->em->getRepository(SpecificProfile::class)->find($this->head->getId()), $this->em->getRepository(ListItem::class)->find($this->informatica->getId()));
            $this->persist($subject);
            $this->clear();
            $this->review($this->informatica, $subject, 10 + $i);
        }
        $many = $this->queriesOfReading();

        self::assertSame(10, count($this->read($this->informatica)[$this->keys['table']]['sources']['rows']));
        self::assertSame($few[0], $many[0], "ten deliveries cost what two do:\n--- two\n" . implode("\n", $few[1]) . "\n--- ten\n" . implode("\n", $many[1]));
    }

    /** @return array{0: int, 1: list<string>} how many queries a reading makes (from a clean state, as a request would) and which */
    private function queriesOfReading(): array
    {
        $report     = $this->fresh($this->report);
        $definition = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($report->getFormModel())->getDefinition();
        $cycle      = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $holder     = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        self::getContainer()->get(FormDeliveredRows::class)->read($definition, $report, $cycle, $this->slotKey($this->informatica));
        $queries = array_map(static fn (array $q): string => substr((string) ($q['sql'] ?? ''), 0, 120), $holder->getData()['default'] ?? []);
        $this->clear();

        return [count($queries), $queries];
    }

    private function submission(): FormSubmission
    {
        $report = $this->fresh($this->report);
        $cycle  = self::getContainer()->get(ActivityDeadlineChecker::class)->currentCycleKey($report);
        $found  = self::getContainer()->get(FormSubmissionRepository::class)->findBySlot($report, $this->slotKey($this->informatica), $cycle);
        self::assertNotNull($found);

        return $found;
    }

    private function url(string $suffix = ''): string
    {
        return '/actividades/' . $this->report->getId()->toRfc4122() . '/formulario/' . $this->slotKey($this->informatica) . $suffix;
    }

    private function csrf(FormSubmission $submission, string $action = 'fill'): string
    {
        $requestStack = self::getContainer()->get('request_stack');
        $request      = $this->client->getRequest();
        $requestStack->push($request);
        try {
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken('form_' . $action . '_' . $submission->getId()->toRfc4122())->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }

    /** @param array<string, mixed> $body */
    private function post(string $suffix, array $body, string $token): void
    {
        $this->client->request('POST', $this->url($suffix), [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], json_encode($body, JSON_THROW_ON_ERROR));
    }

    public function testOpeningReadsTheDeliveriesTheBrowserCannotChangeThemAndActualizarReadsThemAgain(): void
    {
        $this->review($this->informatica, $this->programacion, 30);

        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->clear();
        $submission = $this->submission();
        $data       = $submission->getDraftData();
        $rowKey     = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion));
        self::assertSame(2, $submission->getDraftVersion(), 'opening stored what it read (the holder of the draft)');
        self::assertNull($submission->getUpdatedBy(), 'nobody\'s edit');
        self::assertSame(30, $data['tables'][$this->keys['table']][0][$this->keys['colHours']]);

        // Opening again with nothing new does not store anything.
        $this->client->request('GET', $this->url());
        $this->clear();
        self::assertSame(2, $this->submission()->getDraftVersion());

        // A save that says 999 hours and forges the sources: the hours stay, the valoración is kept.
        $token = $this->csrf($submission);
        $this->post('/guardar', ['version' => 2, 'data' => [
            'tables'  => [$this->keys['table'] => [['_key' => $rowKey, $this->keys['colHours'] => 999, $this->keys['colOwn'] => 'Buen trimestre']]],
            'sources' => [$this->keys['table'] => ['activity' => null, 'rows' => []]],
        ]], $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->clear();
        $saved = $this->submission()->getDraftData();
        self::assertSame(30, $saved['tables'][$this->keys['table']][0][$this->keys['colHours']]);
        self::assertSame('Buen trimestre', $saved['tables'][$this->keys['table']][0][$this->keys['colOwn']]);
        self::assertCount(2, $saved['sources'][$this->keys['table']]['rows']);

        // Another delivery comes in; «Actualizar» reads it, keeps the valoración and says what changed.
        $this->review($this->informatica, $this->bases, 20);
        $this->post('/actualizar-entregas', ['version' => 1], $token);
        self::assertSame(409, $this->client->getResponse()->getStatusCode(), 'a stale version');

        $this->post('/actualizar-entregas', ['version' => 3], 'wrong');
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->post('/actualizar-entregas', ['version' => 3], $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(4, $answer['version']);
        self::assertSame(1, $answer['changed']['count']);
        self::assertSame([['table' => $this->keys['table'], 'row' => FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases)), 'column' => $this->keys['colHours']], ['table' => $this->keys['table'], 'row' => FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases)), 'column' => $this->keys['colDone']]], $answer['changed']['cells']);
        self::assertSame('Buen trimestre', $answer['tables'][$this->keys['table']][0][$this->keys['colOwn']]);
        self::assertSame(['delivered', 'delivered'], array_column($answer['rows'][$this->keys['table']], 'status'));
        // The own column is required only of the delivered rows: both are now, and only Bases de datos lacks it.
        self::assertCount(1, array_filter($answer['problems'], static fn (array $p): bool => $p['code'] === 'required'));
    }

    public function testDeliveringReadsTheDeliveriesAgainAndStopsWhenTheyChanged(): void
    {
        $this->review($this->informatica, $this->programacion, 30);
        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        $this->clear();
        $submission = $this->submission();
        $token      = $this->csrf($submission);
        $prog       = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion));
        $bases      = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases));
        $this->post('/guardar', ['version' => 2, 'data' => ['tables' => [$this->keys['table'] => [['_key' => $prog, $this->keys['colOwn'] => 'Bien'], ['_key' => $bases, $this->keys['colOwn'] => 'Pendiente']]]]], $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());

        // Bases de datos is delivered while the head was writing: delivering does not deliver, it brings it in and says so.
        $this->review($this->informatica, $this->bases, 20);
        $deliver = $this->csrf($submission, 'deliver');
        $this->client->request('POST', $this->url('/entregar'), ['_token' => $deliver]);
        self::assertResponseRedirects($this->url());
        $this->clear();
        self::assertNull($this->submission()->getDocument(), 'nothing delivered');
        $draft = $this->submission()->getDraftData();
        self::assertSame(20, $draft['tables'][$this->keys['table']][1][$this->keys['colHours']] ?? null, 'the draft has what is new');
        self::assertSame('Pendiente', $draft['tables'][$this->keys['table']][1][$this->keys['colOwn']] ?? null, 'and keeps what was written');

        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="delivered-rows-changed"]', 'han cambiado (1 fila)');
        self::assertStringContainsString($bases, (string) $this->client->getCrawler()->filter('[data-controller~="form-fill"]')->attr('data-form-fill-config-value'), 'the cells to blink');
        $this->client->request('GET', $this->url());
        self::assertSelectorNotExists('[data-testid="delivered-rows-changed"]', 'said once');

        // Nothing new now: it is delivered, with what was read.
        $this->client->request('POST', $this->url('/entregar'), ['_token' => $deliver]);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/formulario/', (string) $this->client->getResponse()->headers->get('Location'));
        $this->clear();
        self::assertNotNull($this->submission()->getDocument());
    }

    /**
     * The report gets a section repeated by its table of deliveries, «only the sections» shown: one copy per delivery, titled with what
     * it read. Returns the keys of that section and of its text field.
     *
     * @return array{section: string, text: string}
     */
    private function reportWithSectionPerDelivery(): array
    {
        $service = self::getContainer()->get(FormModelService::class);
        $source  = $this->fresh($this->reviews)->getFormModel();
        self::assertNotNull($source);
        $keys   = ['section' => FormDefinition::newKey(), 'text' => FormDefinition::newKey()];
        $models = $this->em->getRepository(Folder::class)->findOneBy(['name' => 'Modelos']);
        $admin  = $this->em->getRepository(Teacher::class)->find($this->admin->getId());
        self::assertNotNull($models);
        self::assertNotNull($admin);
        $target = $service->create($models, 'Informe por materia', 'INM');
        $service->saveDraft($target, ['version' => 1, 'sections' => [
            ['key' => FormDefinition::newKey(), 'title' => 'Resultados', 'blocks' => [
                ['key' => $this->keys['table'], 'type' => 'table', 'mode' => 'delivered', 'label' => 'Resultados de las materias', 'sourceModel' => $source->getId()->toRfc4122(), 'sourceScope' => 'own', 'onlySections' => true, 'columns' => [
                    ['key' => $this->keys['colHours'], 'label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas'],
                ]],
            ]],
            ['key' => $keys['section'], 'title' => '{{Entrega|copy.label}}: {{horas|row:' . $this->keys['colHours'] . '}} horas', 'repeat' => ['mode' => 'table', 'table' => $this->keys['table']], 'blocks' => [
                ['key' => $keys['text'], 'type' => 'field', 'fieldType' => 'long', 'label' => 'Valoración'],
            ]],
        ]], $target->getDraftVersion(), $admin);
        $service->sendToReview($target, $admin, null);
        $this->fresh($this->report)->setFormModel($target);
        $this->flush();
        $this->clear();

        return $keys;
    }

    /**
     * Phase 4, piece 2: a section repeated by a table of deliveries has a copy per delivery (keyed by its row), titled with what was
     * read; the table that only stands for its sections is not printed. A delivery that leaves the table with something written in its
     * section is not taken away silently: opening, «Actualizar» and delivering hold the reading back and name it; confirmed, it goes.
     */
    public function testASectionPerDeliveryKeepsWhatIsWrittenUntilLosingItIsConfirmed(): void
    {
        $keys = $this->reportWithSectionPerDelivery();
        $this->review($this->informatica, $this->programacion, 30);
        $this->review($this->informatica, $this->bases, 20);
        $prog  = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->programacion));
        $bases = FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases));

        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        self::assertResponseIsSuccessful();
        $this->clear();
        $submission = $this->submission();
        $token      = $this->csrf($submission);
        $copies     = $submission->getDraftData()['copies'][$keys['section']] ?? [];
        self::assertSame([$prog, $bases], array_column($copies, '_source'), 'a copy per delivery, keyed by its row');

        $this->post('/guardar', ['version' => $submission->getDraftVersion(), 'data' => ['copies' => [$keys['section'] => [
            ['_key' => $prog, '_source' => $prog, 'fields' => [$keys['text'] => 'Se cumplió']],
            ['_key' => $bases, '_source' => $bases, 'fields' => [$keys['text'] => 'Revisar el temario']],
        ]]]], $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->clear();
        $version = $this->submission()->getDraftVersion();

        // Bases de datos goes to Matemáticas: its delivery leaves Claudia's table, and its section has something written.
        $basesItem = $this->em->getRepository(ListItem::class)->find($this->bases->getId());
        $maths     = $this->em->getRepository(ListItem::class)->find($this->matematicas->getId());
        $head      = $this->em->getRepository(SpecificProfile::class)->find($this->head->getId());
        self::assertNotNull($basesItem);
        self::assertNotNull($maths);
        self::assertNotNull($head);
        $basesItem->clearAssociations()->setAssociation($head, $maths);
        $this->flush();
        $this->clear();

        // Opening does not apply the reading, and the page names what would go.
        $this->client->request('GET', $this->url());
        $this->clear();
        self::assertSame($version, $this->submission()->getDraftVersion(), 'nothing stored');
        $config = (string) $this->client->getCrawler()->filter('[data-controller~="form-fill"]')->attr('data-form-fill-config-value');
        self::assertStringContainsString('"lost":["Bases de datos"]', $config);

        // «Actualizar» says the same and changes nothing.
        $this->post('/actualizar-entregas', ['version' => $version], $token);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['Bases de datos'], $answer['lost']);
        $this->clear();
        self::assertCount(2, $this->submission()->getDraftData()['copies'][$keys['section']]);

        // Delivering stops, says why, and does not touch the draft.
        $this->client->request('POST', $this->url('/entregar'), ['_token' => $this->csrf($this->submission(), 'deliver')]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="delivered-rows-changed"]', '«Bases de datos»');
        $this->clear();
        self::assertNull($this->submission()->getDocument());
        self::assertSame('<p>Revisar el temario</p>', $this->submission()->getDraftData()['copies'][$keys['section']][1]['fields'][$keys['text']] ?? null);

        // Confirmed: the section of Bases de datos goes; Programación's stays as it was.
        $this->post('/actualizar-entregas', ['version' => $this->submission()->getDraftVersion(), 'confirmLoss' => true], $token);
        self::assertSame([], json_decode((string) $this->client->getResponse()->getContent(), true)['lost']);
        $this->clear();
        $copies = $this->submission()->getDraftData()['copies'][$keys['section']];
        self::assertSame([$prog], array_column($copies, '_source'));
        self::assertSame('<p>Se cumplió</p>', $copies[0]['fields'][$keys['text']]);

        // Delivered: the section is printed with the hours it read, the table that only stands for it is not.
        $this->client->request('POST', $this->url('/entregar'), ['_token' => $this->csrf($this->submission(), 'deliver')]);
        $this->clear();
        $revision = $this->submission()->getDocument()?->getActiveRevision() ?? $this->submission()->getDocument()?->getRevisions()->last();
        self::assertInstanceOf(\App\Entity\DocumentRevision::class, $revision);
        $this->client->request('GET', '/formularios/revision/' . $revision->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Programación: 30 horas', $page, 'the delivery by its name and what it read');
        self::assertStringContainsString('Se cumplió', $page);
        self::assertStringNotContainsString('Resultados de las materias', $page, 'the table is not printed');
    }

    /** A section whose copies hold only what the application writes (nothing typed) goes without asking. */
    public function testASectionWithNothingWrittenGoesWithoutAsking(): void
    {
        $keys = $this->reportWithSectionPerDelivery();
        $this->review($this->informatica, $this->bases, 20);
        $this->loginAs($this->claudia, $this->centre);
        $this->client->request('GET', $this->url());
        $this->clear();
        $version = $this->submission()->getDraftVersion();

        $basesItem = $this->em->getRepository(ListItem::class)->find($this->bases->getId());
        $maths     = $this->em->getRepository(ListItem::class)->find($this->matematicas->getId());
        $head      = $this->em->getRepository(SpecificProfile::class)->find($this->head->getId());
        self::assertNotNull($basesItem);
        self::assertNotNull($maths);
        self::assertNotNull($head);
        $basesItem->clearAssociations()->setAssociation($head, $maths);
        $this->flush();
        $this->clear();

        $this->client->request('GET', $this->url());
        $this->clear();
        self::assertGreaterThan($version, $this->submission()->getDraftVersion(), 'the reading was applied');
        $sources = array_column($this->submission()->getDraftData()['copies'][$keys['section']] ?? [], '_source');
        self::assertNotContains(FormDeliveredData::rowKey($this->slotKey($this->informatica, $this->bases)), $sources);
    }

    public function testASectionRepeatedByATableOfDeliveriesInsideARepeatingSectionIsAModelProblem(): void
    {
        $source = $this->fresh($this->reviews)->getFormModel();
        self::assertNotNull($source);
        $table  = FormDefinition::newKey();
        $definition = ['version' => 1, 'sections' => [
            ['key' => FormDefinition::newKey(), 'title' => 'Resultados', 'blocks' => [
                ['key' => $table, 'type' => 'table', 'mode' => 'delivered', 'label' => 'Entregas', 'sourceModel' => $source->getId()->toRfc4122(), 'columns' => [
                    ['key' => FormDefinition::newKey(), 'label' => 'Previstas', 'fieldType' => 'number', 'sourceField' => 'horas_previstas'],
                ]],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Bloques', 'repeat' => ['mode' => 'manual', 'min' => 1, 'max' => 3], 'blocks' => [], 'children' => [
                ['key' => FormDefinition::newKey(), 'title' => 'Por materia', 'repeat' => ['mode' => 'table', 'table' => $table], 'blocks' => []],
            ]],
        ]];
        $problems = self::getContainer()->get(FormModelService::class)->problems($definition, $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId()) ?? $this->centre);
        self::assertContains('repeat_delivered_nested', array_column($problems, 'code'));
    }
}
