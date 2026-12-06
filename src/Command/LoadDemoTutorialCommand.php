<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\FormModel;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Model\ActivitySubmissionSlot;
use App\Repository\ActivityCategoryRepository;
use App\Repository\DocumentSectionRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileRepository;
use App\Repository\TeacherRepository;
use App\Service\ActivityDeadlineChecker;
use App\Service\ActivitySubmissionSlotBuilder;
use App\Service\Form\FormDefinition;
use App\Service\Form\FormModelService;
use App\Service\Form\FormSubmissionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Optional addition to `app:load-demo-data`, the fixtures of the manual's tutorial on models (docs/manual/19-tutorial-modelos.md). Run
 * after `app:load-demo-data` and `app:load-demo-evaluations` (it reuses the list «Evaluación» and its dates). It builds, in 8.1:
 *
 * - the list «Módulo y grupo» (module › group: Programación › 1º DAM and 1º DAW, Bases de Datos › 1º DAM and 1º DAW, Sistemas
 *   Informáticos › 1º DAM), the modules associated with the department of Informática and each group with its teacher, each
 *   with the evaluations of the FP modules;
 * - the model «Programación didáctica (FP)» (MD850201): data of the module, a table of the units with their hours (the timing), a
 *   total, a calculated field and a section repeated once per row of that table;
 * - «Revisión de la programación didáctica (FP)» (MD850206): a table of the deliveries of the programming of the SAME element, whose
 *   rows are the rows of its timing table, with the hours given in a column of its own, totals, percentages and an analysis;
 * - «Informe trimestral del departamento (FP)» (IN850403): a table of the reviews of the department's modules in that evaluation, a
 *   section per module and the assessment of the department;
 *
 * and an activity for each, with the starting state: the programming of Programación › 1º DAM and of Bases de Datos › 1º DAM
 * delivered, that of Programación › 1º DAW a draft, and the review of the 1ª of Programación › 1º DAM delivered.
 */
#[AsCommand(name: 'app:load-demo-tutorial', description: 'Crea los modelos y actividades del tutorial de modelos de documento (para las capturas del manual)')]
final class LoadDemoTutorialCommand extends Command
{
    private const CENTRE_CODE = '29700456';

    /** @var array<string, string> the keys of the programming's model: its table, the columns, the fields */
    private array $pd = [];

    /** @var array<string, string> the keys of the review's model */
    private array $review = [];

    /** @var array<string, string> the keys of the report's model */
    private array $report = [];

    /** @var array<string, string> the keys of the options of the choices, by name */
    private array $options = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly ListItemRepository $items,
        private readonly TeacherRepository $teachers,
        private readonly FormModelService $models,
        private readonly SpecificProfileRepository $profiles,
        private readonly DocumentSectionRepository $sections,
        private readonly ActivityCategoryRepository $categories,
        private readonly ActivitySubmissionSlotBuilder $slotBuilder,
        private readonly FormSubmissionService $submissions,
        private readonly ActivityDeadlineChecker $deadline,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $centre = $this->centres->findByCode(self::CENTRE_CODE);
        $author = $this->teachers->findByUsername('calidad');
        if ($centre === null || $author === null) {
            $io->error('Primero hay que cargar los datos de demostración (app:load-demo-data).');

            return Command::FAILURE;
        }

        foreach (['c1', 'c2', 'excesiva', 'suficiente', 'insuficiente', 'adecuado', 'no_adecuado'] as $name) {
            $this->options[$name] = FormDefinition::newKey();
        }
        $head = $studies = null;
        foreach ($this->profiles->findByCentre($centre) as $profile) {
            $head    = $profile->getName() === 'Jefe/a de Departamento' ? $profile : $head;
            $studies = $profile->getName() === 'Jefe/a de Estudios' ? $profile : $studies;
        }
        $roots = [];
        foreach ($this->items->findRootsByCentre($centre) as $root) {
            $roots[$root->getName()] = $root;
        }
        $section = null;
        foreach ($this->sections->findAllByCentre($centre) as $candidate) {
            $section = $candidate->getName() === '8.1 Planificación y control operacional' ? $candidate : $section;
        }
        $evals       = $roots['Evaluación'] ?? null;
        $departments = $roots['Departamento'] ?? null;
        if (!$head instanceof SpecificProfile || !$studies instanceof SpecificProfile || !$evals instanceof ListItem || !$departments instanceof ListItem || !$section instanceof DocumentSection) {
            $io->error('Faltan los perfiles «Jefe/a de Departamento» y «Jefe/a de Estudios», las listas «Evaluación» y «Departamento» o la sección 8.1 (¿se ha cargado `app:load-demo-data`?).');

            return Command::FAILURE;
        }
        $informatica = null;
        foreach ($this->items->findLeafDescendants($departments) as $leaf) {
            $informatica = $leaf->getName() === 'Informática' ? $leaf : $informatica;
        }
        if ($informatica === null) {
            $io->error('Falta el departamento «Informática».');

            return Command::FAILURE;
        }

