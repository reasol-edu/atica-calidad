<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivityCompletion;
use App\Entity\DocumentSection;
use App\Entity\Folder;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\ActivitySubmissionScope;
use App\Entity\EducationalCentre;
use App\Entity\ImprovementActionType;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Service\FindingService;
use App\Tests\Integration\ControllerTestCase;
use App\Twig\Components\MyActivitiesComponent;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class MyActivitiesComponentTest extends ControllerTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;

    /** Cycle key of $activity's occurrence "now" — what a completion made at this point would be stored against. */
    private function cycleKey(Activity $activity): int
    {
        /** @var \App\Service\ActivityDeadlineChecker $deadline */
        $deadline = self::getContainer()->get(\App\Service\ActivityDeadlineChecker::class);

        return $deadline->currentCycleKey($activity);
    }

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function category(EducationalCentre $centre, string $name = 'Categoría'): ActivityCategory
    {
        return (new ActivityCategory())->setEducationalCentre($centre)->setName($name);
    }

    private function activity(ActivityCategory $category, string $title = 'Actividad'): Activity
    {
        return (new Activity())->setCategory($category)->setTitle($title)->setStart(1, 9)->setEnd(30, 9);
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    public function testShowsThePositiveEmptyStateWhenNothingApplies(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('¡Todo al día!', $html);
    }

    public function testFlatViewIsSortedByDeadlineAscendingWithOverdueFirst(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        // Overdue (ended Sep 30) must sort before the still-pending one (ends Nov 30), even
        // though it was persisted second — the whole point of "por fecha límite" as the default.
        $later  = $this->activity($category, 'Vence en noviembre')->setStart(1, 11)->setEnd(30, 11);
        $sooner = $this->activity($category, 'Venció en septiembre')->setStart(1, 9)->setEnd(30, 9);
        $teacher = $this->teacher('docente');
        $this->persist($centre, $category, $later, $sooner, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        $items    = $instance->getFilteredItems();

        self::assertCount(2, $items);
        self::assertSame('Venció en septiembre', $items[0]->activity->getTitle());
        self::assertSame('Vence en noviembre', $items[1]->activity->getTitle());
    }

    public function testSearchFiltersByTitleCategoryAndOwnerLabel(): void
    {
        self::mockTime('2025-09-15 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre, 'Memoria anual');
        $matching = $this->activity($category, 'Otra cosa');
        $other    = $this->activity($this->category($centre, 'Diferente'), 'Cosa distinta');
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $matching, $other->getCategory(), $other, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->set('searchQuery', 'memoria');
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        $items    = $instance->getFilteredItems();

        self::assertCount(1, $items);
        self::assertSame('Otra cosa', $items[0]->activity->getTitle());
    }

    public function testGroupByStatusPutsPendingBeforeCompletedRegardlessOfDeadline(): void
    {
        self::mockTime('2025-09-15 10:00:00');

        $centre     = $this->centre();
        $category   = $this->category($centre);
        $pending    = $this->activity($category, 'Sin completar');
        $completedA = $this->activity($category, 'Completada');
        $teacher    = $this->teacher('docente');
        $this->persist($centre, $category, $pending, $completedA, $teacher, new ActivityCompletion($completedA, $teacher, null, null, $teacher, $this->cycleKey($completedA)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->set('groupBy', 'status');
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        $groups   = $instance->getGroups();

        self::assertCount(2, $groups);
        self::assertSame('Por hacer', $groups[0]['label']);
        self::assertSame('Sin completar', $groups[0]['items'][0]->activity->getTitle());
        self::assertSame('Hechas', $groups[1]['label']);
        self::assertSame('Completada', $groups[1]['items'][0]->activity->getTitle());
    }

    public function testGroupByCategorySplitsItemsAcrossCategoryGroups(): void
    {
        self::mockTime('2025-09-15 10:00:00');

        $centre  = $this->centre();
        $catA    = $this->category($centre, 'Categoría A');
        $catB    = $this->category($centre, 'Categoría B');
        $inA     = $this->activity($catA, 'De A');
        $inB     = $this->activity($catB, 'De B');
        $teacher = $this->teacher('docente');
        $this->persist($centre, $catA, $catB, $inA, $inB, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->set('groupBy', 'category');
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        $groups   = $instance->getGroups();

        self::assertCount(2, $groups);
        $labels = array_column($groups, 'label');
        sort($labels);
        self::assertSame(['Categoría A', 'Categoría B'], $labels);
    }

    public function testStatCountsReflectWhoseMoveItIs(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre    = $this->centre();
        $category  = $this->category($centre);
        $overdue   = $this->activity($category, 'Vencida')->setStart(1, 9)->setEnd(30, 9);
        $open      = $this->activity($category, 'Pendiente')->setStart(1, 10)->setEnd(31, 10);
        $upcoming  = $this->activity($category, 'Próxima')->setStart(1, 11)->setEnd(30, 11);
        $completed = $this->activity($category, 'Completada')->setStart(1, 9)->setEnd(30, 9);
        $teacher   = $this->teacher('docente');
        $this->persist($centre, $category, $overdue, $open, $upcoming, $completed, $teacher, new ActivityCompletion($completed, $teacher, null, null, $teacher, $this->cycleKey($completed)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $html      = (string) $component->render()->crawler()->html();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();

        self::assertSame(4, $instance->getTotal());
        self::assertSame(2, $instance->countInGroup('todo'), 'the overdue one is still to do');
        self::assertSame(1, $instance->getOverdueCount());
        self::assertSame(1, $instance->countInGroup('done'));
        self::assertSame(1, $instance->countInGroup('upcoming'), 'not open yet: not counted as to do');
        self::assertSame(0, $instance->countInGroup('waiting'));
        self::assertStringContainsString('1 vencida', $html);
    }

    public function testOnlyPendingKeepsJustWhatTheTeacherCanActOn(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre    = $this->centre();
        $category  = $this->category($centre);
        $overdue   = $this->activity($category, 'Vencida')->setStart(1, 9)->setEnd(30, 9);
        $pending   = $this->activity($category, 'Pendiente')->setStart(1, 10)->setEnd(31, 10);
        $completed = $this->activity($category, 'Completada')->setStart(1, 9)->setEnd(30, 9);
        $teacher   = $this->teacher('docente');
        $this->persist($centre, $category, $overdue, $pending, $completed, $teacher, new ActivityCompletion($completed, $teacher, null, null, $teacher, $this->cycleKey($completed)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->set('onlyPending', true);
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();

        $titles = array_map(static fn ($i) => $i->activity->getTitle(), $instance->getFilteredItems());
        sort($titles);
        self::assertSame(['Pendiente', 'Vencida'], $titles);

        // The stat tiles stay a fixed overview of everything — only the list itself is filtered.
        self::assertSame(3, $instance->getTotal());
        self::assertSame(1, $instance->countInGroup('done'));
    }

    public function testAStatTileFiltersTheListAndPressingItAgainClearsIt(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre    = $this->centre();
        $category  = $this->category($centre);
        $pending   = $this->activity($category, 'Pendiente')->setStart(1, 10)->setEnd(31, 10);
        $completed = $this->activity($category, 'Completada')->setStart(1, 9)->setEnd(30, 9);
        $teacher   = $this->teacher('docente');
        $this->persist($centre, $category, $pending, $completed, $teacher, new ActivityCompletion($completed, $teacher, null, null, $teacher, $this->cycleKey($completed)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $titles    = static fn (MyActivitiesComponent $c): array => array_map(static fn ($i) => $i->activity->getTitle(), $c->getFilteredItems());

        $component->call('filterByGroup', ['group' => 'done']);
        $html = $component->render()->crawler()->html();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        self::assertSame(['Completada'], $titles($instance));
        self::assertStringContainsString('aria-pressed="true"', $html, 'the picked tile shows it is pressed');
        self::assertSame(1, $instance->countInGroup('todo'), 'the tiles keep counting everything');

        $component->call('filterByGroup', ['group' => 'done']);
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();
        self::assertSame('', $instance->statusFilter);
        self::assertCount(2, $titles($instance));
    }

    public function testAManualActivityCanBeTickedOffFromTheListAndUndone(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category, 'Lectura del plan')->setStart(1, 10)->setEnd(31, 10);
        $teacher  = $this->teacher('docente');
        $year     = (new \App\Entity\AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $year->addTeacher($teacher);
        $this->persist($centre, $year, $category, $activity, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        self::assertCount(1, $component->render()->crawler()->filter('button[data-live-action-param=markDone]'), 'the same shortcut as the dashboard');

        $component->call('markDone', ['activityId' => $activity->getId()->toRfc4122()]);
        $crawler = $component->render()->crawler();
        self::assertCount(0, $crawler->filter('button[data-live-action-param=markDone]'), 'done: nothing left to tick');
        self::assertCount(1, $crawler->filter('button[data-live-action-param=undoDone]'));
        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(ActivityCompletion::class)->findAll());

        $component->call('undoDone');
        $crawler = $component->render()->crawler();
        self::assertCount(1, $crawler->filter('button[data-live-action-param=markDone]'), 'back to do');
        $this->em->clear();
        self::assertCount(0, $this->em->getRepository(ActivityCompletion::class)->findAll());
    }

    public function testAnUnknownGroupFiltersNothing(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $component->call('filterByGroup', ['group' => 'closed']);
        $component->render();
        /** @var MyActivitiesComponent $instance */
        $instance = $component->component();

        self::assertSame('', $instance->statusFilter);
    }

    public function testARowThatHasNotOpenedYetShowsWhenItOpens(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $future   = $this->activity($category, 'Aún no abierta')->setStart(1, 11)->setEnd(30, 11);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $future, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $html      = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Se abre el 01/11/2025', $html);
        self::assertStringContainsString('vence el 30/11/2025', $html);
    }

    public function testEachRowCarriesItsStatusBackgroundColour(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre    = $this->centre();
        $category  = $this->category($centre);
        $overdue   = $this->activity($category, 'Vencida')->setStart(1, 9)->setEnd(30, 9);
        $active    = $this->activity($category, 'En plazo')->setStart(1, 10)->setEnd(31, 10);
        $future    = $this->activity($category, 'Sin empezar')->setStart(1, 11)->setEnd(30, 11);
        $completed = $this->activity($category, 'Hecha')->setStart(1, 9)->setEnd(30, 9);
        $teacher   = $this->teacher('docente');
        $this->persist($centre, $category, $overdue, $active, $future, $completed, $teacher, new ActivityCompletion($completed, $teacher, null, null, $teacher, $this->cycleKey($completed)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $html      = (string) $component->render()->crawler()->html();

        // The hover-* tints are produced only by the row-background macro, not by the stat cards
        // at the top (which use the plain bg-*-50 classes).
        self::assertStringContainsString('hover:bg-red-100', $html);    // overdue
        self::assertStringContainsString('hover:bg-amber-100', $html);  // active
        self::assertStringContainsString('hover:bg-forest-100', $html); // completed
    }

    /** Two owner rows of the same by-profile activity: one expandable "0/2" row, not the activity twice — except where the view groups by exactly what tells them apart. */
    public function testTheObligationsOfOneActivityFoldIntoOneExpandableRow(): void
    {
        self::mockTime('2025-09-10 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta');
        $mate     = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura Matemáticas');
        $info     = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura Informática');
        $folder->addUploadProfile($mate);
        $folder->addUploadProfile($info);
        $activity = $this->activity($category, 'Memoria del departamento')->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $other    = $this->activity($category, 'Otra');
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $section, $folder, $mate, $info, $activity, $other, $teacher,
            new SpecificProfileAssignment($mate, null, $teacher), new SpecificProfileAssignment($info, null, $teacher));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $crawler   = $component->render()->crawler();

        self::assertCount(2, $crawler->filter('ul.rounded-xl > li'), 'one row per activity');
        $folded = $crawler->filter('details');
        self::assertCount(1, $folded);
        self::assertStringContainsString('Memoria del departamento', $folded->filter('summary')->text());
        self::assertStringContainsString('0/2', $folded->filter('summary')->text());
        self::assertStringContainsString('Jefatura Informática', $folded->filter('ul')->text());
        self::assertStringContainsString('Jefatura Matemáticas', $folded->filter('ul')->text());

        $component->call('setGroupBy', ['mode' => 'category']);
        self::assertCount(1, $component->render()->crawler()->filter('details'));

        $component->call('setGroupBy', ['mode' => 'profile']);
        self::assertCount(0, $component->render()->crawler()->filter('details'));
    }

    public function testTheImprovementTasksAreListedWithTheActivitiesByDate(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $year     = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $category = $this->category($centre);
        $teacher  = $this->teacher('docente');
        $year->addTeacher($teacher);
        $first = $this->activity($category, 'Vence en octubre')->setStart(1, 10)->setEnd(10, 10);
        $last  = $this->activity($category, 'Vence en noviembre')->setStart(1, 10)->setEnd(30, 11);
        $this->persist($centre, $year, $category, $teacher, $first, $last);
        $this->loginAs($teacher, $centre);

        /** @var FindingService $findings */
        $findings = self::getContainer()->get(FindingService::class);
        $findings->createPlanAction($centre, $year, $teacher, ImprovementActionType::Improvement, 'Tarea vencida', null, null, $teacher, null, new \DateTimeImmutable('2025-09-20'));
        $findings->createPlanAction($centre, $year, $teacher, ImprovementActionType::Improvement, 'Tarea sin plazo', null, null, $teacher, null, null);
        $findings->createPlanAction($centre, $year, $teacher, ImprovementActionType::Improvement, 'Tarea de octubre', null, null, $teacher, null, new \DateTimeImmutable('2025-10-20'));

        $component = $this->createLiveComponent('MyActivitiesComponent', ['centre' => $centre], $this->client);
        $text      = $component->render()->crawler()->filter('ul')->text();
        $positions = array_map(static fn (string $title): int|false => strpos($text, $title), ['Tarea vencida', 'Vence en octubre', 'Tarea sin plazo', 'Tarea de octubre', 'Vence en noviembre']);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);

        $instance = $component->component();
        self::assertInstanceOf(MyActivitiesComponent::class, $instance);
        self::assertSame(5, $instance->countInGroup('todo'));
        self::assertSame(1, $instance->getOverdueCount());

        $component->set('searchQuery', 'mejora continua');
        $html = $component->render()->toString();
        self::assertStringContainsString('Tarea vencida', $html);
        self::assertStringNotContainsString('Vence en octubre', $html);
    }
}
