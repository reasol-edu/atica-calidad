<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySubmissionScope;
use App\Entity\CentreSettingValue;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ImprovementAction;
use App\Entity\ImprovementActionType;
use App\Entity\Indicator;
use App\Entity\ListItem;
use App\Entity\MeasurementCalendar;
use App\Entity\PersonName;
use App\Entity\SchoolEvent;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Model\ProfileDuty;
use App\Service\ActivityDeadlineChecker;
use App\Service\ActivityObligationFinder;
use App\Service\DayDetailBuilder;
use App\Service\ProfileDutyReportBuilder;
use App\Tests\Integration\RepositoryTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ProfileDutyReportBuilderTest extends RepositoryTestCase
{
    use ClockSensitiveTrait;

    private EducationalCentre $centre;
    private AcademicYear $year;
    private DocumentSection $section;
    private ActivityCategory $category;
    private Teacher $teacher;
    private SpecificProfile $head;
    private SpecificProfile $plain;
    private ListItem $science;
    private ListItem $physics;
    private ListItem $biology;
    private ListItem $letters;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-10 10:00');

        $this->centre  = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year    = (new AcademicYear())->setEducationalCentre($this->centre)->setName('2026-2027');
        $this->teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz');
        $this->section = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Operación');
        $this->category = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Programar');
        // Departments: Ciencias > (Física, Biología), Letras.
        $root          = (new ListItem())->setEducationalCentre($this->centre)->setName('Departamento');
        $this->science = $this->item('Ciencias', $root);
        $this->physics = $this->item('Física', $this->science);
        $this->biology = $this->item('Biología', $this->science);
        $this->letters = $this->item('Letras', $root);
        $this->head    = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Jefatura')->setListItem($root);
        $this->plain   = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Orientación');
        $this->persist($this->centre, $this->year, $this->teacher, $this->section, $this->category, $root, $this->science, $this->physics, $this->biology, $this->letters, $this->head, $this->plain);
        $this->centre->setActiveAcademicYear($this->year);
        $this->year->getTeachers()->add($this->teacher);
        $this->em->flush();
    }

    private function item(string $name, ListItem $parent): ListItem
    {
        return (new ListItem())->setEducationalCentre($this->centre)->setName($name)->setParent($parent);
    }

    private function folder(string $name): Folder
    {
        return (new Folder())->setDocumentSection($this->section)->setName($name);
    }

    private function activity(string $title, ?Folder $folder = null): Activity
    {
        $activity = (new Activity())->setCategory($this->category)->setTitle($title)->setStart(1, 2)->setEnd(28, 2);

        return $folder === null ? $activity : $activity->setFolder($folder);
    }

    private function document(Folder $folder, string $name): Document
    {
        $document = new Document($folder, $name);
        $file     = new DocumentFile(hash('sha256', $name), 'x', 'application/pdf', $name . '.pdf', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $this->teacher);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);
        $this->persist($file, $document, $revision);

        return $document;
    }

    private function builder(): ProfileDutyReportBuilder
    {
        return self::getContainer()->get(ProfileDutyReportBuilder::class);
    }

    /**
     * The report of the picked keys, as «kind|title|detail|when» by section and month (or «todo»).
     *
     * @param list<string>|null $keys
     *
     * @return array<string, array<string, list<string>>>
     */
    private function report(?array $keys = null): array
    {
        $this->em->clear();
        $centre = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        self::assertNotNull($centre);
        $text   = static fn (ProfileDuty $d): string => $d->kind . '|' . $d->title . '|' . $d->detail . '|' . $d->when();
        $report = [];
        foreach ($this->builder()->build($centre, $this->builder()->rowsFor($centre, $keys)) as $section) {
            $name          = $section->row === null ? '*' : $section->row->displayName;
            $report[$name] = array_map(static fn (array $duties): array => array_map($text, $duties), $section->months);
            if ($section->allYear !== []) {
                $report[$name]['todo'] = array_map($text, $section->allYear);
            }
            self::assertSame($section->isEmpty(), $report[$name] === []);
        }

        return $report;
    }

    public function testAWholeProfileAnIntermediateElementAndASubprofileStandForTheirSubprofiles(): void
    {
        $names = fn (string ...$keys): array => array_map(static fn (ProfileAssignmentRow $r): string => $r->displayName, $this->builder()->rowsFor($this->centre, array_values($keys)));
        $whole = $this->head->getId()->toRfc4122();

        self::assertSame(['Jefatura Física', 'Jefatura Biología', 'Jefatura Letras'], $names($whole));
        self::assertSame(['Jefatura Física', 'Jefatura Biología'], $names(ProfileAssignmentRow::keyFor($this->head, $this->science)));
        // Once each, whatever is picked twice.
        self::assertSame(['Jefatura Física', 'Jefatura Biología'], $names(ProfileAssignmentRow::keyFor($this->head, $this->physics), ProfileAssignmentRow::keyFor($this->head, $this->science)));
        self::assertSame([], $names('', 'x', '01945c2e-0000-7000-8000-000000000000'));

        $other   = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Ciudad');
        $foreign = (new SpecificProfile())->setEducationalCentre($other)->setName('De otro centro');
        $this->persist($other, $foreign);
        self::assertSame([], $names($foreign->getId()->toRfc4122()));

        $this->biology->setActive(false);
        $this->em->flush();
        self::getContainer()->get('services_resetter')->reset();
        self::assertSame(['Jefatura Física', 'Jefatura Letras', 'Orientación'], array_map(static fn (ProfileAssignmentRow $r): string => $r->displayName, $this->builder()->rowsFor($this->centre, null)));
    }

    public function testASubprofileInheritsWhatIsAskedOfItsProfileAndOfTheElementAboveOnce(): void
    {
        $whole = $this->activity('A todas')->setGeneral(false)->addProfileRestriction($this->head)->addProfileRestriction($this->head, $this->physics);
        $under = $this->activity('A Ciencias')->setGeneral(false)->addProfileRestriction($this->head, $this->science);
        $all   = $this->activity('General')->setGeneral(true)->setEnd(3, 2);
        $gone  = $this->activity('Oculta')->setGeneral(true)->setHidden(true);
        $this->persist($whole, $under, $all, $gone);

        self::assertSame([
            'Jefatura Física'   => ['2027-02' => ['do|A Ciencias||01/02/2027 – 28/02/2027', 'do|A todas||01/02/2027 – 28/02/2027']],
            'Jefatura Biología' => ['2027-02' => ['do|A Ciencias||01/02/2027 – 28/02/2027', 'do|A todas||01/02/2027 – 28/02/2027']],
            'Jefatura Letras'   => ['2027-02' => ['do|A todas||01/02/2027 – 28/02/2027']],
            'Orientación'       => [],
            '*'                 => ['2027-02' => ['do|General||01/02/2027 – 03/02/2027']],
        ], $this->report());
    }

    public function testDeliveriesWithDatesOfTheirOwnAndTheirReview(): void
    {
        $subjects = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $mechanic = $this->item('Mecánica', $subjects)->addProfileAssociation($this->head, $this->physics);
        $optics   = $this->item('Óptica', $subjects)->addProfileAssociation($this->head, $this->physics);
        $cells    = $this->item('Células', $subjects)->addProfileAssociation($this->head, $this->biology);
        $folder   = $this->folder('Programaciones')->addUploadProfile($this->head)->addApprover($this->plain)->addResponsibleProfile($this->plain);
        $activity = $this->activity('Programación', $folder)->setListItem($subjects)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $activity->setDeadlineOverride($optics, 1, 10, 31, 10);
        $this->persist($subjects, $mechanic, $optics, $cells, $folder, $activity);

        $report = $this->report();
        // In the order of the academic year: October comes before February.
        self::assertSame([
            '2026-10' => ['deliver|Programación|Óptica|01/10/2026 – 31/10/2026'],
            '2027-02' => ['deliver|Programación|Mecánica|01/02/2027 – 28/02/2027'],
        ], $report['Jefatura Física']);
        self::assertSame(['2027-02' => ['deliver|Programación|Células|01/02/2027 – 28/02/2027']], $report['Jefatura Biología']);
        self::assertSame([], $report['Jefatura Letras']);
        self::assertSame([
            '2026-10' => ['approve|Programación|Óptica|01/10/2026 – 31/10/2026'],
            '2027-02' => ['approve|Programación||01/02/2027 – 28/02/2027'],
            'todo'    => ['folder|Programaciones|responsable|'],
        ], $report['Orientación']);
    }

    /** What the teachers of an element deliver is theirs, not the profile's — as in «Mis actividades». */
    public function testAnElementWithTeachersIsTheirsAndTheRestOfTheProfile(): void
    {
        $subjects = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $mechanic = $this->item('Mecánica', $subjects)->addProfileAssociation($this->head, $this->physics)->addTeacher($this->teacher);
        $optics   = $this->item('Óptica', $subjects)->addProfileAssociation($this->head, $this->physics);
        $folder   = $this->folder('Programaciones')->addUploadProfile($this->head);
        $activity = $this->activity('Programación', $folder)->setListItem($subjects)->setTeachersDeliver(true);
        $boss     = (new Teacher(new PersonName('Eva', 'Gil')))->setUsername('e.gil');
        $this->year->getTeachers()->add($boss);
        $this->persist($subjects, $mechanic, $optics, $folder, $activity, $boss, new SpecificProfileAssignment($this->head, $this->physics, $boss));

        $report = $this->report();
        self::assertSame(['deliver|Programación|Óptica|01/02/2027 – 28/02/2027'], $report['Jefatura Física']['2027-02']);
        self::assertSame(['deliver|Programación|cada docente, de los elementos a los que está asociado|01/02/2027 – 28/02/2027'], $report['*']['2027-02']);

        $boss   = $this->em->getRepository(Teacher::class)->find($boss->getId());
        $centre = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        self::assertNotNull($boss);
        self::assertNotNull($centre);
        $own = self::getContainer()->get(ActivityObligationFinder::class)->forTeacher($boss, $centre);
        self::assertCount(1, $own);
        self::assertStringContainsString('Óptica', (string) $own[0]->ownerLabel);
    }

    /** An individual delivery is asked of a profile nobody has too. */
    public function testAnIndividualDeliveryIsSaidEvenWithNobody(): void
    {
        $folder   = $this->folder('Memorias')->addUploadProfile($this->plain);
        $activity = $this->activity('Memoria', $folder)->setSubmissionScope(ActivitySubmissionScope::Individual);
        $this->persist($folder, $activity);

        self::assertSame(['2027-02' => ['deliver|Memoria||01/02/2027 – 28/02/2027']], $this->report()['Orientación']);
    }

    /** With the dates «Mis actividades» gives: the element's own. */
    public function testAnIndividualDeliveryHasTheDatesOfMisActividades(): void
    {
        $subjects = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $optics   = $this->item('Óptica', $subjects)->addProfileAssociation($this->head, $this->physics);
        $folder   = $this->folder('Memorias')->addUploadProfile($this->head);
        $activity = $this->activity('Memoria', $folder)->setListItem($subjects)->setSubmissionScope(ActivitySubmissionScope::Individual);
        $activity->setDeadlineOverride($optics, 1, 2, 15, 2);
        $this->persist($subjects, $optics, $folder, $activity, new SpecificProfileAssignment($this->head, $this->physics, $this->teacher));

        self::assertSame(['2027-02' => ['deliver|Memoria|Óptica|01/02/2027 – 15/02/2027']], $this->report()['Jefatura Física']);

        $teacher = $this->em->getRepository(Teacher::class)->find($this->teacher->getId());
        $centre  = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        self::assertNotNull($teacher);
        self::assertNotNull($centre);
        $own = self::getContainer()->get(ActivityObligationFinder::class)->forTeacher($teacher, $centre);
        self::assertSame(['15/02/2027'], array_map(static fn (\App\Model\ActivityDashboardItem $i): string => $i->deadline->format('d/m/Y'), $own));
    }

    public function testFoldersDocumentsActionsAndEvents(): void
    {
        $folder = $this->folder('Actas')->addResponsibleProfile($this->head, $this->science)->addUploadProfile($this->head)->addApprover($this->head, $this->letters)
            ->addVisibilityProfile($this->head)->setRequiresReadAcknowledgement(true);
        $open   = $this->folder('Normas')->setRequiresReadAcknowledgement(true);
        $old    = $this->folder('Vieja')->addResponsibleProfile($this->plain)->setRequiresReadAcknowledgement(true)->setObsolete(true);
        $this->persist($folder, $open, $old);
        $this->document($folder, 'Acta')->setNextReviewAt(new \DateTimeImmutable('2027-03-01'));
        $this->document($folder, 'Atrasada')->setNextReviewAt(new \DateTimeImmutable('2026-05-01'));
        $this->document($folder, 'Lejana')->setNextReviewAt(new \DateTimeImmutable('2028-05-01'));
        $this->document($open, 'Convivencia');
        $this->document($old, 'Antigua')->setNextReviewAt(new \DateTimeImmutable('2027-03-01'));
        $this->document($open, 'Tirada')->moveToTrash(new \DateTimeImmutable('2026-11-01'), $this->teacher);

        $action = (new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Mejorar la acogida', $this->teacher, new \DateTimeImmutable('2026-10-01')))
            ->assignTo(null, $this->plain)->setDueDate(new \DateTimeImmutable('2027-01-15'));
        $late = (new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'De antes', $this->teacher, new \DateTimeImmutable('2026-05-01')))
            ->assignTo(null, $this->plain)->setDueDate(new \DateTimeImmutable('2026-06-01'));
        $undated = (new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Sin fecha', $this->teacher, new \DateTimeImmutable('2026-10-01')))->assignTo(null, $this->plain);
        $event = (new SchoolEvent())->setAcademicYear($this->year)->setDate(new \DateTimeImmutable('2026-12-12'))->setStartTime(new \DateTimeImmutable('16:00'))->setEndTime(new \DateTimeImmutable('17:30'))->setName('Reunión')->addProfileRestriction($this->head, $this->science);
        $fair  = (new SchoolEvent())->setAcademicYear($this->year)->setDate(new \DateTimeImmutable('2026-12-13'))->setStartTime(new \DateTimeImmutable('10:00'))->setEndTime(new \DateTimeImmutable('11:00'))->setName('Claustro')->setGeneral(true);
        $hidden = $this->folder('De una oculta')->addResponsibleProfile($this->plain);
        $this->persist($action, $late, $undated, $event, $fair, $hidden, $this->activity('Oculta', $hidden)->setHidden(true));

        $report = $this->report();
        self::assertSame([
            '2026-12' => ['event|Reunión||12/12/2026, 16:00–17:30'],
            '2027-03' => ['document_review|Acta||01/03/2027'],
            'todo'    => ['document_review|Atrasada|pendiente de un curso anterior|01/05/2026', 'read|Acta||', 'read|Atrasada||', 'read|Lejana||', 'folder|Actas|responsable; sube documentos|'],
        ], $report['Jefatura Física']);
        self::assertSame(['todo' => ['read|Acta||', 'read|Atrasada||', 'read|Lejana||', 'folder|Actas|sube documentos; aprueba|']], $report['Jefatura Letras']);
        self::assertSame(['2027-01' => ['action|Mejorar la acogida||15/01/2027'], 'todo' => ['action|De antes|pendiente de un curso anterior|01/06/2026', 'action|Sin fecha||']], $report['Orientación']);
        self::assertSame(['2026-12' => ['event|Claustro||13/12/2026, 10:00–11:00'], 'todo' => ['read|Convivencia||']], $report['*']);
    }

    /** By the days its values are to be recorded, or for the whole year without a calendar. */
    public function testIndicators(): void
    {
        $now      = new \DateTimeImmutable('2026-10-01');
        $calendar = new MeasurementCalendar($this->centre, $this->year, 'Trimestres');
        $calendar->addPeriod('1.º trimestre', new \DateTimeImmutable('2026-09-15'), new \DateTimeImmutable('2026-12-22'));
        $dated    = (new Indicator($this->centre, 'Promoción', $now))->assignTo(null, $this->plain);
        $undated  = (new Indicator($this->centre, 'Quejas', $now))->assignTo(null, $this->plain);
        $personal = (new Indicator($this->centre, 'De una persona', $now))->assignTo($this->teacher, null);
        $dated->targetForOrNew($this->year)->setCalendar($calendar);
        $undated->targetForOrNew($this->year);
        $personal->targetForOrNew($this->year);
        $this->persist($calendar, $dated, $undated, $personal);

        self::assertSame(['2027-01' => ['indicator|Promoción|1.º trimestre|06/01/2027'], 'todo' => ['indicator|Quejas||']], $this->report()['Orientación']);
    }

    /**
     * The months go from the day the centre starts its year, whatever the day the report is asked for within it. Of the month it starts in
     * the middle of, the first days are the end of the year.
     *
     * @param list<string>          $days   when it is asked for, all in the same year
     * @param array<string, string> $months title and what falls in it, in order
     */
    #[DataProvider('courseStarts')]
    public function testTheMonthsStartWithTheYearOfTheCentre(string $start, array $days, array $months): void
    {
        $this->year->setName($start === '01-01' ? '2027' : '2026-2027');
        // The setting of the platform is another: the centre's own rules.
        $definition = (new SettingDefinition())->setKey(ActivityDeadlineChecker::START_DATE_SETTING)->setType(SettingType::DayMonth)->setDefaultValue('03-01')->setGlobalScope(true)->setCentreScope(true);
        $this->persist($definition, (new CentreSettingValue())->setDefinition($definition)->setCentre($this->centre)->setValue($start));
        foreach (['A' => [1, 9, 10, 9], 'B' => [15, 9, 20, 9], 'C' => [1, 9, 30, 9], 'D' => [1, 1, 31, 1], 'E' => [1, 7, 5, 7], 'F' => [1, 9, 30, 6]] as $title => [$fromDay, $fromMonth, $toDay, $toMonth]) {
            $this->persist($this->activity($title)->setGeneral(true)->setStart($fromDay, $fromMonth)->setEnd($toDay, $toMonth));
        }

        foreach ($days as $day) {
            self::mockTime($day);
            self::getContainer()->get('services_resetter')->reset();
            $this->em->clear();
            $centre  = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
            self::assertNotNull($centre);
            $section = $this->builder()->build($centre, [])[0];
            $found   = [];
            foreach ($section->months as $month => $duties) {
                $found[$section->titles[$month]] = implode(' ', array_map(static fn (ProfileDuty $d): string => $d->title, $duties));
            }
            self::assertSame($months, $found, $day);
            self::assertSame([], $section->allYear);
        }
    }

    /** @return iterable<string, array{string, list<string>, array<string, string>}> */
    public static function courseStarts(): iterable
    {
        yield 'in the middle of September' => ['09-15', ['2026-09-15 08:00', '2026-11-10 10:00', '2027-02-10 10:00', '2027-09-14 23:00'], [
            'Septiembre 2026, desde el día 15' => 'B C',
            'Enero 2027'                       => 'D',
            'Junio 2027'                       => 'F',
            'Julio 2027'                       => 'E',
            'Septiembre 2027, hasta el día 14' => 'A',
        ]];
        yield 'on the first of September' => ['09-01', ['2026-09-01 08:00', '2027-02-10 10:00', '2027-08-31 23:00'], [
            'Septiembre 2026' => 'A B C',
            'Enero 2027'      => 'D',
            'Junio 2027'      => 'F',
            'Julio 2027'      => 'E',
        ]];
        yield 'in another month' => ['07-03', ['2026-07-03 08:00', '2026-11-10 10:00', '2027-02-10 10:00', '2027-07-02 23:00'], [
            'Julio 2026, desde el día 3' => 'E',
            'Septiembre 2026'            => 'A B C',
            'Enero 2027'                 => 'D',
            'Junio 2027'                 => 'F',
        ]];
        yield 'with the calendar year' => ['01-01', ['2027-01-01 08:00', '2027-12-31 23:00'], [
            'Enero 2027'      => 'D',
            'Junio 2027'      => 'F',
            'Julio 2027'      => 'E',
            'Septiembre 2027' => 'A B C',
        ]];
    }

    /**
     * Which end of the year an activity around its start is at is ActivityDeadlineChecker's to say, for the report as for «Mis
     * actividades» and the calendar: at the end what is over before the day the year starts, at the beginning what is not.
     *
     * From January the two lists of the teacher give the next time of what runs across that day, already of the next year: the report stays
     * in the one it is of, on the date the calendar has it.
     */
    #[DataProvider('aroundTheStart')]
    public function testItIsAtTheSameEndOfTheYearAsInMisActividadesAndTheCalendar(int $day, int $month, int $endDay, int $endMonth, string $expected, bool $across): void
    {
        $this->persist($this->activity('Tarea')->setGeneral(true)->setStart($day, $month)->setEnd($endDay, $endMonth));
        $side = static fn (\DateTimeImmutable $end): string => $end->format('m-d') < '09-15' ? 'end' : 'beginning';

        foreach (['2026-09-15 09:00', '2026-11-10 10:00', '2027-01-10 10:00', '2027-06-10 10:00'] as $now) {
            self::mockTime($now);
            self::getContainer()->get('services_resetter')->reset();
            $this->em->clear();
            $centre  = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
            $teacher = $this->em->getRepository(Teacher::class)->find($this->teacher->getId());
            $year    = $this->em->getRepository(AcademicYear::class)->find($this->year->getId());
            self::assertNotNull($centre);
            self::assertNotNull($teacher);
            self::assertNotNull($year);

            $section = $this->builder()->build($centre, [])[0];
            self::assertSame([$expected === 'end' ? '2027-09' : '2026-09-15'], array_keys($section->months), $now);
            $duty = array_values($section->months)[0][0];
            self::assertNotNull($duty->deadline);

            $mine = self::getContainer()->get(ActivityObligationFinder::class)->forTeacher($teacher, $centre);
            self::assertCount(1, $mine);
            self::assertSame([$expected, $expected], [$side($duty->deadline), $side($mine[0]->deadline)], $now);
            $next = $across && $now > '2027' ? '+1 year' : '+0 days';
            self::assertEquals([$duty->from?->modify($next), $duty->deadline->modify($next)], [$mine[0]->startsAt, $mine[0]->deadline], $now);

            $calendar = self::getContainer()->get(DayDetailBuilder::class)->build($year, $centre, $teacher, false, $duty->deadline)->activityDeadlines;
            self::assertCount(1, $calendar);
            self::assertEquals($duty->deadline, $calendar[0]->endDate, $now);
        }
    }

    /** @return iterable<string, array{int, int, int, int, string, bool}> */
    public static function aroundTheStart(): iterable
    {
        yield '1–10 September'          => [1, 9, 10, 9, 'end', false];
        yield 'on the 14th'             => [14, 9, 14, 9, 'end', false];
        yield '25 August–5 September'   => [25, 8, 5, 9, 'end', false];
        yield 'on the 15th'             => [15, 9, 15, 9, 'beginning', false];
        yield '20–30 September'         => [20, 9, 30, 9, 'beginning', false];
        yield '1–30 September'          => [1, 9, 30, 9, 'beginning', true];
        yield '25 August–20 September'  => [25, 8, 20, 9, 'beginning', true];
    }

    /**
     * The report is of the active year, whatever the day: the new one before it starts, the old one until another is active. With no
     * year in its name, or none active, of the one the day falls in.
     *
     * @param list<string> $expected
     */
    #[DataProvider('activeYears')]
    public function testItIsOfTheActiveYear(?string $active, string $now, string $name, array $expected): void
    {
        $this->persist($this->activity('Tarea')->setGeneral(true));
        $folder = $this->folder('Actas');
        $folder->addResponsibleProfile($this->plain);
        $this->persist($folder);
        $this->document($folder, 'Plan')->setNextReviewAt(new \DateTimeImmutable('2027-06-10'));
        $this->persist((new SchoolEvent())->setAcademicYear($this->year)->setDate(new \DateTimeImmutable('2027-05-05'))->setStartTime(new \DateTimeImmutable('10:00'))->setEndTime(new \DateTimeImmutable('11:00'))->setName('Evento')->setGeneral(true));
        // The other year of the centre, with an event of its own that is only told when that year is the active one.
        $other = (new AcademicYear())->setEducationalCentre($this->centre)->setName('2025-2026');
        $this->persist($other, (new SchoolEvent())->setAcademicYear($other)->setDate(new \DateTimeImmutable('2026-05-05'))->setStartTime(new \DateTimeImmutable('10:00'))->setEndTime(new \DateTimeImmutable('11:00'))->setName('Evento')->setGeneral(true));
        if ($active !== null && $active !== '2025-2026') {
            $this->year->setName($active);
        }
        $this->centre->setActiveAcademicYear($active === null ? null : ($active === '2025-2026' ? $other : $this->year));
        $this->em->flush();
        self::mockTime($now);
        self::getContainer()->get('services_resetter')->reset();
        $this->em->clear();
        $centre = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        self::assertNotNull($centre);

        $found = [];
        foreach ($this->builder()->build($centre, $this->builder()->rowsFor($centre, null)) as $section) {
            foreach ($section->months as $month => $duties) {
                foreach ($duties as $duty) {
                    $found[] = $month . ' ' . $duty->title;
                }
            }
        }
        sort($found);
        self::assertSame($expected, $found);
        self::assertSame($name, $this->builder()->courseName($centre));
    }

    /** @return iterable<string, array{?string, string, string, list<string>}> */
    public static function activeYears(): iterable
    {
        $new = ['2027-02 Tarea', '2027-05 Evento', '2027-06 Plan'];
        yield 'the new one, before it starts'      => ['2026-2027', '2026-09-05 10:00', '2026-2027', $new];
        yield 'the old one, still active after it' => ['2025-2026', '2026-09-20 10:00', '2025-2026', ['2026-02 Tarea', '2026-05 Evento']];
        yield 'the year inside another text'       => ['Curso 2026/27', '2026-09-05 10:00', 'Curso 2026/27', $new];
        yield 'no year in the name, after'         => ['Curso actual', '2026-09-20 10:00', 'Curso actual', $new];
        yield 'no year in the name, before'        => ['Curso actual', '2026-09-05 10:00', 'Curso actual', ['2026-02 Tarea', '2027-05 Evento']];
        yield 'none active, before'                => [null, '2026-09-05 10:00', '2025-2026', ['2026-02 Tarea']];
        yield 'none active, after'                 => [null, '2026-09-20 10:00', '2026-2027', ['2027-02 Tarea', '2027-06 Plan']];
    }

    /** What the centre holds in the first days of September, before its year starts, is not told with what comes after: nor lost. */
    public function testAnEventBeforeTheYearStartsHasItsOwnPlace(): void
    {
        foreach (['2026-09-02' => 'Claustro inicial', '2026-09-16' => 'Recepción', '2027-09-02' => 'Exámenes'] as $date => $name) {
            $this->persist((new SchoolEvent())->setAcademicYear($this->year)->setDate(new \DateTimeImmutable($date))->setStartTime(new \DateTimeImmutable('10:00'))->setEndTime(new \DateTimeImmutable('11:00'))->setName($name)->setGeneral(true));
        }
        $section = $this->builder()->build($this->centre, [])[0];

        self::assertSame(['Septiembre 2026, hasta el día 14', 'Septiembre 2026, desde el día 15', 'Septiembre 2027, hasta el día 14'], array_values($section->titles));
        self::assertSame([['Claustro inicial'], ['Recepción'], ['Exámenes']], array_values(array_map(static fn (array $duties): array => array_map(static fn (ProfileDuty $d): string => $d->title, $duties), $section->months)));
    }

    public function testNothingOfOtherCentresGetsIn(): void
    {
        $other    = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Ciudad');
        $category = (new ActivityCategory())->setEducationalCentre($other)->setName('Ajena');
        $section  = (new DocumentSection())->setEducationalCentre($other)->setName('Ajena');
        $folder   = (new Folder())->setDocumentSection($section)->setName('Ajena')->setRequiresReadAcknowledgement(true);
        $activity = (new Activity())->setCategory($category)->setTitle('Ajena')->setStart(1, 2)->setEnd(28, 2)->setGeneral(true);
        $this->persist($other, $category, $section, $folder, $activity);
        $this->document($folder, 'Ajeno');

        foreach ($this->report() as $section) {
            self::assertSame([], $section);
        }
    }

    /** One query more per profile would be hundreds with «todos»: asking for every profile costs the same as for one. */
    public function testAllTheProfilesCostNoMoreQueriesThanOne(): void
    {
        $folder = $this->folder('Actas')->addResponsibleProfile($this->head)->addUploadProfile($this->head)->addVisibilityProfile($this->head)->setRequiresReadAcknowledgement(true);
        $work   = $this->folder('Entregas')->addUploadProfile($this->head)->addApprover($this->plain);
        $this->persist($folder, $work, $this->activity('Entrega', $work), $this->activity('Tarea')->setGeneral(false)->addProfileRestriction($this->head));
        $this->document($folder, 'Acta')->setNextReviewAt(new \DateTimeImmutable('2027-03-01'));
        $this->em->flush();

        $counts = [];
        foreach ([[ProfileAssignmentRow::keyFor($this->head, $this->physics)], null] as $keys) {
            self::getContainer()->get('services_resetter')->reset();
            /** @var DebugDataHolder $holder */
            $holder = self::getContainer()->get('doctrine.debug_data_holder');
            $holder->reset();
            $this->report($keys);
            $counts[] = \count($holder->getData()['default'] ?? []);
        }
        self::assertSame($counts[0], $counts[1]);
    }
}