        $list = $this->moduleList($centre, $evals, $head, $informatica);
        $this->em->flush();

        $category = null;
        foreach ($this->categories->findAllByCentre($centre) as $candidate) {
            $category = $candidate->getName() === 'Sobre programaciones didácticas' ? $candidate : $category;
        }
        $category ??= (new ActivityCategory())->setEducationalCentre($centre)->setName('Sobre programaciones didácticas');
        $this->em->persist($category);

        $now   = $this->clock->now();
        $range = static fn (\DateTimeImmutable $from, \DateTimeImmutable $to): array => [(int) $from->format('j'), (int) $from->format('n'), (int) $to->format('j'), (int) $to->format('n')];
        $dates = [
            '1ª'      => $range($now->modify('-60 days'), $now->modify('-10 days')),
            '2ª'      => $range($now->modify('-5 days'), $now->modify('+20 days')),
            'Final 1' => [1, 3, 20, 3],
            'Final 2' => [1, 6, 25, 6],
        ];

        $programming = $this->programmingActivity($category, $section, $head, $studies, $list, $author);
        $review      = $this->reviewActivity($centre, $category, $section, $head, $list, $evals, $programming, $dates, $author);
        $this->reportActivity($centre, $category, $section, $head, $list, $evals, $review, $dates, $author);
        $this->em->flush();

        $this->startingState($programming, $review);

        $io->success('Tutorial de modelos creado: lista «Módulo y grupo», «Programación didáctica (FP)» (Programación y Bases de Datos de 1º DAM entregadas, Programación de 1º DAW en borrador), «Revisión de la programación didáctica (FP)» (la 1ª entregada en Programación de 1º DAM) e «Informe trimestral del departamento (FP)».');

        return Command::SUCCESS;
    }

    /**
     * «Módulo y grupo»: the modules (associated with the department of Informática) and, under each, its groups with their teacher
     * and the evaluations of the FP modules (the list «Evaluación» is linked to the root).
     */
    private function moduleList(EducationalCentre $centre, ListItem $evals, SpecificProfile $head, ListItem $informatica): ListItem
    {
        $root = (new ListItem())->setEducationalCentre($centre)->setName('Módulo y grupo')->setPosition($this->items->nextRootPosition($centre));
        $this->em->persist($root);
        $root->addLinkedList($evals);

        $values = [];
        foreach ($this->items->findLeafDescendants($evals) as $value) {
            $values[$value->getName()] = $value;
        }
        $teachers = ['Programación' => 'n.bravo', 'Bases de Datos' => 'm.pardo', 'Sistemas Informáticos' => 'c.núñez'];
        $modules  = [
            'Programación'          => ['1º DAM', '1º DAW'],
            'Bases de Datos'        => ['1º DAM', '1º DAW'],
            'Sistemas Informáticos' => ['1º DAM'],
        ];
        $position = 0;
        foreach ($modules as $module => $groups) {
            $node = (new ListItem())->setEducationalCentre($centre)->setName($module)->setParent($root)->setPosition($position++);
            $node->setAssociation($head, $informatica);
            $this->em->persist($node);
            foreach ($groups as $at => $group) {
                $leaf = (new ListItem())->setEducationalCentre($centre)->setName($group)->setParent($node)->setPosition($at);
                $teacher = $this->teachers->findByUsername($teachers[$module]);
                if ($teacher instanceof Teacher) {
                    $leaf->addTeacher($teacher);
                }
                foreach (['1ª', '2ª', 'Final 1', 'Final 2'] as $name) {
                    if (isset($values[$name])) {
                        $leaf->addLink($values[$name]);
                    }
                }
                $this->em->persist($leaf);
            }
        }

        return $root;
    }

    /** One per module and group, filled in by its teacher, with the head of the department approving. */
    private function programmingActivity(ActivityCategory $category, DocumentSection $section, SpecificProfile $head, SpecificProfile $studies, ListItem $list, Teacher $author): Activity
    {
        $folder = (new Folder())->setDocumentSection($section)->setName('Programaciones didácticas de FP')->setGroupByProfile(true);
        $folder->addUploadProfile($head);
        $modelsFolder = (new Folder())->setDocumentSection($section)->setName('Modelos de la programación y su revisión');
        $this->em->persist($folder);
        $this->em->persist($modelsFolder);
        $this->em->flush();

        $model = $this->models->create($modelsFolder, 'Programación didáctica (FP)', 'MD850201');
        $k     = [];
        foreach (['module', 'cycle', 'course', 'hours', 'authors', 'outcomes', 'timing', 'cTrim', 'cNum', 'cUnit', 'cHours', 'tHours', 'free', 'method', 'assess', 'perUnit', 'ra', 'content', 'activities', 'tools'] as $name) {
            $k[$name] = FormDefinition::newKey();
        }
        $this->pd = $k;
        $this->models->saveDraft($model, ['version' => 1, 'sections' => [
            ['key' => FormDefinition::newKey(), 'title' => 'Datos del módulo', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['module'], 'type' => 'field', 'name' => 'modulo', 'fieldType' => 'short', 'label' => 'Módulo', 'required' => true],
                ['key' => $k['cycle'], 'type' => 'field', 'name' => 'ciclo', 'fieldType' => 'short', 'label' => 'Ciclo formativo', 'required' => true],
                ['key' => $k['course'], 'type' => 'field', 'name' => 'curso', 'fieldType' => 'choice', 'label' => 'Curso', 'required' => true, 'options' => [['key' => $this->options['c1'], 'label' => '1º'], ['key' => $this->options['c2'], 'label' => '2º']]],
                ['key' => $k['hours'], 'type' => 'field', 'name' => 'horas_totales', 'fieldType' => 'number', 'label' => 'Duración del módulo (horas)', 'required' => true, 'unit' => 'h', 'maxDecimals' => 0],
                ['key' => $k['authors'], 'type' => 'field', 'name' => 'autores', 'fieldType' => 'short', 'label' => 'Autores', 'required' => false],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Resultados de aprendizaje y criterios de evaluación', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['outcomes'], 'type' => 'field', 'name' => 'resultados', 'fieldType' => 'long', 'label' => 'Relación de resultados de aprendizaje y criterios de evaluación', 'required' => true, 'help' => 'Los del currículo oficial del módulo.'],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Organización, secuenciación y temporalización', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['timing'], 'type' => 'table', 'mode' => 'free', 'name' => 'temporalizacion', 'label' => 'Relación de unidades didácticas', 'minRows' => 1, 'help' => 'Una fila por unidad didáctica, en el orden en que se imparten.', 'columns' => [
                    ['key' => $k['cTrim'], 'name' => 'trimestre', 'label' => 'Trim.', 'fieldType' => 'number', 'maxDecimals' => 0],
                    ['key' => $k['cNum'], 'name' => 'numero', 'label' => 'Nº', 'fieldType' => 'number', 'maxDecimals' => 0],
                    ['key' => $k['cUnit'], 'name' => 'unidad', 'label' => 'Unidad didáctica', 'fieldType' => 'short'],
                    ['key' => $k['cHours'], 'name' => 'horas', 'label' => 'Horas', 'fieldType' => 'number', 'maxDecimals' => 0, 'total' => 'sum', 'totalName' => 'horas_previstas', 'totalKey' => $k['tHours']],
                ]],
                ['key' => $k['free'], 'type' => 'field', 'name' => 'horas_sin_asignar', 'fieldType' => 'calculated', 'label' => 'Horas del módulo sin asignar a ninguna unidad', 'formula' => '[f:' . $k['hours'] . '] - [f:' . $k['tHours'] . ']', 'decimals' => 0, 'unit' => 'h'],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Metodología y evaluación', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['method'], 'type' => 'field', 'name' => 'metodologia', 'fieldType' => 'long', 'label' => 'Estrategias metodológicas', 'required' => false],
                ['key' => $k['assess'], 'type' => 'field', 'name' => 'evaluacion', 'fieldType' => 'long', 'label' => 'Procedimientos e instrumentos de evaluación', 'required' => false],
            ]],
            ['key' => $k['perUnit'], 'title' => 'Unidad {{Nº|row:' . $k['cNum'] . '}}. {{Unidad|row:' . $k['cUnit'] . '}}', 'numbered' => false, 'help' => '', 'children' => [], 'repeat' => ['mode' => 'table', 'table' => $k['timing']], 'blocks' => [
                ['key' => $k['ra'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Resultados de aprendizaje y criterios que se trabajan', 'required' => false],
                ['key' => $k['content'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Contenidos', 'required' => false],
                ['key' => $k['activities'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Actividades de enseñanza-aprendizaje', 'required' => false],
                ['key' => $k['tools'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Instrumentos de evaluación', 'required' => false],
            ]],
        ], 'approval' => [
            ['key' => FormDefinition::newKey(), 'name' => 'Jefatura del departamento', 'profile' => $head->getId()->toRfc4122(), 'scope' => 'element'],
            ['key' => FormDefinition::newKey(), 'name' => 'Jefatura de estudios', 'profile' => $studies->getId()->toRfc4122(), 'scope' => 'any'],
        ]], $model->getDraftVersion(), $author);
        $this->models->sendToReview($model, $author, null);

        $activity = (new Activity())
            ->setCategory($category)
            ->setTitle('Programación didáctica (FP)')
            ->setDescription('Cada docente rellena la programación de su módulo en cada grupo, con la temporalización de sus unidades.')
            ->setStart(1, 9)
            ->setEnd(31, 10)
            ->setFolder($folder)
            ->setListItem($list)
            ->setFormModel($model)
            ->setTeachersDeliver(true);
        $this->em->persist($activity);

        return $activity;
    }

    /**
     * One per module and group and evaluation: its table has a row for each unit of the programming of the same module and group
     * (the rows of its timing table) and the teacher gives the hours taught and how adequate the timing was.
     *
     * @param array<string, array{int, int, int, int}> $dates
     */
    private function reviewActivity(EducationalCentre $centre, ActivityCategory $category, DocumentSection $section, SpecificProfile $head, ListItem $list, ListItem $evals, Activity $programming, array $dates, Teacher $author): Activity
    {
        $folder = (new Folder())->setDocumentSection($section)->setName('Revisiones de las programaciones de FP')->setGroupByProfile(true);
        $folder->addUploadProfile($head);
        $this->em->persist($folder);

        $pdModel = $programming->getFormModel() ?? throw new \LogicException('The programming has no model.');
        $model   = $this->models->create($pdModel->getDocument()->getFolder(), 'Revisión de la programación didáctica (FP)', 'MD850206');
        $k       = [];
        foreach (['table', 'cUnit', 'cPlanned', 'cGiven', 'cFit', 'tPlanned', 'tGiven', 'units', 'given', 'pctUnits', 'pctHours', 'missed', 'causes', 'evaluated', 'passed', 'pctPassed', 'adequacy', 'cItem', 'cOk', 'other', 'proposals', 'teachers'] as $name) {
            $k[$name] = FormDefinition::newKey();
        }
        $this->review = $k;
        $fit = [['key' => $this->options['excesiva'], 'label' => 'Excesiva'], ['key' => $this->options['suficiente'], 'label' => 'Suficiente'], ['key' => $this->options['insuficiente'], 'label' => 'Insuficiente']];
        $ok  = [['key' => $this->options['adecuado'], 'label' => 'Adecuado'], ['key' => $this->options['no_adecuado'], 'label' => 'No adecuado']];
        $this->models->saveDraft($model, ['version' => 1, 'sections' => [
            ['key' => FormDefinition::newKey(), 'title' => 'Cumplimiento de la programación', 'numbered' => true, 'help' => 'La información se da acumulada: este trimestre y los anteriores.', 'children' => [], 'blocks' => [
                ['key' => $k['teachers'], 'type' => 'field', 'name' => 'profesorado', 'fieldType' => 'short', 'label' => 'Profesorado', 'required' => false],
                ['key' => $k['table'], 'type' => 'table', 'mode' => 'delivered', 'label' => 'Unidades didácticas del grupo', 'sourceModel' => $pdModel->getId()->toRfc4122(), 'sourceScope' => 'same', 'sourceTable' => 'temporalizacion', 'showStatus' => false, 'rowHeader' => 'Programación', 'columns' => [
                    ['key' => $k['cUnit'], 'label' => 'Unidad didáctica', 'fieldType' => 'short', 'sourceField' => 'unidad'],
                    ['key' => $k['cPlanned'], 'label' => 'Horas programadas', 'fieldType' => 'number', 'sourceField' => 'horas', 'total' => 'sum', 'totalName' => 'horas_programadas', 'totalKey' => $k['tPlanned']],
                    ['key' => $k['cGiven'], 'label' => 'Horas impartidas', 'fieldType' => 'number', 'maxDecimals' => 0, 'total' => 'sum', 'totalName' => 'horas_impartidas', 'totalKey' => $k['tGiven']],
                    ['key' => $k['cFit'], 'label' => 'Temporalización', 'fieldType' => 'choice', 'options' => $fit],
                ]],
                ['key' => $k['units'], 'type' => 'field', 'name' => 'unidades_totales', 'fieldType' => 'calculated', 'label' => 'Nº de unidades programadas', 'formula' => 'count([t:' . $k['table'] . '.' . $k['cUnit'] . '])', 'decimals' => 0],
                ['key' => $k['given'], 'type' => 'field', 'name' => 'unidades_impartidas', 'fieldType' => 'calculated', 'label' => 'Nº de unidades impartidas', 'formula' => 'count([t:' . $k['table'] . '.' . $k['cGiven'] . '])', 'decimals' => 0],
                ['key' => $k['pctUnits'], 'type' => 'field', 'name' => 'pct_desarrollo', 'fieldType' => 'calculated', 'label' => 'Desarrollo de la programación (%)', 'formula' => '[f:' . $k['given'] . '] / [f:' . $k['units'] . '] * 100', 'decimals' => 1, 'unit' => '%'],
                ['key' => $k['pctHours'], 'type' => 'field', 'name' => 'pct_horas', 'fieldType' => 'calculated', 'label' => 'Horas impartidas (%)', 'formula' => '[f:' . $k['tGiven'] . '] / [f:' . $k['tPlanned'] . '] * 100', 'decimals' => 1, 'unit' => '%'],
                ['key' => $k['missed'], 'type' => 'field', 'name' => 'no_impartidas', 'fieldType' => 'long', 'label' => 'Unidades no impartidas', 'required' => false],
                ['key' => $k['causes'], 'type' => 'field', 'name' => 'causas', 'fieldType' => 'long', 'label' => 'Causas', 'required' => false],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Resultados del alumnado', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['evaluated'], 'type' => 'field', 'name' => 'alumnado_evaluado', 'fieldType' => 'number', 'label' => 'Alumnado evaluado', 'required' => true, 'maxDecimals' => 0],
                ['key' => $k['passed'], 'type' => 'field', 'name' => 'alumnado_aprobado', 'fieldType' => 'number', 'label' => 'Alumnado aprobado', 'required' => true, 'maxDecimals' => 0],
                ['key' => $k['pctPassed'], 'type' => 'field', 'name' => 'pct_aprobados', 'fieldType' => 'calculated', 'label' => 'Aprobados (%)', 'formula' => '[f:' . $k['passed'] . '] / [f:' . $k['evaluated'] . '] * 100', 'decimals' => 1, 'unit' => '%'],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Análisis general de la programación', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['adequacy'], 'type' => 'table', 'mode' => 'fixed', 'label' => 'Elementos de la programación', 'rows' => [
                    ['key' => FormDefinition::newKey(), 'label' => 'Las actividades realizadas en el aula se adecuan a las programadas'],
                    ['key' => FormDefinition::newKey(), 'label' => 'Se cumplimentan documentos para el registro de las actividades y el progreso del alumnado'],
                ], 'columns' => [['key' => $k['cOk'], 'label' => 'Valoración', 'fieldType' => 'choice', 'options' => $ok]]],
                ['key' => $k['proposals'], 'type' => 'field', 'name' => 'propuestas', 'fieldType' => 'long', 'label' => 'Propuestas de mejora', 'required' => false],
            ]],
        ]], $model->getDraftVersion(), $author);
        $this->models->sendToReview($model, $author, null);

        $activity = (new Activity())
            ->setCategory($category)
            ->setTitle('Revisión de la programación didáctica (FP)')
            ->setDescription('Al acabar cada evaluación, cada docente revisa cuánto de su programación ha impartido.')
            ->setFolder($folder)
            ->setAutoComplete(true)
            ->setListItem($list)
            ->setFormModel($model)
            ->setTeachersDeliver(true)
            ->setDimensions([$evals], 0);
        $activity->setDeliverySource($k['table'], $programming);
        $this->setDates($centre, $activity, $evals, $dates);
        $this->em->persist($activity);

        return $activity;
    }

    /**
     * One per department and evaluation: a table with the percentages and the students of each review of the department's modules, a
     * section per module to say what went wrong there and the assessment of the department.
     *
     * @param array<string, array{int, int, int, int}> $dates
     */
    private function reportActivity(EducationalCentre $centre, ActivityCategory $category, DocumentSection $section, SpecificProfile $head, ListItem $list, ListItem $evals, Activity $review, array $dates, Teacher $author): void
    {
        $folder = (new Folder())->setDocumentSection($section)->setName('Informes trimestrales de los departamentos de FP')->setGroupByProfile(true);
        $folder->addUploadProfile($head);
        $this->em->persist($folder);

        $reviewModel = $review->getFormModel() ?? throw new \LogicException('The review has no model.');
        $model       = $this->models->create($reviewModel->getDocument()->getFolder(), 'Informe trimestral del departamento (FP)', 'IN850403');
        $k           = [];
        foreach (['table', 'cDev', 'cHours', 'cEval', 'cPassed', 'cPct', 'evolution', 'perModule', 'problems', 'solutions', 'overall', 'changes', 'resources'] as $name) {
            $k[$name] = FormDefinition::newKey();
        }
        $this->report = $k;
        $this->models->saveDraft($model, ['version' => 1, 'sections' => [
            ['key' => FormDefinition::newKey(), 'title' => 'Resumen estadístico', 'numbered' => true, 'help' => 'Los porcentajes son acumulados: este trimestre y los anteriores.', 'children' => [], 'blocks' => [
                ['key' => $k['table'], 'type' => 'table', 'mode' => 'delivered', 'label' => 'Módulos del departamento', 'rowHeader' => 'Módulo y grupo', 'sourceModel' => $reviewModel->getId()->toRfc4122(), 'sourceScope' => 'own', 'showStatus' => true, 'columns' => [
                    ['key' => $k['cDev'], 'label' => 'Desarrollo programación (%)', 'fieldType' => 'number', 'sourceField' => 'pct_desarrollo', 'displayDecimals' => 1, 'total' => 'avg', 'totalName' => 'media_desarrollo'],
                    ['key' => $k['cHours'], 'label' => 'Horas impartidas (%)', 'fieldType' => 'number', 'sourceField' => 'pct_horas', 'displayDecimals' => 1, 'total' => 'avg', 'totalName' => 'media_horas'],
                    ['key' => $k['cEval'], 'label' => 'Alumnado evaluado', 'fieldType' => 'number', 'sourceField' => 'alumnado_evaluado', 'total' => 'sum', 'totalName' => 'total_evaluados'],
                    ['key' => $k['cPassed'], 'label' => 'Alumnado aprobado', 'fieldType' => 'number', 'sourceField' => 'alumnado_aprobado', 'total' => 'sum', 'totalName' => 'total_aprobados'],
                    ['key' => $k['cPct'], 'label' => 'Aprobados (%)', 'fieldType' => 'number', 'sourceField' => 'pct_aprobados', 'displayDecimals' => 1, 'total' => 'custom', 'totalName' => 'pct_aprobados_depto',
                        'totalFormula' => 'sum([t:' . $k['table'] . '.' . $k['cPassed'] . ']) / sum([t:' . $k['table'] . '.' . $k['cEval'] . ']) * 100'],
                ]],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Análisis de la evolución respecto a evaluaciones anteriores', 'numbered' => true, 'help' => 'No se rellena en la 1ª evaluación.', 'children' => [], 'blocks' => [
                ['key' => $k['evolution'], 'type' => 'field', 'name' => 'evolucion', 'fieldType' => 'long', 'label' => 'Sobre el desarrollo de las programaciones, las horas impartidas y los resultados', 'required' => false],
            ]],
            ['key' => $k['perModule'], 'title' => 'Dificultades encontradas: {{Entrega|copy.label}}', 'numbered' => false, 'help' => '', 'children' => [], 'repeat' => ['mode' => 'table', 'table' => $k['table']], 'blocks' => [
                ['key' => $k['problems'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Problemas', 'required' => false],
                ['key' => $k['solutions'], 'type' => 'field', 'name' => '', 'fieldType' => 'long', 'label' => 'Soluciones propuestas', 'required' => false],
            ]],
            ['key' => FormDefinition::newKey(), 'title' => 'Valoración global de los resultados', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
                ['key' => $k['overall'], 'type' => 'field', 'name' => 'valoracion', 'fieldType' => 'long', 'label' => 'Valoración global', 'required' => true],
                ['key' => $k['changes'], 'type' => 'field', 'name' => 'cambios', 'fieldType' => 'long', 'label' => 'Cambios globales propuestos para todo el departamento', 'required' => false],
                ['key' => $k['resources'], 'type' => 'field', 'name' => 'recursos', 'fieldType' => 'long', 'label' => 'Necesidades de nuevos recursos o materiales', 'required' => false],
            ]],
        ]], $model->getDraftVersion(), $author);
        $this->models->sendToReview($model, $author, null);

        $activity = (new Activity())
            ->setCategory($category)
            ->setTitle('Informe trimestral del departamento (FP)')
            ->setDescription('Tras cada evaluación, la jefatura del departamento resume los resultados de sus módulos.')
            ->setFolder($folder)
            ->setAutoComplete(true)
            ->setListItem($list)
            ->setSplitByElement(false)
            ->setFormModel($model)
            ->setDimensions([$evals], 0);
        $activity->setDeliverySource($k['table'], $review);
        $this->setDates($centre, $activity, $evals, $dates);
        $this->em->persist($activity);
    }

    /** @param array<string, array{int, int, int, int}> $dates */
    private function setDates(EducationalCentre $centre, Activity $activity, ListItem $evals, array $dates): void
    {
        $ranges = [];
        foreach ($this->items->findLeafDescendants($evals) as $value) {
            [$sd, $sm, $ed, $em] = $dates[$value->getName()] ?? [1, 9, 30, 6];
            $activity->setDeadlineOverride($value, $sd, $sm, $ed, $em);
            $ranges[] = ['startDay' => $sd, 'startMonth' => $sm, 'endDay' => $ed, 'endMonth' => $em];
        }
        $envelope = $this->deadline->envelopeOf($centre, $ranges);
        $activity->setStart($envelope['startDay'], $envelope['startMonth'])->setEnd($envelope['endDay'], $envelope['endMonth']);
    }

    private function slotOf(Activity $activity, string $module, string $group, ?string $evaluation = null): ?ActivitySubmissionSlot
    {
        foreach ($this->slotBuilder->buildSlots($activity) as $slot) {
            $leaf = $slot->nameListItem;
            if ($leaf === null || $leaf->getName() !== $group || $leaf->getParent()?->getName() !== $module) {
                continue;
            }
            if ($evaluation === null || ($slot->combination[0] ?? null)?->getName() === $evaluation) {
                return $slot;
            }
        }

        return null;
    }

    /** @return list<array{string, int, string, int}> the units of a module: trimester, number, name, hours */
    private function units(string $module): array
    {
        return match ($module) {
            'Programación' => [[1, 1, 'Introducción a la programación', 20], [1, 2, 'Estructuras de control', 30], [1, 3, 'Funciones y módulos', 25], [2, 4, 'Programación orientada a objetos', 40], [2, 5, 'Colecciones y ficheros', 30], [3, 6, 'Pruebas y documentación', 15]],
            default        => [[1, 1, 'Modelo entidad-relación', 20], [1, 2, 'Diseño relacional', 25], [2, 3, 'Lenguaje SQL: consultas', 35], [2, 4, 'Lenguaje SQL: definición y modificación', 30], [3, 5, 'Programación de bases de datos', 20]],
        };
    }

    /**
     * The starting state, through the same services the forms use: two programmings delivered and one in draft, and the review of the 1ª
     * of Programación › 1º DAM delivered.
     */
    private function startingState(Activity $programming, Activity $review): void
    {
        $k = $this->pd;
        foreach ([['Programación', '1º DAM', 'n.bravo', true], ['Bases de Datos', '1º DAM', 'm.pardo', true], ['Programación', '1º DAW', 'n.bravo', false]] as [$module, $group, $username, $deliver]) {
            $teacher = $this->teachers->findByUsername($username);
            $slot    = $this->slotOf($programming, $module, $group);
            if ($teacher === null || $slot === null) {
                continue;
            }
            $rows = [];
            foreach ($this->units($module) as [$term, $number, $name, $hours]) {
                $rows[] = ['_key' => FormDefinition::newKey(), $k['cTrim'] => $term, $k['cNum'] => $number, $k['cUnit'] => $name, $k['cHours'] => $hours];
            }
            $data = ['fields' => [
                $k['module'] => $module, $k['cycle'] => 'Desarrollo de Aplicaciones Multiplataforma', $k['course'] => $this->options['c1'], $k['hours'] => $module === 'Programación' ? 160 : 120,
                $k['outcomes'] => '<p>RA 1. Reconoce la estructura de un programa informático.</p><p>RA 2. Escribe y depura código.</p>',
            ], 'tables' => [$k['timing'] => $rows]];
            $submission = $this->submissions->open($programming, $slot);
            $this->submissions->save($submission, $data, $submission->getDraftVersion(), $teacher);
            if ($deliver) {
                try {
                    $this->submissions->deliver($submission, $slot, $teacher);
                } catch (\App\Service\Form\FormException $e) {
                    throw new \RuntimeException($e->getMessage() . ' ' . json_encode($e->problems, \JSON_UNESCAPED_UNICODE), 0, $e);
                }
            }
        }

        // The review of the 1ª of Programación › 1º DAM: its rows come from the timing table above; the teacher gives the hours taught.
        $r       = $this->review;
        $teacher = $this->teachers->findByUsername('n.bravo');
        $slot    = $this->slotOf($review, 'Programación', '1º DAM', '1ª');
        if ($teacher === null || $slot === null) {
            return;
        }
        $submission = $this->submissions->open($review, $slot);
        $read       = $this->submissions->refreshDelivered($submission, true)['data'];
        $fit        = [$this->options['suficiente'], $this->options['suficiente'], $this->options['insuficiente']];
        $given      = [20, 30, 22];
        $rows       = [];
        // Every row comes back (the ones left out would be read again): the units already taught carry their hours, the rest nothing.
        foreach (FormDefinition::listOf(($read['tables'] ?? [])[$r['table']] ?? []) as $at => $row) {
            $rows[] = ['_key' => FormDefinition::str($row['_key'] ?? '')] + (isset($given[$at]) ? [$r['cGiven'] => $given[$at], $r['cFit'] => $fit[$at]] : []);
        }
        $this->submissions->save($submission, ['fields' => [
            $r['teachers'] => 'Noelia Bravo Escudero', $r['evaluated'] => 24, $r['passed'] => 19,
            $r['missed'] => '<p>Unidad 3. Funciones y módulos (se completa en la 2ª evaluación).</p>', $r['causes'] => '<p>Las prácticas de la unidad 2 llevaron más sesiones de lo previsto.</p>',
        ], 'tables' => [$r['table'] => $rows]], $submission->getDraftVersion(), $teacher);
        $this->submissions->deliver($submission, $slot, $teacher);
    }
}
