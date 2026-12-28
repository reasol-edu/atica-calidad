<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivityCompletion;
use App\Entity\ActivitySubmissionScope;
use App\Entity\AllowedFileFormat;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\GlobalSettingValue;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\DocumentRevisionRepository;
use App\Tests\Integration\ControllerTestCase;
use App\Twig\Components\ActivityBrowserComponent;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class ActivityBrowserComponentTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;
    use \App\Tests\Support\RecordsDeliveries;
    use ClockSensitiveTrait;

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

    private function folder(EducationalCentre $centre): Folder
    {
        $section = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');

        return (new Folder())->setDocumentSection($section)->setName('Carpeta');
    }

    private function activity(ActivityCategory $category, string $title = 'Actividad'): Activity
    {
        return (new Activity())->setCategory($category)->setTitle($title)->setStart(1, 9)->setEnd(30, 6);
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    private function admin(string $username = 'admin'): Teacher
    {
        $teacher = $this->teacher($username);
        $teacher->setAdmin(true);

        return $teacher;
    }

    /** See FolderControllerTest for why this push/save dance is needed between KernelBrowser requests. */
    private function csrfToken(string $id): string
    {
        /** @var \Symfony\Component\HttpFoundation\RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $request      = $this->client->getRequest();
        $requestStack->push($request);
        try {
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }

    private function uploadedFile(string $content, string $originalName = 'archivo.pdf'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'activity_browser_component_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        return new UploadedFile($path, $originalName, 'application/pdf', null, true);
    }

    /** @return array<string, mixed> */
    private function props(TestLiveComponent $component): array
    {
        $value = $component->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value');
        self::assertNotNull($value);

        /** @var array<string, mixed> $props */
        $props = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return $props;
    }

    /** @return list<string> */
    private function stringListProp(TestLiveComponent $component, string $key): array
    {
        $value = $this->props($component)[$key];
        self::assertIsArray($value);

        $strings = [];
        foreach ($value as $item) {
            self::assertIsString($item);
            $strings[] = $item;
        }

        return $strings;
    }

    private function stringProp(TestLiveComponent $component, string $key): string
    {
        $value = $this->props($component)[$key];
        self::assertIsString($value);

        return $value;
    }

    // ── Category navigation / relevance filtering ────────────────────────────

    public function testAllCategoriesAreVisibleByDefault(): void
    {
        $centre  = $this->centre();
        $relevantCategory   = $this->category($centre, 'Relevante');
        // An activity without a folder is always relevant (it's just a manual reminder — no
        // profiles to consult), so the irrelevant category must instead hold an activity whose
        // folder the teacher genuinely has no upload/manage/review profile for.
        $irrelevantCategory = $this->category($centre, 'Irrelevante');
        $folder       = $this->folder($centre);
        $otherFolder  = $this->folder($centre);
        $profile      = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $otherProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Otro perfil');
        $folder->addUploadProfile($profile);
        $otherFolder->addUploadProfile($otherProfile);
        $relevantActivity   = $this->activity($relevantCategory)->setFolder($folder);
        $irrelevantActivity = $this->activity($irrelevantCategory, 'Otra')->setFolder($otherFolder);

        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist(
            $centre, $relevantCategory, $irrelevantCategory,
            $folder->getDocumentSection(), $folder, $profile,
            $otherFolder->getDocumentSection(), $otherFolder, $otherProfile,
            $relevantActivity, $irrelevantActivity, $teacher, $assignment,
        );

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $rendered = $component->render();
        self::assertStringContainsString('Relevante', (string) $rendered->crawler()->html());
        self::assertStringContainsString('Irrelevante', (string) $rendered->crawler()->html());

        $component->call('toggleShowAllProfiles');
        $restricted = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Relevante', $restricted);
        self::assertStringNotContainsString('Irrelevante', $restricted);
    }

    /** Showing everything is the default now; toggling it off is how a teacher narrows the tree down to just their own profiles. */
    public function testTogglingShowAllProfilesOffHidesIrrelevantCategories(): void
    {
        $centre    = $this->centre();
        $category  = $this->category($centre, 'Sin relación conmigo');
        $folder    = $this->folder($centre);
        $profile   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil ajeno');
        $folder->addUploadProfile($profile);
        // A folder-backed activity the stranger holds no profile for — an activity WITHOUT a
        // folder would always be relevant regardless, defeating the point of this test.
        $activity  = $this->activity($category)->setFolder($folder);
        $stranger  = $this->teacher('ajeno');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $stranger);

        $this->loginAs($stranger, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $before = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Sin relación conmigo', $before);

        $component->call('toggleShowAllProfiles');
        $after = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('Sin relación conmigo', $after);
    }

    /** The sidebar ("ÍNDICE") lists the whole category tree, nested, regardless of the current level — unlike getVisibleCategories(), which only lists the current level's children. */
    public function testCategoryTreeListsNestedCategoriesRegardlessOfCurrentLevel(): void
    {
        $centre = $this->centre();
        $root   = $this->category($centre, 'Raíz propia');
        $child  = (new ActivityCategory())->setEducationalCentre($centre)->setName('Hija')->setParent($root);
        $admin  = $this->admin();
        $this->persist($centre, $root, $child, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Raíz propia', $html);
        self::assertStringContainsString('Hija', $html);
    }

    /** With the relevance filter on ("Solo mis perfiles"), the sidebar prunes a category with no relevant activity in itself or any descendant. */
    public function testCategoryTreeIsPrunedWhenRestrictedToOwnProfiles(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Sin relación conmigo');
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil ajeno');
        $folder->addUploadProfile($profile);
        $activity = $this->activity($category)->setFolder($folder);
        $stranger = $this->teacher('ajeno');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $stranger);

        $this->loginAs($stranger, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleShowAllProfiles');

        $html = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('Sin relación conmigo', $html);
    }

    public function testOpenLevelNavigatesIntoACategory(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Programaciones');
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('openLevel', ['id' => $category->getId()->toRfc4122()]);

        self::assertSame($category->getId()->toRfc4122(), $this->stringProp($component, 'currentCategoryId'));
    }

    // ── Browser history (back/forward through categories) ───────────────────

    public function testSyncCategoryFromUrlRestoresACategoryFromTheBrowsersBackForwardButtons(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Programaciones');
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('syncCategoryFromUrl', ['category' => $category->getId()->toRfc4122()]);

        self::assertSame($category->getId()->toRfc4122(), $this->stringProp($component, 'currentCategoryId'));
    }

    public function testSyncCategoryFromUrlWithAnEmptyValueGoesBackToTheRoot(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Programaciones');
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('syncCategoryFromUrl', ['category' => '']);

        self::assertSame('', $this->stringProp($component, 'currentCategoryId'));
    }

    /** A stale or tampered category id in the URL (e.g. from another centre, or since deleted) falls back to the root instead of erroring. */
    public function testSyncCategoryFromUrlWithAnUnknownIdFallsBackToTheRoot(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('syncCategoryFromUrl', ['category' => '00000000-0000-0000-0000-000000000000']);

        self::assertSame('', $this->stringProp($component, 'currentCategoryId'));
    }

    public function testSyncCategoryFromUrlResetsTransientStateLikeOpenLevelDoes(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Programaciones');
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startAddActivity');
        self::assertTrue((bool) $this->props($component)['activityFormOpen']);

        $component->call('syncCategoryFromUrl', ['category' => $category->getId()->toRfc4122()]);

        self::assertFalse((bool) $this->props($component)['activityFormOpen']);
    }

    // ── Activity CRUD ─────────────────────────────────────────────────────────

    public function testSaveActivityCreatesANewActivityWithinTheCurrentCategory(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'             => $centre,
            'initialCategoryId'  => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Nueva actividad')
            ->set('formStartDay', '1')
            ->set('formStartMonth', '9')
            ->set('formEndDay', '30')
            ->set('formEndMonth', '6')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        self::assertSame('Nueva actividad', $created[0]->getTitle());
    }

    public function testSaveActivityRejectsAnEmptyTitle(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', '   ')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        self::assertCount(0, $activities->findByCategory($reloadedCategory));
    }

    public function testSaveActivityRejectsAnInvalidDate(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad')
            ->set('formStartDay', '32')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        self::assertCount(0, $activities->findByCategory($reloadedCategory));
    }

    /**
     * 31 April passed the old 1–31 check and the deadline then fell on 1 May; 29 February would move every non-leap year. The same
     * rule for the dates of each element of the list.
     */
    public function testSaveActivityRejectsADayThatDoesNotExistInItsMonth(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        foreach ([['1', '9', '31', '4'], ['29', '2', '30', '6']] as [$startDay, $startMonth, $endDay, $endMonth]) {
            $component
                ->set('formTitle', 'Actividad')
                ->set('formStartDay', $startDay)->set('formStartMonth', $startMonth)
                ->set('formEndDay', $endDay)->set('formEndMonth', $endMonth)
                ->call('saveActivity');
            self::assertStringContainsString('una fecha que exista todos los años', $component->component()->errors['dates'] ?? '');
        }

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        self::assertCount(0, $activities->findByCategory($reloadedCategory));
    }

    /** Entity-level guard (Activity::setAutoComplete) surfaces as a form validation error, not a 500. */
    public function testSaveActivityRejectsAutoCompleteWithoutAFolder(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formAutoComplete', true)
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        self::assertCount(0, $activities->findByCategory($reloadedCategory), 'autoComplete without a folder must be rejected before ever reaching Activity::setAutoComplete()');
    }

    public function testSaveActivityRejectsARestrictedManualActivityWithoutAnyProfile(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formGeneral', false)
            ->set('formProfileKeys', [])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        self::assertCount(0, $activities->findByCategory($reloadedCategory), 'a restricted activity without any chosen profile must be rejected');
    }

    public function testSaveActivityPersistsProfileRestrictions(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $admin    = $this->admin();
        $this->persist($centre, $category, $profile, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad restringida')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formGeneral', false)
            ->set('formProfileKeys', [$profile->getId()->toRfc4122()])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        self::assertFalse($created[0]->isGeneral());
        self::assertCount(1, $created[0]->getProfileRestrictions());
    }

    public function testSaveActivityRestrictedToAnIntermediateNodeKeepsItAndAppliesToTheLeavesUnderIt(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $root     = (new \App\Entity\ListItem())->setName('Departamento')->setEducationalCentre($centre);
        $fp       = (new \App\Entity\ListItem())->setName('FP')->setEducationalCentre($centre)->setParent($root);
        $infor    = (new \App\Entity\ListItem())->setName('Informática')->setEducationalCentre($centre)->setParent($fp);
        $eso      = (new \App\Entity\ListItem())->setName('ESO/Bach')->setEducationalCentre($centre)->setParent($root);
        $mates    = (new \App\Entity\ListItem())->setName('Matemáticas')->setEducationalCentre($centre)->setParent($eso);
        $jefe     = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura')->setListItem($root);
        $admin    = $this->admin();
        $this->persist($centre, $category, $root, $fp, $infor, $eso, $mates, $jefe, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Solo FP')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formGeneral', false)
            ->set('formProfileKeys', [$jefe->getId()->toRfc4122() . ':' . $fp->getId()->toRfc4122()])
            ->call('saveActivity');

        $this->em->clear();
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        $restriction = $created[0]->getProfileRestrictions()->first();
        self::assertNotFalse($restriction);
        self::assertSame($fp->getId()->toRfc4122(), $restriction->getListItem()?->getId()->toRfc4122());

        $teacherFp  = (new \App\Entity\Teacher(new \App\Entity\PersonName('Ana', 'FP')))->setUsername('ana_fp');
        $teacherEso = (new \App\Entity\Teacher(new \App\Entity\PersonName('Eva', 'ESO')))->setUsername('eva_eso');
        $inforRef   = $this->em->getReference(\App\Entity\ListItem::class, $infor->getId());
        $matesRef   = $this->em->getReference(\App\Entity\ListItem::class, $mates->getId());
        $jefeRef    = $this->em->getReference(SpecificProfile::class, $jefe->getId());
        $this->persist($teacherFp, $teacherEso, new \App\Entity\SpecificProfileAssignment($jefeRef, $inforRef, $teacherFp), new \App\Entity\SpecificProfileAssignment($jefeRef, $matesRef, $teacherEso));

        /** @var \App\Service\ActivityCompletionChecker $checker */
        $checker = self::getContainer()->get(\App\Service\ActivityCompletionChecker::class);
        self::assertTrue($checker->isApplicableToTeacher($teacherFp, $created[0]));
        self::assertFalse($checker->isApplicableToTeacher($teacherEso, $created[0]));
    }

    public function testSaveActivityPersistsAListItemDeadlineOverrideForOneLeafOnly(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $root     = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre);
        $fisica   = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($root);
        $quimica  = (new \App\Entity\ListItem())->setName('Química')->setEducationalCentre($centre)->setParent($root);
        $admin    = $this->admin();
        $this->persist($centre, $category, $root, $fisica, $quimica, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $fisicaId = $fisica->getId()->toRfc4122();
        $component
            ->set('formTitle', 'Actividad con elementos')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formListItemId', $root->getId()->toRfc4122())
            ->set('formOverrideStartDay', [$fisicaId => '1'])
            ->set('formOverrideStartMonth', [$fisicaId => '11'])
            ->set('formOverrideEndDay', [$fisicaId => '30'])
            ->set('formOverrideEndMonth', [$fisicaId => '11'])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        $activity = $created[0];
        self::assertCount(1, $activity->getListItemDeadlines(), 'only Física has an override — Química was left blank');

        $override = $activity->getListItemDeadlines()->first();
        self::assertNotFalse($override);
        self::assertSame('Física', $override->getListItem()->getName());
        self::assertSame([1, 11, 30, 11], [$override->getStartDay(), $override->getStartMonth(), $override->getEndDay(), $override->getEndMonth()]);

        // Reopening the form reloads the override into the per-leaf props.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame('1', $instance->formOverrideStartDay[$fisicaId] ?? null);
        self::assertSame('11', $instance->formOverrideStartMonth[$fisicaId] ?? null);
        // A blank, present key (not an absent one) is what lets the browser's array-prop
        // bracket binding (data-model="...[leafId]") target this leaf at all — see
        // ActivityBrowserComponent::seedOverrideArraysForCurrentListItem().
        $quimicaId = $quimica->getId()->toRfc4122();
        self::assertArrayHasKey($quimicaId, $instance->formOverrideStartDay, 'Química must be addressable even with no override yet');
        self::assertSame('', $instance->formOverrideStartDay[$quimicaId]);
    }

    /**
     * The seeding the browser's array-prop bracket binding depends on (see the test above) must
     * also happen when the list item is picked interactively on an open form, not only when
     * reopening an activity that already has one — otherwise adding a brand new override on a
     * freshly added activity would be unreachable from the browser.
     */
    public function testPickingAListItemSeedsBlankOverrideEntriesForEveryLeaf(): void
    {
        $centre  = $this->centre();
        $root    = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre);
        $fisica  = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($root);
        $admin   = $this->admin();
        $this->persist($centre, $this->category($centre), $root, $fisica, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startAddActivity');

        $component->set('formListItemId', $root->getId()->toRfc4122());

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        $fisicaId = $fisica->getId()->toRfc4122();
        self::assertArrayHasKey($fisicaId, $instance->formOverrideStartDay);
        self::assertSame('', $instance->formOverrideStartDay[$fisicaId]);
    }

    /** @return array{ActivityBrowserComponent|\Symfony\UX\LiveComponent\Test\TestLiveComponent, \App\Entity\ListItem,\App\Entity\ListItem, \App\Entity\ListItem, ActivityCategory, EducationalCentre} */
    private function formWithTwoElements(): array
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $root     = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre);
        $fisica   = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($root);
        $quimica  = (new \App\Entity\ListItem())->setName('Química')->setEducationalCentre($centre)->setParent($root);
        $admin    = $this->admin();
        $this->persist($centre, $category, $root, $fisica, $quimica, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        return [$component, $root, $fisica, $quimica, $category, $centre];
    }

    public function testTheHistoryRecordsTheCreationAndEachChangeWithItsAuthor(): void
    {
        [$component, , , , $category, $centre] = $this->formWithTwoElements();

        $component
            ->set('formTitle', 'Memoria final')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->call('saveActivity');

        $this->em->clear();
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $activity = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloadedCategory)[0];
        $history  = self::getContainer()->get(\App\Repository\ActivityChangeRepository::class);
        self::assertSame(['created'], array_map(static fn (\App\Entity\ActivityChange $c): string => $c->getType(), $history->findByActivity($activity)));

        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        $component->set('formEndDay', '15')->set('formRequired', false)->call('saveActivity');
        // An edit that changes nothing leaves no entry.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        $component->call('saveActivity');

        $this->em->clear();
        $activity = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre))[0];
        $entries  = $history->findByActivity($activity);
        self::assertSame(['updated', 'created'], array_map(static fn (\App\Entity\ActivityChange $c): string => $c->getType(), $entries));
        self::assertSame('admin', $entries[0]->getAuthor()?->getUsername());
        $byField = [];
        foreach ($entries[0]->getChanges() as $change) {
            $byField[$change['field']] = [$change['from'], $change['to']];
        }
        self::assertSame(['1/9 – 30/6', '1/9 – 15/6'], $byField['deadline']);
        self::assertArrayNotHasKey('title', $byField);
    }

    public function testGeneralDeadlineMayBeBlankWhenEveryElementHasItsOwn(): void
    {
        [$component, $root, $fisica, $quimica, $category, $centre] = $this->formWithTwoElements();
        $fId = $fisica->getId()->toRfc4122();
        $qId = $quimica->getId()->toRfc4122();

        $component
            ->set('formTitle', 'Sin plazo general')
            ->set('formListItemId', $root->getId()->toRfc4122())
            ->set('formOverrideStartDay', [$fId => '1', $qId => '1'])
            ->set('formOverrideStartMonth', [$fId => '1', $qId => '10'])
            ->set('formOverrideEndDay', [$fId => '28', $qId => '31'])
            ->set('formOverrideEndMonth', [$fId => '2', $qId => '12'])
            ->call('saveActivity');

        $this->em->clear();
        $reloaded = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloaded);
        $created = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloaded);
        self::assertCount(1, $created);
        // The activity's own dates span the elements': Oct 1 (academic-year first) to Feb 28 (last).
        self::assertSame([1, 10, 28, 2], [$created[0]->getStartDay(), $created[0]->getStartMonth(), $created[0]->getEndDay(), $created[0]->getEndMonth()]);
    }

    public function testGeneralDeadlineIsRequiredWhenSomeElementHasNoneOfItsOwn(): void
    {
        [$component, $root, $fisica] = $this->formWithTwoElements();
        $fId = $fisica->getId()->toRfc4122();

        $component
            ->set('formTitle', 'Plazo a medias')
            ->set('formListItemId', $root->getId()->toRfc4122())
            ->set('formOverrideStartDay', [$fId => '1'])
            ->set('formOverrideStartMonth', [$fId => '1'])
            ->set('formOverrideEndDay', [$fId => '28'])
            ->set('formOverrideEndMonth', [$fId => '2'])
            ->call('saveActivity');

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertArrayHasKey('dates', $instance->errors);
    }

    // ── Editing the folder's profiles from the activity form ────────────────

    public function testPickingAFolderLoadsItsProfilesIntoTheForm(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $folder->addUploadProfile($a)->addResponsibleProfile($b);
        $admin = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $a, $b, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startAddActivity')->set('formFolderId', $folder->getId()->toRfc4122());

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame([$a->getId()->toRfc4122()], $instance->formFolderUploadKeys);
        self::assertSame([$b->getId()->toRfc4122()], $instance->formFolderResponsibleKeys);
        self::assertSame([[]], array_column($instance->circuit, 'keys'));

        $component->set('formFolderId', '');
        self::assertSame([], $component->component()->formFolderUploadKeys);
    }

    public function testSavingAnActivityRewritesItsFolderProfiles(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $folder->addUploadProfile($a);
        $admin = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $a, $b, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->call('startAddActivity')
            ->set('formTitle', 'Memoria')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', $folder->getId()->toRfc4122())
            ->set('formFolderUploadKeys', [$b->getId()->toRfc4122()])
            ->set('circuit', [['type' => 'approve', 'name' => '', 'keys' => [$a->getId()->toRfc4122()], 'scoped' => false, 'preparer' => true]])
            ->call('saveActivity');

        $this->em->clear();
        $reloaded = $this->em->find(Folder::class, $folder->getId());
        self::assertNotNull($reloaded);
        self::assertSame(['Perfil B'], array_map(static fn ($r) => $r->getSpecificProfile()->getName(), $reloaded->getUploadProfiles()->toArray()));
        self::assertSame(['Perfil A'], array_map(static fn ($r) => $r->getSpecificProfile()->getName(), $reloaded->getApprovers()->toArray()));
    }

    /**
     * @return array{\Symfony\UX\LiveComponent\Test\TestLiveComponent, \App\Entity\ListItem, ActivityCategory, EducationalCentre, Folder}
     *         an open activity form on a folder, with the element «Materias» (branches «Ciencias» and «Letras»)
     */
    private function formWithBranches(string $letrasLeaf): array
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $perfil   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura');
        $folder->addUploadProfile($perfil);
        $root     = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre);
        $ciencias = (new \App\Entity\ListItem())->setName('Ciencias')->setEducationalCentre($centre)->setParent($root);
        $letras   = (new \App\Entity\ListItem())->setName('Letras')->setEducationalCentre($centre)->setParent($root);
        $fisica   = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($ciencias);
        $lengua   = (new \App\Entity\ListItem())->setName($letrasLeaf)->setEducationalCentre($centre)->setParent($letras);
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $perfil, $root, $ciencias, $letras, $fisica, $lengua, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->call('startAddActivity')
            ->set('formTitle', 'Memoria')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', $folder->getId()->toRfc4122())
            ->set('formFolderUploadKeys', [$perfil->getId()->toRfc4122()])
            ->set('formListItemId', $root->getId()->toRfc4122());

        return [$component, $root, $category, $centre, $folder];
    }

    /**
     * «Datos de otras entregas»: a model with a table of deliveries asks the activity which activity its rows come from — required,
     * with a warning when that one ends later, refused when it reads this one back —, the view says it, and duplicating copies it.
     */
    public function testATableOfDeliveriesAsksTheActivityWhereItsRowsComeFrom(): void
    {
        [$component, , $category, $centre, $folder] = $this->formWithBranches('Lengua');
        $models  = self::getContainer()->get(\App\Service\Form\FormModelService::class);
        $admin   = $this->em->getRepository(Teacher::class)->findOneBy(['username' => 'admin']);
        $managed = $this->em->find(EducationalCentre::class, $centre->getId());
        $section = $this->em->find(Folder::class, $folder->getId())->getDocumentSection();
        $modelFolder  = (new Folder())->setDocumentSection($section)->setName('Modelos');
        $reviewFolder = (new Folder())->setDocumentSection($section)->setName('Revisiones');
        $this->persist($modelFolder, $reviewFolder);

        $source = $models->create($modelFolder, 'Revisión trimestral PD', null);
        $models->saveDraft($source, ['sections' => [['title' => 'Datos', 'blocks' => [['type' => 'field', 'fieldType' => 'number', 'name' => 'horas', 'label' => 'Horas']]]]], $source->getDraftVersion(), $admin);
        $models->sendToReview($source, $admin, null);
        $table  = \App\Service\Form\FormDefinition::newKey();
        $target = $models->create($modelFolder, 'Informe de evaluación', null);
        $models->saveDraft($target, ['sections' => [['title' => 'Resultados', 'blocks' => [['key' => $table, 'type' => 'table', 'mode' => 'delivered', 'label' => 'Resultados de las materias', 'sourceModel' => $source->getId()->toRfc4122(), 'columns' => [['label' => 'Horas', 'fieldType' => 'number', 'sourceField' => 'horas']]]]]]], $target->getDraftVersion(), $admin);
        $models->sendToReview($target, $admin, null);

        $reviews = (new Activity())->setCategory($this->em->find(ActivityCategory::class, $category->getId()))->setTitle('Revisión trimestral PD – 1.er trimestre')->setStart(1, 9)->setEnd(15, 7)->setFolder($reviewFolder)->setFormModel($source);
        $this->persist($reviews);
        self::assertNotNull($managed);

        $component->set('formModelId', $target->getId()->toRfc4122());
        $section = $component->render()->crawler()->filter('[data-testid="delivery-sources"]');
        self::assertStringContainsString('«Resultados de las materias» (sección «Resultados») sale de la actividad:', $section->text());
        self::assertStringContainsString('Revisión trimestral PD – 1.er trimestre · vence el 15/07', $section->text());

        $component->call('saveActivity');
        self::assertSame('Elige de qué actividad salen los datos de «Resultados de las materias».', $component->component()->errors['delivery_' . $table] ?? null);

        $component->set('formDeliverySources', [$table => $reviews->getId()->toRfc4122()]);
        self::assertStringContainsString('La actividad de origen vence después que esta', $component->render()->crawler()->filter('[data-testid="delivery-sources"]')->text(), 'it ends on 15/07, this one on 30/06');
        // Later or not goes by the day the centre's year starts, as everywhere else: on 15 September, unless it is set to another.
        $late = static fn (): bool => str_contains($component->render()->crawler()->filter('[data-testid="delivery-sources"]')->text(), 'La actividad de origen vence después que esta');
        $component->set('formEndDay', '10')->set('formEndMonth', '9');
        self::assertFalse($late(), '10 September is the end of the year');
        $component->set('formEndDay', '20');
        self::assertTrue($late(), '20 September is the beginning');
        // Within a request the settings, and the day they give, are read once.
        $forget = static function (): void {
            self::getContainer()->get(\App\Service\AppSettings::class)->invalidate();
            self::getContainer()->get(\App\Service\ActivityDeadlineChecker::class)->reset();
        };
        $july = (new \App\Entity\SettingDefinition())->setKey(\App\Service\ActivityDeadlineChecker::START_DATE_SETTING)->setType(\App\Entity\SettingType::DayMonth)->setDefaultValue('07-01')->setGlobalScope(true)->setCentreScope(true);
        $this->persist($july);
        $forget();
        $component->set('formEndDay', '21');
        self::assertFalse($late(), 'with the year starting in July, 15 July is before 21 September');
        $component->set('formEndDay', '30')->set('formEndMonth', '6');
        self::assertFalse($late(), 'and before 30 June, the last day');
        $component->set('formEndDay', '10')->set('formEndMonth', '7');
        self::assertTrue($late(), 'but after 10 July');
        $component->set('formEndDay', '30')->set('formEndMonth', '6');
        $this->em->remove($this->em->getRepository(\App\Entity\SettingDefinition::class)->findOneBy(['key' => \App\Service\ActivityDeadlineChecker::START_DATE_SETTING]) ?? $july);
        $this->em->flush();
        $forget();
        $component->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $report = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Memoria']);
        self::assertNotNull($report);
        self::assertSame($reviews->getId()->toRfc4122(), $report->getDeliverySource($table)?->getId()->toRfc4122());

        // Reopened, it shows as saved.
        $component->call('startEditActivity', ['id' => $report->getId()->toRfc4122()]);
        self::assertSame([$table => $reviews->getId()->toRfc4122()], $component->component()->formDeliverySources);

        // The reviews reading the report would be a circle: refused.
        $reviewsManaged = $this->em->find(Activity::class, $reviews->getId());
        $reviewsManaged->setDeliverySource($table, $this->em->find(Activity::class, $report->getId()));
        $this->em->flush();
        $component->call('saveActivity');
        self::assertSame('No puede salir de «Revisión trimestral PD – 1.er trimestre»: esa actividad ya lee los datos de esta.', $component->component()->errors['delivery_' . $table] ?? null);
        $reviewsManaged = $this->em->find(Activity::class, $reviews->getId());
        $reviewsManaged->setDeliverySource($table, null);
        $this->em->flush();

        // Duplicating copies the choice.
        $component->call('duplicateActivity', ['id' => $report->getId()->toRfc4122()]);
        $copy = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Copia de Memoria']) ?? array_values(array_filter($this->em->getRepository(Activity::class)->findAll(), static fn (Activity $a): bool => str_contains($a->getTitle(), 'Memoria') && !$a->getId()->equals($report->getId())))[0] ?? null;
        self::assertNotNull($copy);
        self::assertSame($reviews->getId()->toRfc4122(), $copy->getDeliverySource($table)?->getId()->toRfc4122());
    }

    /**
     * «Una entrega por»: a list added from the form multiplies the submissions (free: every element, all its values), the one that marks
     * the dates turns the dates table into one row per value, saving keeps it, duplicating copies it, and once there is a delivery this
     * year how the submissions are split can no longer change.
     */
    public function testTheFormMultipliesTheSubmissionsByAListWithItsOwnDatesPerValue(): void
    {
        [$component, , $category, $centre, $folder] = $this->formWithBranches('Lengua');
        $managed = $this->em->find(EducationalCentre::class, $centre->getId());
        self::assertNotNull($managed);
        $evals  = (new \App\Entity\ListItem())->setName('Evaluación')->setEducationalCentre($managed);
        $first  = (new \App\Entity\ListItem())->setName('1ª')->setEducationalCentre($managed)->setParent($evals)->setPosition(0);
        $second = (new \App\Entity\ListItem())->setName('2ª')->setEducationalCentre($managed)->setParent($evals)->setPosition(1);
        $this->persist($evals, $first, $second);
        $this->em->clear();
        self::getContainer()->get(\App\Repository\ListItemRepository::class)->reset();

        $component->call('toggleAdvanced');
        self::assertStringContainsString('Se pedirán 2 entregas', $component->render()->toString());
        $component->set('formDimensionToAdd', $evals->getId()->toRfc4122());
        self::assertSame([$evals->getId()->toRfc4122()], $component->component()->formDimensionIds);
        $html = $component->render()->toString();
        self::assertStringContainsString('Se pedirán 4 entregas (de 2 elementos de la lista)', $html, 'Física and Lengua, each in the 1ª and the 2ª');
        self::assertStringContainsString('Todos sus elementos', $html, 'not associated with «Materias»: a free list');

        // Marked by mistake and back: «Ninguna» returns the dates to the elements.
        $component->set('formDatedDimensionId', $evals->getId()->toRfc4122());
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="dimension-dated-none"]'));
        $component->set('formDatedDimensionId', '');
        self::assertStringNotContainsString('Fechas de cada «Evaluación»', $component->render()->toString());
        $component->set('formDatedDimensionId', $evals->getId()->toRfc4122());
        $dates = $component->render()->crawler()->filter('[id^="activity-form-deadlines-"]');
        self::assertStringContainsString('Fechas de cada «Evaluación»', $dates->text());
        self::assertStringContainsString('1ª', $dates->text());
        $component
            ->set('formOverrideStartDay', [$first->getId()->toRfc4122() => '1', $second->getId()->toRfc4122() => '1'])
            ->set('formOverrideStartMonth', [$first->getId()->toRfc4122() => '12', $second->getId()->toRfc4122() => '3'])
            ->set('formOverrideEndDay', [$first->getId()->toRfc4122() => '20', $second->getId()->toRfc4122() => '20'])
            ->set('formOverrideEndMonth', [$first->getId()->toRfc4122() => '12', $second->getId()->toRfc4122() => '3'])
            ->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $activity = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Memoria']);
        self::assertNotNull($activity);
        self::assertCount(1, $activity->getDimensions());
        self::assertTrue($activity->getDatedDimension()?->getList()->getId()->equals($evals->getId()));
        self::assertSame(20, $activity->getDeadlineOverride($this->em->find(\App\Entity\ListItem::class, $first->getId()))?->getEndDay());
        /** @var \App\Service\ActivitySubmissionSlotBuilder $slots */
        $slots = self::getContainer()->get(\App\Service\ActivitySubmissionSlotBuilder::class);
        self::assertSame(['Ciencias › Física · 1ª', 'Ciencias › Física · 2ª', 'Letras › Lengua · 1ª', 'Letras › Lengua · 2ª'], array_map(static fn ($s): string => $s->displayName, $slots->buildSlots($activity)));

        // Reopened, as saved; duplicated, the same.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        self::assertSame([$evals->getId()->toRfc4122()], $component->component()->formDimensionIds);
        self::assertSame($evals->getId()->toRfc4122(), $component->component()->formDatedDimensionId);
        $component->call('duplicateActivity', ['id' => $activity->getId()->toRfc4122()]);
        $copy = array_values(array_filter($this->em->getRepository(Activity::class)->findAll(), static fn (Activity $a): bool => str_contains($a->getTitle(), 'Memoria') && !$a->getId()->equals($activity->getId())))[0] ?? null;
        self::assertNotNull($copy);
        self::assertNotNull($copy->getDatedDimension());
        self::assertNotNull($copy->getDeadlineOverride($this->em->find(\App\Entity\ListItem::class, $second->getId())));

        // A draft this year: how the submissions are split can no longer change; the dates can.
        $managedActivity = $this->em->find(Activity::class, $activity->getId());
        self::assertNotNull($managedActivity);
        $slot = $slots->buildSlots($managedActivity)[0];
        /** @var \App\Service\ActivityDeadlineChecker $deadline */
        $deadline = self::getContainer()->get(\App\Service\ActivityDeadlineChecker::class);
        $model    = self::getContainer()->get(\App\Service\Form\FormModelService::class);
        $admin    = $this->em->getRepository(Teacher::class)->findOneBy(['username' => 'admin']);
        self::assertNotNull($admin);
        $modelFolder = (new Folder())->setDocumentSection($this->em->find(Folder::class, $folder->getId())?->getDocumentSection())->setName('Modelos');
        $this->persist($modelFolder);
        $form = $model->create($modelFolder, 'Revisión', null);
        $model->saveDraft($form, ['sections' => [['title' => 'Datos', 'blocks' => [['type' => 'field', 'fieldType' => 'text', 'name' => 'nota', 'label' => 'Nota']]]]], $form->getDraftVersion(), $admin);
        $model->sendToReview($form, $admin, null);
        $revision = self::getContainer()->get(\App\Repository\FormModelRevisionRepository::class)->findInForce($form);
        self::assertNotNull($revision);
        $identity = self::getContainer()->get(\App\Service\ActivitySlots::class)->findOrCreate($managedActivity, $slot, $deadline->currentCycleKey($managedActivity));
        $this->persist(new \App\Entity\FormSubmission($managedActivity, $identity, $revision, []));

        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="dimensions-locked"]'));
        $component->call('removeFormDimension', ['id' => $evals->getId()->toRfc4122()])->call('saveActivity');
        self::assertStringContainsString('no se puede cambiar cómo se reparten', $component->component()->errors['dimensions'] ?? '');

        // Nor who each submission is owed by: every one already recorded would stop being found.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        $component->set('formScope', 'individual')->call('saveActivity');
        self::assertStringContainsString('no se puede cambiar el ámbito de entrega', $component->component()->errors['scope'] ?? '');
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="scope-locked"]'));
        $this->em->clear();
        self::assertSame(\App\Entity\ActivitySubmissionScope::ByProfile, $this->em->find(Activity::class, $activity->getId())?->getSubmissionScope());
        unset($category);
    }

    /** With a catalogue element, the form offers the two ways of naming the document, each explained with a real example. */
    public function testTheFormOffersToNameTheDocumentWithTheFullPathOrTheLeafOnly(): void
    {
        [$component] = $this->formWithBranches('Lengua');
        $component->call('toggleAdvanced');
        $crawler = $component->render()->crawler();

        $mode = $crawler->filter('[id^="activity-form-name-mode-"]');
        self::assertCount(1, $mode);
        self::assertStringContainsString('La ruta completa', $mode->text());
        self::assertStringContainsString('Solo el último nombre', $mode->text());
        self::assertCount(2, $mode->filter('input[type="radio"][name="activity_name_full_path"]'));
        self::assertCount(1, $mode->filter('input[type="radio"][value="1"][checked]'), 'the full path is the default');
        self::assertStringContainsString('«Ciencias › Física»', $mode->text(), 'a real example of the full path');
        self::assertStringContainsString('«Física»', $mode->text(), 'and of the leaf alone');

        self::assertCount(0, $crawler->filter('[data-testid="name-mode-same"]'), 'the two ways differ for this element');

        // An element whose leaves hang straight from it: both ways read the same, and the form says so.
        $ciencias = $this->em->getRepository(\App\Entity\ListItem::class)->findOneBy(['name' => 'Ciencias']);
        self::assertNotNull($ciencias);
        $component->set('formListItemId', $ciencias->getId()->toRfc4122());
        self::assertCount(1, $component->render()->crawler()->filter('[data-testid="name-mode-same"]'));

        // Without a catalogue element there is no leaf to name after: no option.
        $component->set('formListItemId', '');
        self::assertCount(0, $component->render()->crawler()->filter('[id^="activity-form-name-mode-"]'));
    }

    public function testTheActivityIsSavedWithTheChosenNamingAndTheDocumentNamePreviewFollowsIt(): void
    {
        [$component, , $category, $centre] = $this->formWithBranches('Lengua');
        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertStringContainsString('Ciencias › Física', (string) $instance->getSubmissionNamePreview());

        $component->set('formNameFullPath', false);
        self::assertStringNotContainsString('›', (string) $component->component()->getSubmissionNamePreview(), 'the preview names the leaf alone');
        $component->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $this->em->clear();
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $activity = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloadedCategory)[0];
        self::assertFalse($activity->isSubmissionNameFullPath());

        // Reopening the form shows it as it was saved.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        self::assertFalse($component->component()->formNameFullPath);
    }

    /** Two leaves called «Física» would be one submission: leaf-only naming is refused, the full path is fine. */
    public function testLeafOnlyNamingIsRefusedWhenTwoLeavesShareAName(): void
    {
        [$component, , $category, $centre] = $this->formWithBranches('Física');
        $component->set('formNameFullPath', false)->call('saveActivity');

        $errors = $component->component()->errors;
        self::assertArrayHasKey('nameFullPath', $errors);
        self::assertStringContainsString('Física', $errors['nameFullPath']);
        self::assertCount(0, $this->em->getRepository(Activity::class)->findAll(), 'nothing saved');

        $component->set('formNameFullPath', true)->call('saveActivity');
        self::assertSame([], $component->component()->errors);
        self::assertCount(1, $this->em->getRepository(Activity::class)->findAll());
    }

    /** Changing only the naming of an activity that already has deliveries renames them, so their rows keep finding them. */
    public function testSavingAnotherNamingRenamesTheDeliveriesAlreadyMade(): void
    {
        [$component, , $category, $centre, $folder] = $this->formWithBranches('Lengua');
        $component->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $managedFolder = $this->em->find(Folder::class, $folder->getId());
        self::assertNotNull($managedFolder);
        $managedCategory = $this->em->find(ActivityCategory::class, $category->getId());
        self::assertNotNull($managedCategory);
        $activity = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($managedCategory)[0];
        $slots    = self::getContainer()->get(\App\Service\ActivitySubmissionSlotBuilder::class)->buildSlots($activity);
        $slot     = array_values(array_filter($slots, static fn ($s): bool => $s->nameListItem?->getName() === 'Física'))[0];
        $document = new Document($managedFolder, 'Ciencias › Física');
        $document->setUploadProfile($slot->profile, $slot->listItem);
        $this->deliverForSlot($document, $activity, $slot);
        $this->persist($document);

        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()])->set('formNameFullPath', false)->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $this->em->clear();
        self::assertSame('Física', $this->em->find(Document::class, $document->getId())?->getName());
        self::assertFalse($this->em->find(Activity::class, $activity->getId())?->isSubmissionNameFullPath());
        self::assertNotNull($centre);
    }

    /** The box «Los docentes asociados a cada elemento también lo entregan»: only with a catalogue element and a shared delivery, off by default. */
    public function testTheFormOffersTheTeachersBoxOnlyWithACatalogueElement(): void
    {
        [$component] = $this->formWithBranches('Lengua');
        $component->call('toggleAdvanced');
        $box = static fn ($component) => $component->render()->crawler()->filter('[id^="activity-form-teachers-deliver-"]');

        self::assertCount(1, $box($component));
        self::assertStringContainsString('Los docentes asociados a cada elemento también lo entregan', $box($component)->text());
        self::assertStringContainsString('verá su entrega en «Mis actividades»', $box($component)->text());
        self::assertCount(0, $box($component)->filter('input[type="checkbox"][checked]'), 'off by default');

        $component->set('formScope', 'individual');
        self::assertStringContainsString('cada docente asociado a un elemento entrega la suya', $box($component)->text(), 'individual: each teacher their own');
        $component->set('formScope', 'by_profile')->set('formListItemId', '');
        self::assertCount(0, $box($component), 'without a catalogue element there is no element to teach');
    }

    public function testTheSummaryCountsTheElementsWithoutATeacherOnlyWithTheBoxChecked(): void
    {
        [$component, , , $centre] = $this->formWithBranches('Lengua');
        self::assertStringNotContainsString('sin docente', (string) $component->component()->getFormSummary());

        $component->set('formTeachersDeliver', true);
        self::assertStringContainsString('(de 2 elementos de la lista) · 2 sin docente asociado.', (string) $component->component()->getFormSummary());

        // One of the two gets a teacher in the course.
        $managedCentre = $this->em->find(EducationalCentre::class, $centre->getId());
        self::assertNotNull($managedCentre);
        $year    = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($managedCentre);
        $teacher = (new Teacher(new PersonName('Noelia', 'Bravo')))->setUsername('n.bravo');
        $teacher->addAcademicYear($year);
        $managedCentre->setActiveAcademicYear($year);
        $fisica = $this->em->getRepository(\App\Entity\ListItem::class)->findOneBy(['name' => 'Física']);
        self::assertNotNull($fisica);
        $fisica->addTeacher($teacher);
        $this->persist($year, $teacher);

        self::assertStringContainsString('· 1 sin docente asociado.', (string) $component->component()->getFormSummary());
    }

    public function testTheTeachersBoxIsSavedDuplicatedAndRecordedInTheHistory(): void
    {
        [$component, , $category] = $this->formWithBranches('Lengua');
        $component->set('formTeachersDeliver', true)->call('saveActivity');
        self::assertSame([], $component->component()->errors);

        $activity = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Memoria']);
        self::assertNotNull($activity);
        self::assertTrue($activity->isTeachersDeliver());

        // Reopened, it shows as saved; edited off, the history says so.
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        self::assertTrue($component->component()->formTeachersDeliver);
        $component->set('formTeachersDeliver', false)->call('saveActivity');
        self::assertFalse($this->em->find(Activity::class, $activity->getId())?->isTeachersDeliver());
        $changes = $this->em->getRepository(\App\Entity\ActivityChange::class)->findAll();
        $fields  = [];
        foreach ($changes as $change) {
            foreach ($change->getChanges() as $entry) {
                $fields[] = $entry['field'];
            }
        }
        self::assertContains('teachers_deliver', $fields);

        // Duplicating copies it.
        $this->em->find(Activity::class, $activity->getId())?->setTeachersDeliver(true);
        $this->em->flush();
        $component->call('duplicateActivity', ['id' => $activity->getId()->toRfc4122()]);
        $copies = array_values(array_filter(
            $this->em->getRepository(Activity::class)->findAll(),
            static fn (Activity $a): bool => $a->getId()->toRfc4122() !== $activity->getId()->toRfc4122(),
        ));
        self::assertCount(1, $copies);
        self::assertTrue($copies[0]->isTeachersDeliver());
        self::assertNotNull($category);
    }

    public function testTheTeachersBoxIsKeptWithAnIndividualDeliveryAndLostWithoutAnElement(): void
    {
        [$component] = $this->formWithBranches('Lengua');
        $component->set('formTeachersDeliver', true)->set('formScope', 'individual')->call('saveActivity');
        self::assertSame([], $component->component()->errors);
        $activity = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Memoria']);
        self::assertNotNull($activity);
        self::assertTrue($activity->isTeachersDeliver(), 'individual: each teacher of an element delivers their own');

        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);
        $component->set('formListItemId', '')->call('saveActivity');
        self::assertFalse($this->em->find(Activity::class, $activity->getId())?->isTeachersDeliver(), 'without an element there is nobody teaching it');
    }

    /** The form opens with what every activity needs; the rest waits in the advanced options. */
    public function testTheFormAsksForTheBasicsAndLeavesTheRestToTheAdvancedOptions(): void
    {
        [$component] = $this->formWithBranches('Lengua');
        $basics   = ['formTitle', 'formStartDay', 'formEndMonth', 'formWithSubmissions', 'formFolderId', 'formModelId', 'formFolderUploadKeys', 'formScope'];
        $advanced = ['formStartDateEnforced', 'formEndDateEnforced', 'formListItemId', 'formDimensionToAdd', 'formSubmissionPrefix', 'formRequired', 'formAutoComplete', 'relatedDocumentSearchQuery', 'circuit.0.keys', 'formHidden'];
        $fields   = static fn (array $names): array => array_values(array_filter($names, static fn (string $name): bool => $component->render()->crawler()->filter(sprintf('[data-model$="%s"]', $name))->count() > 0));

        self::assertSame($basics, $fields($basics));
        self::assertSame([], $fields($advanced));

        $component->call('toggleAdvanced');
        self::assertSame($basics, $fields($basics));
        self::assertSame($advanced, $fields($advanced));
        $html = $component->render()->toString();
        self::assertLessThan(strpos($html, 'name="activity_auto_complete"'), strpos($html, 'name="activity_required"'), 'Completado sits under Obligatoriedad');
    }

    public function testAReminderAsksWhoOnlyWhenItIsNotForEverybody(): void
    {
        [$component] = $this->formWithBranches('Lengua');
        $component->set('formWithSubmissions', false);
        self::assertStringNotContainsString('name="activity_scope"', $component->render()->toString());

        $component->set('formGeneral', false);
        self::assertSame(2, substr_count($component->render()->toString(), 'name="activity_scope"'));

        $component->set('formGeneral', true)->call('toggleAdvanced');
        self::assertSame(2, substr_count($component->render()->toString(), 'name="activity_scope"'), 'with the advanced options');
    }

    /** What the closed block would hide opens it: an error inside it, or an activity that uses something of it. */
    public function testTheAdvancedOptionsOpenByThemselvesWhenTheyMatter(): void
    {
        [$component] = $this->formWithBranches('Física');
        $component->set('formNameFullPath', false)->call('saveActivity');
        self::assertArrayHasKey('nameFullPath', $component->component()->errors);
        self::assertTrue($component->component()->advancedOpen);

        $component->set('formNameFullPath', true)->set('formListItemId', '')->call('saveActivity');
        self::assertSame([], $component->component()->errors);
        $activity = $this->em->getRepository(Activity::class)->findOneBy(['title' => 'Memoria']);
        self::assertNotNull($activity);
        $id = $activity->getId()->toRfc4122();
        $component->call('startEditActivity', ['id' => $id]);
        self::assertFalse($component->component()->advancedOpen, 'only basics in use');

        $component->set('formRequired', false)->call('saveActivity')->call('startEditActivity', ['id' => $id]);
        self::assertTrue($component->component()->advancedOpen);
    }

    public function testTheFormPreviewsTheDownloadNameOfAnExampleSubmission(): void
    {
        self::mockTime('2025-10-10 10:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $a, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->call('startAddActivity')
            ->set('formTitle', 'Memoria')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6');

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertNull($instance->getSubmissionNamePreview(), 'a manual activity has no submissions');

        $component->set('formFolderId', $folder->getId()->toRfc4122())->set('formFolderUploadKeys', [$a->getId()->toRfc4122()]);
        self::assertSame('2025-2026 - Memoria - Perfil A.pdf', $component->component()->getSubmissionNamePreview());

        $component->set('formSubmissionPrefix', 'Mem');
        self::assertSame('2025-2026 - Mem - Perfil A.pdf', $component->component()->getSubmissionNamePreview());

        $component->set('formSubmissionPrefix', '-');
        self::assertSame('2025-2026 - Perfil A.pdf', $component->component()->getSubmissionNamePreview());

        $component->set('formScope', 'individual');
        self::assertStringStartsWith('2025-2026 - Perfil A - ', (string) $component->component()->getSubmissionNamePreview());
    }

    public function testSwitchingToAManualActivityDropsTheFolderAndWarnsOfDiscardedProfileEdits(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $folder->addUploadProfile($a);
        $admin = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $a, $b, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startAddActivity')->set('formWithSubmissions', true)->set('formFolderId', $folder->getId()->toRfc4122());

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertTrue($instance->formWithSubmissions);
        self::assertSame('', $instance->folderProfilesNotice);

        // An unsaved edit to the folder's profiles, then the activity becomes a manual one.
        $component->set('formFolderUploadKeys', [$b->getId()->toRfc4122()])->set('formWithSubmissions', false);
        $instance = $component->component();
        self::assertSame('', $instance->formFolderId);
        self::assertSame([], $instance->formFolderUploadKeys);
        self::assertNotSame('', $instance->folderProfilesNotice);
    }

    public function testASubmissionActivityWithoutAFolderIsRejected(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->call('startAddActivity')
            ->set('formTitle', 'Memoria')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formWithSubmissions', true)
            ->call('saveActivity');

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertArrayHasKey('folder', $instance->errors);
        self::assertSame(1, $instance->saveAttempt);
    }

    public function testTheFormSummarisesHowManySubmissionsItWillAskFor(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $a, $b, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startAddActivity');
        self::assertStringContainsString('todo el profesorado', (string) $component->component()->getFormSummary());

        $component->set('formWithSubmissions', true);
        self::assertNull($component->component()->getFormSummary(), 'nothing to say until a folder is picked');

        $component->set('formFolderId', $folder->getId()->toRfc4122());
        self::assertStringContainsString('ninguna entrega', (string) $component->component()->getFormSummary());

        $component->set('formFolderUploadKeys', [$a->getId()->toRfc4122(), $b->getId()->toRfc4122()]);
        self::assertStringContainsString('2 entregas', (string) $component->component()->getFormSummary());
    }

    public function testTheListItemPickerFollowsTheTreeOrder(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        // Positions are per level, so a flat sort by position interleaves the lists and their children.
        $b  = (new \App\Entity\ListItem())->setName('Cursos')->setEducationalCentre($centre)->setPosition(1);
        $a  = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre)->setPosition(0);
        $a2 = (new \App\Entity\ListItem())->setName('Química')->setEducationalCentre($centre)->setParent($a)->setPosition(1);
        $a1 = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($a)->setPosition(0);
        $b1 = (new \App\Entity\ListItem())->setName('1º ESO')->setEducationalCentre($centre)->setParent($b)->setPosition(0);
        $admin = $this->admin();
        $this->persist($centre, $category, $a, $b, $a1, $a2, $b1, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame(
            ['Materias', 'Física', 'Química', 'Cursos', '1º ESO'],
            array_map(static fn (\App\Entity\ListItem $i): string => $i->getName(), $instance->getAvailableListItems()),
        );
    }

    public function testDuplicatingAnActivityCopiesItHiddenAndWithoutItsFolder(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $original = $this->activity($category, 'Memoria')->setFolder($folder)->setRequired(false);
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $original, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('duplicateActivity', ['id' => $original->getId()->toRfc4122()]);

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloaded   = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloaded);
        $all = $activities->findByCategory($reloaded, true);
        self::assertCount(2, $all);
        $copy = array_values(array_filter($all, static fn (Activity $a): bool => $a->getTitle() !== 'Memoria'))[0];
        self::assertSame('Memoria (copia)', $copy->getTitle());
        self::assertTrue($copy->isHidden());
        self::assertFalse($copy->isRequired());
        self::assertNull($copy->getFolder());
    }

    // ── Creating a folder inline from the activity form ─────────────────────

    public function testCreateFolderForActivityCreatesAndSelectsANewFolder(): void
    {
        $centre  = $this->centre();
        $section = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $admin   = $this->admin();
        $this->persist($centre, $this->category($centre), $section, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startAddActivity');

        $component
            ->call('startCreateFolder')
            ->set('newFolderName', 'Programaciones')
            ->set('newFolderSectionId', $section->getId()->toRfc4122())
            ->call('createFolderForActivity');

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertFalse($instance->creatingFolder);
        self::assertNotSame('', $instance->formFolderId);

        $this->em->clear();
        /** @var \App\Repository\FolderRepository $folders */
        $folders = self::getContainer()->get(\App\Repository\FolderRepository::class);
        $created = $folders->findAllByCentre($centre);
        self::assertCount(1, $created);
        self::assertSame('Programaciones', $created[0]->getName());
        self::assertSame($section->getId()->toRfc4122(), $created[0]->getDocumentSection()->getId()->toRfc4122());
        self::assertSame($created[0]->getId()->toRfc4122(), $instance->formFolderId);
        self::assertNull($created[0]->getActivity(), 'not linked to the activity until saveActivity() persists it');
    }

    public function testCreateFolderForActivityRequiresNameAndSection(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $this->persist($centre, $this->category($centre), $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startAddActivity');
        $component->call('startCreateFolder');

        $component->call('createFolderForActivity');

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertArrayHasKey('newFolder', $instance->errors);
        self::assertTrue($instance->creatingFolder, 'the panel stays open so the error is visible');

        /** @var \App\Repository\FolderRepository $folders */
        $folders = self::getContainer()->get(\App\Repository\FolderRepository::class);
        self::assertSame([], $folders->findAllByCentre($centre));
    }

    public function testCreateFolderForActivityIsDeniedWithoutResponsibilitiesPermission(): void
    {
        $centre  = $this->centre();
        $section = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $teacher = $this->teacher('docente');
        $this->persist($centre, $this->category($centre), $section, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('startCreateFolder');
    }

    public function testSaveActivityCanHideAnActivity(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->set('formTitle', 'Reservada')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formHidden', true)
            ->call('saveActivity');

        $this->em->clear();
        $reloaded = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloaded);
        $created = self::getContainer()->get(\App\Repository\ActivityRepository::class)->findByCategory($reloaded, true);
        self::assertCount(1, $created);
        self::assertTrue($created[0]->isHidden());
    }

    public function testHiddenActivitiesAreOnlyListedForWhoCanEditActivities(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $shown    = $this->activity($category, 'Visible');
        $hidden   = $this->activity($category, 'Oculta')->setHidden(true);
        $admin    = $this->admin();
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $shown, $hidden, $admin, $teacher);
        $params = ['centre' => $centre, 'initialCategoryId' => $category->getId()->toRfc4122()];
        $titles = static fn (ActivityBrowserComponent $c): array => array_map(static fn (Activity $a): string => $a->getTitle(), $c->getVisibleActivities());

        $this->loginAs($admin, $centre);
        /** @var ActivityBrowserComponent $asAdmin */
        $asAdmin = $this->createLiveComponent('ActivityBrowserComponent', $params, $this->client)->component();
        self::assertSame(['Visible', 'Oculta'], $titles($asAdmin));

        $this->loginAs($teacher, $centre);
        /** @var ActivityBrowserComponent $asTeacher */
        $asTeacher = $this->createLiveComponent('ActivityBrowserComponent', $params, $this->client)->component();
        self::assertSame(['Visible'], $titles($asTeacher));
    }

    public function testActivityCrudActionsAreDeniedWithoutResponsibilitiesPermission(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('startAddActivity');
    }

    public function testDeleteActivityMovesItToTheTrash(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('deleteActivity', ['id' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        self::assertNull($activities->findById($activityId));
        $trashed = $activities->findTrashedByIdAndCentre($activityId, $centre);
        self::assertNotNull($trashed, 'hidden, not gone: it waits in the trash');
        self::assertSame('admin, Nombre', $trashed->getDeletedByName());
    }

    // ── Related documents ─────────────────────────────────────────────────────

    private function documentWithActiveRevision(Folder $folder, string $name, Teacher $uploader): Document
    {
        $document = new Document($folder, $name);
        $file     = new DocumentFile(hash('sha256', $name . random_int(1, PHP_INT_MAX)), $name, 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $uploader);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);
        $this->em->persist($file);
        $this->em->persist($revision);

        return $document;
    }

    public function testSaveActivityAttachesDocumentsStagedInFormRelatedDocumentIds(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Norma de convivencia', $admin);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document);

        // One still being written, never published: its id sent by hand is not linked.
        $unpublished = new \App\Entity\Document($folder, 'Borrador');
        $this->persist($unpublished, new \App\Entity\DocumentDraft($unpublished, '<p>x</p>', null, $admin));

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formRelatedDocumentIds', [$document->getId()->toRfc4122(), $unpublished->getId()->toRfc4122()])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities        = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory  = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        self::assertCount(1, $created[0]->getRelatedDocuments());
        self::assertSame('Norma de convivencia', $created[0]->getRelatedDocuments()->first()->getName());
    }

    public function testSaveActivityRemovesRelatedDocumentsNoLongerStaged(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Norma de convivencia', $admin);
        $activity = $this->activity($category)->addRelatedDocument($document);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document, $activity);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startEditActivity', ['id' => $activityId]);
        $component
            ->set('formRelatedDocumentIds', [])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloaded   = $activities->findById($activityId);
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->getRelatedDocuments());
    }

    public function testStartEditActivityPopulatesFormRelatedDocumentIds(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Norma de convivencia', $admin);
        $activity = $this->activity($category)->addRelatedDocument($document);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document, $activity);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);

        self::assertSame([$document->getId()->toRfc4122()], $this->stringListProp($component, 'formRelatedDocumentIds'));
    }

    public function testRelatedDocumentSearchMatchesByFolderNameAndExcludesAlreadyStagedDocuments(): void
    {
        $centre    = $this->centre();
        $category  = $this->category($centre);
        $folder    = $this->folder($centre);
        $folder->setName('Normativa de convivencia');
        $admin     = $this->admin();
        $matching  = $this->documentWithActiveRevision($folder, 'Documento sin relación por nombre', $admin);
        $staged    = $this->documentWithActiveRevision($folder, 'Ya añadido', $admin);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $matching, $staged);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->set('formRelatedDocumentIds', [$staged->getId()->toRfc4122()])
            ->set('relatedDocumentSearchQuery', 'convivencia')
            ->render();

        /** @var ActivityBrowserComponent $instance */
        $instance = $component->component();
        $results  = $instance->getRelatedDocumentSearchResults();

        self::assertCount(1, $results, 'matches by folder name, and excludes the already-staged document');
        self::assertSame('Documento sin relación por nombre', $results[0]['document']->getName());
    }

    public function testAddRelatedDocumentAppendsItAndClearsTheSearchQuery(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Norma de convivencia', $admin);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->set('relatedDocumentSearchQuery', 'convivencia')
            ->call('addRelatedDocument', ['id' => $document->getId()->toRfc4122()]);

        self::assertSame([$document->getId()->toRfc4122()], $this->stringListProp($component, 'formRelatedDocumentIds'));
        self::assertSame('', $this->stringProp($component, 'relatedDocumentSearchQuery'));
    }

    public function testRemoveRelatedDocumentRemovesItFromTheStagedIds(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->set('formRelatedDocumentIds', ['one', 'two'])
            ->call('removeRelatedDocument', ['id' => 'one']);

        self::assertSame(['two'], $this->stringListProp($component, 'formRelatedDocumentIds'));
    }

    public function testActivityViewRendersADownloadLinkAndATreeLinkForARelatedDocumentWithARevision(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Norma de convivencia', $admin);
        $activity = $this->activity($category)->setDescription('Descripción')->addRelatedDocument($document);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document, $activity);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Norma de convivencia', $html);
        self::assertStringContainsString('/documentos/' . $document->getId()->toRfc4122() . '/revisiones/', $html);
        self::assertStringContainsString('/arbol-documental?section=', $html);
    }

    public function testActivityViewHidesARelatedDocumentTheViewingTeacherCannotSee(): void
    {
        $centre    = $this->centre();
        $category  = $this->category($centre);
        $folder    = $this->folder($centre);
        $restrictedProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Restringido');
        $folder->addVisibilityProfile($restrictedProfile);
        $admin    = $this->admin();
        $document = $this->documentWithActiveRevision($folder, 'Documento restringido', $admin);
        $activity = $this->activity($category)->addRelatedDocument($document);
        $outsider = $this->teacher('sin-acceso');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $restrictedProfile, $admin, $document, $activity, $outsider);

        $this->loginAs($outsider, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringNotContainsString('Documento restringido', $html);
    }

    public function testActivityViewRendersATreeLinkToItsOwnFolderWhenVisible(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $activity = $this->activity($category)->setFolder($folder);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $activity);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Ir a la carpeta', $html);
        // The rendered href HTML-escapes "&" to "&amp;" between query parameters — check each
        // param on its own rather than the literal query string.
        self::assertStringContainsString('/arbol-documental?section=' . $folder->getDocumentSection()->getId()->toRfc4122(), $html);
        self::assertStringContainsString('folder=' . $folder->getId()->toRfc4122(), $html);
    }

    /**
     * The activities of a category come folded (title, deadline, status): the body — folder link, deliveries — only when unfolded,
     * by hand or by a search or a link that lands on one, which also scrolls to it. Another category folds them again.
     */
    public function testActivitiesComeFoldedAndASearchUnfoldsAndScrollsToTheOneFound(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $activity = $this->activity($category)->setFolder($folder);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $activity);
        $id = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $crawler = $component->render()->crawler();
        self::assertSame('false', $crawler->filter('[data-testid="activity-toggle"]')->attr('aria-expanded'));
        self::assertStringNotContainsString('Ir a la carpeta', $crawler->html(), 'folded: no body');
        self::assertStringContainsString('Ver detalles y entregas', $crawler->html());
        self::assertCount(0, $crawler->filter('[data-testid="activity-card"][data-controller="scroll-into-view"]'));

        $component->call('toggleActivity', ['activityId' => $id]);
        $crawler = $component->render()->crawler();
        self::assertSame('true', $crawler->filter('[data-testid="activity-toggle"]')->attr('aria-expanded'));
        self::assertStringContainsString('Ir a la carpeta', $crawler->html());
        self::assertCount(0, $crawler->filter('[data-testid="activity-card"][data-controller="scroll-into-view"]'), 'unfolded by hand: no scrolling');

        $component->call('openLevel', ['id' => '']);
        $component->call('openActivitySearchResult', ['id' => $id]);
        $crawler = $component->render()->crawler();
        self::assertSame('true', $crawler->filter('[data-testid="activity-toggle"]')->attr('aria-expanded'), 'the one a search found comes unfolded');
        self::assertCount(1, $crawler->filter('[data-testid="activity-card"][data-controller="scroll-into-view"][data-scroll-into-view-block-value="start"]'));

        $component->call('openLevel', ['id' => $category->getId()->toRfc4122()]);
        self::assertSame('false', $component->render()->crawler()->filter('[data-testid="activity-toggle"]')->attr('aria-expanded'), 'back to the category: folded again');
    }

    /** A link to an activity (dashboard, bell, calendar) lands on it unfolded and scrolled to. */
    public function testALinkToAnActivityLandsOnItUnfolded(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $activity = $this->activity($category)->setFolder($folder);
        $second   = (new \App\Entity\Folder())->setDocumentSection($folder->getDocumentSection())->setName('Otra carpeta');
        $other    = $this->activity($category, 'Otra')->setFolder($second);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $second, $admin, $activity, $other);

        $this->loginAs($admin, $centre);
        $crawler = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client)->render()->crawler();

        $cards = $crawler->filter('[data-testid="activity-card"]');
        self::assertCount(2, $cards);
        $landed = $crawler->filter('#activity-' . $activity->getId()->toRfc4122());
        self::assertSame('scroll-into-view', $landed->attr('data-controller'));
        self::assertSame('true', $landed->filter('[data-testid="activity-toggle"]')->attr('aria-expanded'));
        self::assertSame('false', $crawler->filter('#activity-' . $other->getId()->toRfc4122() . ' [data-testid="activity-toggle"]')->attr('aria-expanded'), 'the others stay folded');
    }

    /**
     * The activity is still relevant to the teacher (they can upload to the folder), but a
     * visibility restriction unrelated to the upload profile blocks the folder itself — the "go
     * to folder" link must not offer a destination the teacher can't actually reach.
     */
    public function testActivityViewHidesTheFolderLinkWhenTheFolderIsNotVisibleToTheViewer(): void
    {
        $centre     = $this->centre();
        $category   = $this->category($centre);
        $folder     = $this->folder($centre);
        $tutor      = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $restricted = (new SpecificProfile())->setEducationalCentre($centre)->setName('Restringido');
        $folder->addUploadProfile($tutor);
        $folder->addVisibilityProfile($restricted);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('tutor');
        $assignment = new SpecificProfileAssignment($tutor, null, $teacher);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $tutor, $restricted, $activity, $teacher, $assignment);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString($activity->getTitle(), $html, 'the activity itself is still relevant — the teacher can upload to it');
        self::assertStringNotContainsString('Ir a la carpeta', $html);
    }

    public function testActivityViewShowsTheFormatNoticeBeforeMySubmissionsWhenRestrictedWithAnOpenSlot(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $folder->setAllowedFormats([AllowedFileFormat::Image, AllowedFileFormat::NonEditableDocument]);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Formatos aceptados:', $html);
        self::assertStringContainsString('Documento no editable', $html);
        self::assertStringContainsString('Imágenes', $html);
    }

    public function testActivityViewHidesTheFormatNoticeWhenTheFolderIsNotRestricted(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringNotContainsString('Formatos aceptados:', $html);
    }

    /** No dropzone is offered once every one of the teacher's own slots is already filled, so the restriction isn't relevant to show right now. */
    public function testActivityViewHidesTheFormatNoticeWhenAllOfMySlotsAreAlreadyFilled(): void
    {
        $centre  = $this->centre();
        $category = $this->category($centre);
        $folder  = $this->folder($centre);
        $folder->setAllowedFormats([AllowedFileFormat::Image]);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $document = new Document($folder, 'Perfil');
        $document->setUploadProfile($profile, null);
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'image/jpeg', 'f.jpg', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $teacher);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment, $document, $file, $revision);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringNotContainsString('Formatos aceptados:', $html);
    }

    // ── toggleStats / toggleAllSubmissions ───────────────────────────────────

    public function testToggleStatsAddsAndRemovesTheActivityId(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleStats', ['activityId' => $activityId]);
        self::assertContains($activityId, $this->stringListProp($component, 'statsShown'));

        $component->call('toggleStats', ['activityId' => $activityId]);
        self::assertNotContains($activityId, $this->stringListProp($component, 'statsShown'));
    }

    /** An activity whose folder has no upload profiles produces no stat groups: show a message, not an empty table. */
    public function testStatsPanelShowsAMessageWhenThereIsNothingToShow(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $activity = $this->activity($category)->setFolder($folder);
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->call('toggleStats', ['activityId' => $activityId])->render()->crawler()->html();

        self::assertStringContainsString('no hay estadísticas que mostrar', $html);
    }

    public function testToggleAllSubmissionsAddsAndRemovesTheActivityId(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleAllSubmissions', ['activityId' => $activityId]);
        self::assertContains($activityId, $this->stringListProp($component, 'expandedAllSubmissions'));

        $component->call('toggleAllSubmissions', ['activityId' => $activityId]);
        self::assertNotContains($activityId, $this->stringListProp($component, 'expandedAllSubmissions'));
    }

    // ── getMySlots / getOtherSlots / getMySubmissionStats ────────────────────

    /**
     * Driven through rendering (not through TestLiveComponent::component(), which reconstructs the
     * component outside any request cycle — the security token it needs for getUser()/teacher()
     * is only reliably in place during an actual mount/action request): "Mío" must render as the
     * teacher's own dropzone up front, "Ajeno" only once "Todas las entregas" is expanded.
     */
    public function testMySlotsAndOtherSlotsPartitionAllSlots(): void
    {
        $centre  = $this->centre();
        $category = $this->category($centre);
        $folder  = $this->folder($centre);
        $mine    = (new SpecificProfile())->setEducationalCentre($centre)->setName('Mío');
        $others  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Ajeno');
        $folder->addUploadProfile($mine);
        $folder->addUploadProfile($others);
        $activity = $this->activity($category)->setFolder($folder);

        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($mine, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $mine, $others, $activity, $teacher, $assignment);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Mío', $html);
        self::assertStringNotContainsString('Ajeno', $html, '"Todas las entregas" is collapsed by default');

        $component->call('toggleAllSubmissions', ['activityId' => $activity->getId()->toRfc4122()]);
        $expandedHtml = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Ajeno', $expandedHtml);
    }

    public function testGetMySubmissionStatsCountsDeliveredAndAccepted(): void
    {
        $centre  = $this->centre();
        $category = $this->category($centre);
        $folder  = $this->folder($centre);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $reviewerProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor');
        $folder->addApprover($reviewerProfile); // needsReview=true, so "aceptadas" also renders
        $activity = $this->activity($category)->setFolder($folder);

        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $reviewerProfile, $activity, $teacher, $assignment);
        $document = new Document($folder, 'Perfil');
        $document->setUploadProfile($profile, null);
        $this->deliverFor($document, $activity);
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $teacher);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);

        $this->persist($document, $file, $revision);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Entregadas 1/1', $html);
        self::assertStringContainsString('aceptadas 1/1', $html);
    }

    public function testToggleRevisionPanelExpandsTheRevisionManagementPanel(): void
    {
        $centre  = $this->centre();
        $category = $this->category($centre);
        $folder  = $this->folder($centre);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $activity = $this->activity($category)->setFolder($folder);

        $admin = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $admin);
        $document = new Document($folder, 'Perfil');
        $document->setUploadProfile($profile, null);
        $this->deliverFor($document, $activity);
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $admin);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);

        $this->persist($document, $file, $revision);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $panelMarker = 'ml-4 space-y-1.5 border-l-2';

        $htmlBefore = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString($panelMarker, $htmlBefore);

        $component->call('toggleRevisionPanel', ['id' => $document->getId()->toRfc4122()]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame($document->getId()->toRfc4122(), $instance->revisionPanelDocumentId);

        $htmlAfter = (string) $component->render()->crawler()->html();
        self::assertStringContainsString($panelMarker, $htmlAfter);
    }

    /**
     * A reviewer (not the folder's responsible/manager) viewing someone else's submission under
     * "Todas las entregas" — the read-only branch of _activity_submission_row.html.twig, a
     * different code path than the "Mis entregas" one covered above.
     */
    public function testToggleRevisionPanelExpandsThePanelForAReviewerInTheOtherSubmissionsSection(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $uploadProfile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Ajeno');
        $reviewProfile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor');
        $folder->addUploadProfile($uploadProfile);
        $folder->addApprover($reviewProfile);
        $activity = $this->activity($category)->setFolder($folder);

        $reviewer  = $this->teacher('revisor');
        $uploader  = $this->teacher('subidor');
        $reviewAssignment = new SpecificProfileAssignment($reviewProfile, null, $reviewer);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $uploadProfile, $reviewProfile, $activity, $reviewer, $uploader, $reviewAssignment);
        $document = new Document($folder, 'Ajeno');
        $document->setUploadProfile($uploadProfile, null);
        $this->deliverFor($document, $activity);
        $file     = new DocumentFile(hash('sha256', 'y'), 'y', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $uploader);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);

        $this->persist($document, $file, $revision);

        $this->loginAs($reviewer, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $component->call('toggleAllSubmissions', ['activityId' => $activity->getId()->toRfc4122()]);

        $panelMarker = 'ml-4 space-y-1.5 border-l-2';
        $htmlBefore  = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Ajeno', $htmlBefore, 'sanity check: the read-only row is visible');
        self::assertStringNotContainsString($panelMarker, $htmlBefore);

        $component->call('toggleRevisionPanel', ['id' => $document->getId()->toRfc4122()]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame($document->getId()->toRfc4122(), $instance->revisionPanelDocumentId);

        $htmlAfter = (string) $component->render()->crawler()->html();
        self::assertStringContainsString($panelMarker, $htmlAfter);
    }

    // ── markCompleted ─────────────────────────────────────────────────────────

    public function testMarkCompletedCreatesACompletionForANonAutoCompleteActivity(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category); // no folder ⇒ always manual
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        self::assertNotNull($completions->findOneForOwner($reloadedActivity, $reloadedTeacher, null, null, null, $this->cycleKey($reloadedActivity)));
    }

    public function testMarkCompletedIsANoOpForAnAutoCompleteActivity(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $activity = $this->activity($category)->setFolder($folder)->setAutoComplete(true);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        /** @var \App\Repository\TeacherRepository $teachers */
        $teachers = self::getContainer()->get(\App\Repository\TeacherRepository::class);
        $reloadedTeacher = $teachers->findById($teacher->getId()->toRfc4122());
        self::assertNotNull($reloadedTeacher);
        self::assertNull($completions->findOneForOwner($reloadedActivity, $reloadedTeacher, null, null, null, $this->cycleKey($reloadedActivity)));
    }

    public function testMarkCompletedDoesNotDuplicateAnExistingCompletion(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $existing = new ActivityCompletion($activity, $teacher, null, null, $teacher, $this->cycleKey($activity));
        $this->persist($centre, $category, $activity, $teacher, $existing);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        self::assertCount(1, $completions->findBy(['activity' => $reloadedActivity]));
    }

    public function testAskMarkCompletedSetsTheConfirmationKeyWithoutCompletingYet(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('askMarkCompleted', ['activityId' => $activityId]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame($activityId . ':::', $instance->confirmingCompleteKey);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        self::assertCount(0, $completions->findBy(['activity' => $reloadedActivity]));
    }

    public function testCancelMarkCompletedClearsTheConfirmationKeyWithoutCompleting(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('askMarkCompleted', ['activityId' => $activityId]);
        $component->call('cancelMarkCompleted');

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame('', $instance->confirmingCompleteKey);
    }

    public function testMarkCompletedClearsTheConfirmationKeyAfterCompleting(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('askMarkCompleted', ['activityId' => $activityId]);
        $component->call('markCompleted', ['activityId' => $activityId]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame('', $instance->confirmingCompleteKey);
    }

    public function testUnmarkCompletedRemovesAnExistingCompletionWithoutConfirmation(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $existing = new ActivityCompletion($activity, $teacher, null, null, $teacher, $this->cycleKey($activity));
        $this->persist($centre, $category, $activity, $teacher, $existing);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('unmarkCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        self::assertCount(0, $completions->findBy(['activity' => $reloadedActivity]));
    }

    public function testAskMarkCompletedRendersTheConfirmationPromptInsteadOfCompleting(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialActivityId' => $activityId], $this->client);
        $component->call('askMarkCompleted', ['activityId' => $activityId]);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('¿Confirmar como completada?', $html);
        self::assertStringNotContainsString('Completada', $html);
    }

    public function testACompletedActivityShowsAnUndoLinkInsteadOfTheDoneBadgeOnly(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $existing = new ActivityCompletion($activity, $teacher, null, null, $teacher, $this->cycleKey($activity));
        $this->persist($centre, $category, $activity, $teacher, $existing);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialActivityId' => $activityId], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Completada', $html);
        self::assertStringContainsString('Deshacer', $html);
    }

    /**
     * Regression: the batch-upload <form> used to wrap every "Mis entregas" row, so an open
     * revision panel (which has its own approve/reject/new-revision <form> elements, which can't
     * nest inside another form) could only be rendered once, AFTER the whole form — always at the
     * end of the list, never next to the row that was actually toggled. Fixed by moving each row's
     * hidden/file inputs outside the form (linked via the HTML `form` attribute) so the panel can
     * render inline, right after its own row, like it already does under "Todas las entregas".
     */
    public function testTheRevisionPanelRendersRightAfterItsOwnRowNotAfterEveryOtherOne(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profileA = (new SpecificProfile())->setEducationalCentre($centre)->setName('Alfa');
        $profileB = (new SpecificProfile())->setEducationalCentre($centre)->setName('Beta');
        $folder->addUploadProfile($profileA);
        $folder->addUploadProfile($profileB);
        $activity = $this->activity($category)->setFolder($folder);

        $admin = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profileA, $profileB, $activity, $admin);

        $documentA = new Document($folder, 'Alfa');
        $documentA->setUploadProfile($profileA, null);
        $this->deliverFor($documentA, $activity);
        $fileA     = new DocumentFile(hash('sha256', 'a'), 'a', 'text/plain', 'a.txt', 1);
        $revisionA = new DocumentRevision($documentA, 1, $fileA, false, $admin);
        $documentA->getRevisions()->add($revisionA);
        $documentA->setActiveRevision($revisionA);

        $documentB = new Document($folder, 'Beta');
        $documentB->setUploadProfile($profileB, null);
        $this->deliverFor($documentB, $activity);
        $fileB     = new DocumentFile(hash('sha256', 'b'), 'b', 'text/plain', 'b.txt', 1);
        $revisionB = new DocumentRevision($documentB, 1, $fileB, false, $admin);
        $documentB->getRevisions()->add($revisionB);
        $documentB->setActiveRevision($revisionB);

        $this->persist($documentA, $fileA, $revisionA, $documentB, $fileB, $revisionB);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $component->call('toggleRevisionPanel', ['id' => $documentA->getId()->toRfc4122()]);

        $html = (string) $component->render()->crawler()->html();

        $panelMarker  = 'ml-4 space-y-1.5 border-l-2';
        $panelPos     = strpos($html, $panelMarker);
        $rowAPos      = strpos($html, 'Alfa');
        $rowBPos      = strpos($html, 'Beta');

        self::assertNotFalse($panelPos, 'the revision panel must render');
        self::assertNotFalse($rowAPos);
        self::assertNotFalse($rowBPos);
        self::assertGreaterThan($rowAPos, $panelPos, 'the panel must come after the row it belongs to');
        self::assertLessThan($rowBPos, $panelPos, 'the panel must come before the NEXT row, not after the whole list');
    }

    public function testUnmarkCompletedIsANoOpForAnAutoCompleteActivity(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $activity = $this->activity($category)->setFolder($folder)->setAutoComplete(true);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        // Must not throw / error even though there's nothing persisted to remove.
        $component->call('unmarkCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedActivity = $activities->findById($activityId);
        self::assertNotNull($reloadedActivity);
        self::assertCount(0, $completions->findBy(['activity' => $reloadedActivity]));
    }

    // ── Revision panel LiveActions ────────────────────────────────────────────

    private function documentWithApprovedRevision(Folder $folder, Teacher $uploader): Document
    {
        $document = new Document($folder, 'Doc');
        $file     = new DocumentFile(hash('sha256', 'x' . random_int(1, PHP_INT_MAX)), 'x', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $uploader);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);
        $this->em->persist($file);
        $this->em->persist($document);
        $this->em->persist($revision);

        return $document;
    }

    public function testSetActiveRevisionIsDeniedWithoutManagePermission(): void
    {
        $centre   = $this->centre();
        $folder   = $this->folder($centre);
        $uploader = $this->teacher('subidor');
        $document = $this->documentWithApprovedRevision($folder, $uploader);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $uploader, $document);

        $this->loginAs($uploader, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('setActiveRevision', ['id' => $document->getId()->toRfc4122()]);
    }

    /** Only an admin/responsable de calidad may edit who uploaded a revision and when — a plain folder manager can only fix the version number. */
    public function testStartEditRevisionOnlyExposesUploaderAndDateFieldsToAQualityManager(): void
    {
        $centre  = $this->centre();
        $folder  = $this->folder($centre);
        $responsibleProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Responsable');
        $folder->addResponsibleProfile($responsibleProfile);
        $manager    = $this->teacher('responsable');
        $assignment = new SpecificProfileAssignment($responsibleProfile, null, $manager);
        $document   = $this->documentWithApprovedRevision($folder, $manager);
        $revision   = $document->getActiveRevision();
        self::assertNotNull($revision);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $responsibleProfile, $manager, $assignment, $document);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditRevision', ['id' => $document->getId()->toRfc4122(), 'revisionId' => $revision->getId()->toRfc4122()]);

        self::assertSame('1', $this->stringProp($component, 'editVersionValue'));
        self::assertSame('', $this->stringProp($component, 'editUploadedById'), 'a plain folder manager (not admin/quality manager) must not see the uploader field populated');
    }

    /** A folder manager types $typed as the version of a submission's revision (numbered 3), with the global minimum revision $minimum (null = unset). */
    private function versionAfterEditingTo(string $typed, ?string $minimum): int
    {
        $centre             = $this->centre();
        $folder             = $this->folder($centre);
        $responsibleProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Responsable');
        $folder->addResponsibleProfile($responsibleProfile);
        $manager    = $this->teacher('responsable');
        $assignment = new SpecificProfileAssignment($responsibleProfile, null, $manager);
        $document   = $this->documentWithApprovedRevision($folder, $manager);
        $revision   = $document->getActiveRevision();
        self::assertNotNull($revision);
        $revision->setVersion(3);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $responsibleProfile, $manager, $assignment, $document);
        if ($minimum !== null) {
            $definition = (new SettingDefinition())->setKey('documents.min_revision')->setType(SettingType::Choice)->setChoices('0,1')
                ->setDefaultValue('1')->setGlobalScope(true)->setCentreScope(true);
            $this->persist($definition, (new GlobalSettingValue())->setDefinition($definition)->setValue($minimum));
        }

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditRevision', ['id' => $document->getId()->toRfc4122(), 'revisionId' => $revision->getId()->toRfc4122()]);
        $component->set('editVersionValue', $typed)->call('saveEditRevision', ['id' => $document->getId()->toRfc4122()]);

        $this->em->clear();
        /** @var DocumentRevisionRepository $revisions */
        $revisions = self::getContainer()->get(DocumentRevisionRepository::class);
        $reloaded  = $revisions->findByIdAndDocument($revision->getId()->toRfc4122(), $document);

        return $reloaded?->getVersion() ?? -1;
    }

    public function testEditingASubmissionRevisionToV0NeedsAMinimumRevisionOfZero(): void
    {
        self::assertSame(0, $this->versionAfterEditingTo('0', '0'));
    }

    public function testEditingASubmissionRevisionToV0IsRefusedWithTheDefaultMinimum(): void
    {
        self::assertSame(3, $this->versionAfterEditingTo('0', null));
    }

    public function testStartEditRevisionExposesUploaderAndDateFieldsToAQualityManager(): void
    {
        $centre = $this->centre();
        $folder = $this->folder($centre);
        $qm     = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $document = $this->documentWithApprovedRevision($folder, $qm);
        $revision = $document->getActiveRevision();
        self::assertNotNull($revision);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $qm, $document);

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditRevision', ['id' => $document->getId()->toRfc4122(), 'revisionId' => $revision->getId()->toRfc4122()]);

        self::assertSame($qm->getId()->toRfc4122(), $this->stringProp($component, 'editUploadedById'));
    }

    public function testDeleteRevisionDeniedToAPlainFolderManager(): void
    {
        $centre  = $this->centre();
        $folder  = $this->folder($centre);
        $responsibleProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Responsable');
        $folder->addResponsibleProfile($responsibleProfile);
        $manager    = $this->teacher('responsable');
        $assignment = new SpecificProfileAssignment($responsibleProfile, null, $manager);
        $document   = $this->documentWithApprovedRevision($folder, $manager);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $responsibleProfile, $manager, $assignment, $document);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('deleteRevision', ['id' => $document->getId()->toRfc4122()]);
    }

    public function testDeleteRevisionGrantedToAQualityManager(): void
    {
        $centre = $this->centre();
        $folder = $this->folder($centre);
        $qm     = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $document = $this->documentWithApprovedRevision($folder, $qm);
        $revision = $document->getActiveRevision();
        self::assertNotNull($revision);
        $this->persist($centre, $folder->getDocumentSection(), $folder, $qm, $document);
        $documentId = $document->getId()->toRfc4122();

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('askDeleteRevision', ['id' => $documentId, 'revisionId' => $revision->getId()->toRfc4122()]);
        $component->call('deleteRevision', ['id' => $documentId]);

        $this->em->clear();
        /** @var \App\Repository\DocumentRepository $documents */
        $documents = self::getContainer()->get(\App\Repository\DocumentRepository::class);
        $reloaded  = $documents->findById($documentId);
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->getRevisions());
    }

    // ── Search ───────────────────────────────────────────────────────────────

    public function testSearchResultsAreEmptyBelowTwoCharacters(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre, 'Programaciones');
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        /** @var ActivityBrowserComponent $instance */
        $instance  = $component->set('searchQuery', 'p')->component();

        self::assertSame([], $instance->getCategorySearchResults());
    }

    public function testCategorySearchMarksDirectVsOtherProfiles(): void
    {
        $centre = $this->centre();
        $relevantCategory   = $this->category($centre, 'Programaciones didácticas');
        $irrelevantCategory = $this->category($centre, 'Programaciones de otro tipo');
        $folder  = $this->folder($centre);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $relevantActivity = $this->activity($relevantCategory)->setFolder($folder);
        $teacher    = $this->teacher('docente');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $relevantCategory, $irrelevantCategory, $folder->getDocumentSection(), $folder, $profile, $relevantActivity, $teacher, $assignment);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        /** @var ActivityBrowserComponent $instance */
        $instance  = $component->set('searchQuery', 'Programaciones')->component();

        $results = $instance->getCategorySearchResults();
        self::assertCount(2, $results);

        $byName = [];
        foreach ($results as $r) {
            $byName[$r['category']->getName()] = $r['direct'];
        }
        self::assertTrue($byName['Programaciones didácticas']);
        self::assertFalse($byName['Programaciones de otro tipo']);
    }

    public function testClearSearchEmptiesTheQuery(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->set('searchQuery', 'algo');
        $component->call('clearSearch');

        self::assertSame('', $this->stringProp($component, 'searchQuery'));
    }

    // ── Enforced deadlines ───────────────────────────────────────────────────

    /** Folderless (always manual) activity 1/3 – 30/6 with the enforcement flags applied. */
    private function strictActivity(ActivityCategory $category, bool $start, bool $end, int $grace = 0): Activity
    {
        $activity = (new Activity())->setCategory($category)->setTitle('Actividad')->setStart(1, 3)->setEnd(30, 6);
        $activity->setStartDateEnforced($start)->setEndDateEnforced($end)->setEndDateGraceDays($grace);

        return $activity;
    }

    public function testMarkCompletedIsBlockedBeforeTheEnforcedStartDate(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->strictActivity($category, start: true, end: false);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        self::assertCount(0, $completions->findBy(['activity' => $activities->findById($activityId)]));
    }

    public function testMarkCompletedIsAllowedForAQualityManagerOutOfPeriod(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->strictActivity($category, start: true, end: false);
        $qm       = $this->teacher('calidad');
        $centre->addQualityManager($qm);
        $this->persist($centre, $category, $activity, $qm);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activityId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityCompletionRepository $completions */
        $completions = self::getContainer()->get(\App\Repository\ActivityCompletionRepository::class);
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        self::assertCount(1, $completions->findBy(['activity' => $activities->findById($activityId)]));
    }

    public function testSaveActivityStoresTheEnforcementFields(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Con plazos')
            ->set('formStartDay', '1')->set('formStartMonth', '3')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formStartDateEnforced', true)
            ->set('formEndDateEnforced', true)
            ->set('formEndDateGraceDays', '5')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities        = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory  = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory)[0];
        self::assertTrue($created->isStartDateEnforced());
        self::assertTrue($created->isEndDateEnforced());
        self::assertSame(5, $created->getEndDateGraceDays());
    }

    public function testStartEditActivityLoadsTheEnforcementFields(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->strictActivity($category, start: true, end: true, grace: 3);
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertTrue($instance->formStartDateEnforced);
        self::assertTrue($instance->formEndDateEnforced);
        self::assertSame('3', $instance->formEndDateGraceDays);
    }

    public function testSaveActivityStoresTheSubmissionPrefix(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Programación didáctica 2026-2027')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formSubmissionPrefix', '  PD  ')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities       = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory)[0];
        self::assertSame('PD', $created->getSubmissionPrefix(), 'must be trimmed before storing');
    }

    /** A blank (or whitespace-only) prefix is stored as null — "unset", falling back to the title — not as an empty string. */
    public function testSaveActivityTreatsABlankSubmissionPrefixAsUnset(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Sin prefijo propio')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formSubmissionPrefix', '   ')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities       = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory)[0];
        self::assertNull($created->getSubmissionPrefix());
    }

    /** A single hyphen is a real value ("no prefix at all" — see FolderController::downloadNameParts()), not blank: it must survive saving exactly as typed. */
    public function testSaveActivityStoresASingleHyphenLiterallyRatherThanTreatingItAsBlank(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Sin prefijo')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formSubmissionPrefix', '-')
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities       = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory)[0];
        self::assertSame('-', $created->getSubmissionPrefix());
    }

    public function testStartEditActivityLoadsTheSubmissionPrefix(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category)->setSubmissionPrefix('PD');
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame('PD', $instance->formSubmissionPrefix);
    }

    public function testStartEditActivityLeavesTheSubmissionPrefixEmptyWhenUnset(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $admin    = $this->admin();
        $this->persist($centre, $category, $activity, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('startEditActivity', ['id' => $activity->getId()->toRfc4122()]);

        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();
        self::assertSame('', $instance->formSubmissionPrefix);
    }

    public function testGraceDaysFieldOnlyShowsWhileTheEndDateIsEnforced(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $admin    = $this->admin();
        $this->persist($centre, $category, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startAddActivity');
        $component->call('toggleAdvanced');

        self::assertStringNotContainsString('activity-grace-days', (string) $component->render()->crawler()->html());

        $withEnd = (string) $component->set('formEndDateEnforced', true)->render()->crawler()->html();
        self::assertStringContainsString('activity-grace-days', $withEnd);

        $withoutEnd = (string) $component->set('formEndDateEnforced', false)->render()->crawler()->html();
        self::assertStringNotContainsString('activity-grace-days', $withoutEnd);
    }

    public function testActivityViewShowsWhenTheActivityOpensIfItsCycleHasNotStarted(): void
    {
        self::mockTime('2026-01-15 12:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        // 1/3 – 30/6, no enforcement — the "opens on" note is purely informational.
        $activity = $this->strictActivity($category, start: false, end: false);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        self::assertStringContainsString('Se abre el 01/03/2026', (string) $component->render()->crawler()->html());
    }

    public function testActivityViewShowsTheDeadlineNoticeAndHidesTheDropzoneWhenBlocked(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $folder->addUploadProfile($profile);
        $activity = $this->strictActivity($category, start: true, end: false)->setFolder($folder);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, new SpecificProfileAssignment($profile, null, $teacher));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('no admite entregas hasta el', $html);
        self::assertStringNotContainsString('activity-submissions#drop', $html, 'the dropzone must not render while blocked');
    }

    public function testGetActivityStatusReflectsCycleAndPersonalCompletion(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre    = $this->centre();
        $category  = $this->category($centre);
        $overdue   = $this->activity($category, 'Vencida')->setStart(1, 9)->setEnd(30, 9);
        $active    = $this->activity($category, 'En plazo')->setStart(1, 10)->setEnd(31, 10);
        $future    = $this->activity($category, 'Sin empezar')->setStart(1, 11)->setEnd(30, 11);
        $completed = $this->activity($category, 'Hecha')->setStart(1, 10)->setEnd(31, 10);
        $teacher   = $this->teacher('docente');
        $this->persist($centre, $category, $overdue, $active, $future, $completed, $teacher, new ActivityCompletion($completed, $teacher, null, null, $teacher, $this->cycleKey($completed)));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();

        self::assertSame('overdue', $instance->getActivityStatus($overdue));
        self::assertSame('open', $instance->getActivityStatus($active));
        self::assertSame('upcoming', $instance->getActivityStatus($future));
        self::assertSame('completed', $instance->getActivityStatus($completed));

        // ...and the card in the "Todas" tab carries the matching background/border.
        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('border-red-200', $html);
        self::assertStringContainsString('border-amber-200', $html);
        self::assertStringContainsString('border-forest-200', $html);

        // ...and says it in words, with the date, so the colour is not the only signal.
        self::assertStringContainsString('Vencida', $html);
        self::assertStringContainsString('Venció el 30/09/2025', $html);
        self::assertStringContainsString('Vence el 31/10/2025', $html);
        self::assertStringContainsString('Completada', $html);
        self::assertSame('overdue', $instance->getActivityObligation($overdue)?->status->value);
    }

    public function testTheCardLabelsSayHowAnActivityIsCompletedInPlainWords(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $folder->addUploadProfile($profile);
        $activity = $this->activity($category, 'Con carpeta')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setAutoComplete(true);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Se completa al entregar', $html);
        self::assertStringNotContainsString('Automática', $html);
        self::assertStringContainsString('en cuanto se publican todos los documentos que hay que entregar', $html, 'the tooltip explains it');
    }

    public function testAnOpenAutoCompleteActivityHasNoCompletionLinePerOwner(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $folder->addUploadProfile($profile);
        $activity = $this->activity($category, 'Con carpeta')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setAutoComplete(true)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, new SpecificProfileAssignment($profile, null, $teacher));

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialActivityId' => $activity->getId()->toRfc4122()], $this->client);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Mis entregas', $html);
        self::assertSame(1, substr_count($html, 'Se completa al entregar'), 'only the card label, no line per owner under the submissions');
    }

    public function testAManagersOwnSubmissionsAreSeparatedFromTheOnesTheyOnlyManage(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $mine     = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil Propio Alfa');
        $others   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil Ajeno Zeta');
        $folder->addUploadProfile($mine);
        $folder->addUploadProfile($others);
        $activity = $this->activity($category, 'Con carpeta')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $admin    = $this->teacher('director')->setAdmin(true);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $mine, $others, $activity, $admin, new SpecificProfileAssignment($mine, null, $admin));

        $this->loginAs($admin, $centre);
        $html = (string) $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialActivityId' => $activity->getId()->toRfc4122()], $this->client)
            ->render()->crawler()->html();

        self::assertStringContainsString('Perfil Propio Alfa', $html, 'their own profile is under "Mis entregas"');
        self::assertStringContainsString('Entregas que gestionas', $html);
        self::assertStringContainsString('1 sin entregar, 0 por aprobar (de 1)', $html);
        self::assertStringNotContainsString('Perfil Ajeno Zeta', $html, 'the managed rows start folded away');
        self::assertStringContainsString('Entregadas 0/1', $html, 'the counter counts only their own');
    }

    public function testAManagerWithoutProfilesSeesTheManagedRowsOpenUnderAnEmptyMine(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $others   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil Ajeno Zeta');
        $folder->addUploadProfile($others);
        $activity = $this->activity($category, 'Con carpeta')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $admin    = $this->teacher('director')->setAdmin(true);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $others, $activity, $admin);

        $this->loginAs($admin, $centre);
        $html = (string) $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialActivityId' => $activity->getId()->toRfc4122()], $this->client)
            ->render()->crawler()->html();

        self::assertStringContainsString('No tienes ninguna entrega propia', $html);
        self::assertStringContainsString('Entregas que gestionas', $html);
        self::assertStringContainsString('Perfil Ajeno Zeta', $html);
        self::assertStringContainsString('Arrastra el fichero aquí', $html, 'they can still upload on the profile\'s behalf');
        self::assertStringNotContainsString('Todas las entregas', $html);
    }

    /** Someone else's activity isn't painted by its deadline: it has no status of the viewer's own. */
    public function testAnActivityThatIsNotTheViewersOwnHasANeutralCard(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $folder->addUploadProfile($profile);
        $overdue  = $this->activity($category, 'De otros')->setStart(1, 9)->setEnd(30, 9)->setFolder($folder);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $overdue, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        /** @var \App\Twig\Components\ActivityBrowserComponent $instance */
        $instance = $component->component();

        self::assertSame('neutral', $instance->getActivityStatus($overdue));
        self::assertNull($instance->getActivityObligation($overdue), 'nothing to say in words about someone else\'s activity');
        self::assertStringNotContainsString('Venció el', (string) $component->render()->crawler()->html());
    }

    // ── withdrawing an own pending/rejected submission ───────────────────────

    /** @return array{0: Activity, 1: SpecificProfile, 2: Teacher, 3: Teacher, 4: Folder, 5: EducationalCentre} */
    private function individualReviewSetup(): array
    {
        $centre          = $this->centre();
        $category        = $this->category($centre);
        $folder          = $this->folder($centre);
        $profile         = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $reviewerProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor/a');
        $folder->addUploadProfile($profile);
        $folder->addApprover($reviewerProfile);
        $activity = $this->activity($category)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::Individual);
        $uploader = $this->teacher('docente');
        $reviewer = $this->teacher('revisor');
        $assignUploader = new SpecificProfileAssignment($profile, null, $uploader);
        $assignReviewer = new SpecificProfileAssignment($reviewerProfile, null, $reviewer);

        $this->persist(
            $centre, $category, $folder->getDocumentSection(), $folder, $profile, $reviewerProfile,
            $activity, $uploader, $reviewer, $assignUploader, $assignReviewer,
        );

        return [$activity, $profile, $uploader, $reviewer, $folder, $centre];
    }

    private function submitIndividual(Activity $activity, SpecificProfile $profile, Teacher $teacher): void
    {
        $activityId = $activity->getId()->toRfc4122();
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $profile->getId()->toRfc4122() . ':::' . $teacher->getId()->toRfc4122()]],
        ], ['files' => [0 => $this->uploadedFile('contenido')]]);
        self::assertSame(302, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
        $this->em->clear();
    }

    public function testReproDownloadPendingSubmissionAsQualityManagerWhoIsAlsoTheResponsibleProfile(): void
    {
        [$activity, $profile, $uploader, , $folder, $centre] = $this->individualReviewSetup();

        $responsibleProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Responsable');
        $folder->addResponsibleProfile($responsibleProfile);
        $coordinator = $this->teacher('coordinador');
        $centre->addQualityManager($coordinator);
        $assignment = new SpecificProfileAssignment($responsibleProfile, null, $coordinator);
        $this->persist($responsibleProfile, $coordinator, $assignment);

        $this->loginAs($uploader, $centre);
        $this->submitIndividual($activity, $profile, $uploader);

        $document = $this->em->getRepository(Document::class)->findOneBy(['folder' => $folder]);
        self::assertNotNull($document);
        self::assertNotNull($document->getPendingRevision());
        $documentId = $document->getId()->toRfc4122();

        $this->loginAs($coordinator, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $activity->getCategory()->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);
        $component->call('toggleAllSubmissions', ['activityId' => $activity->getId()->toRfc4122()]);
        $component->call('toggleRevisionPanel', ['id' => $documentId]);

        $downloadUrl = $component->render()->crawler()
            ->filter('a[href*="descargar"]')->attr('href');
        self::assertNotNull($downloadUrl);

        $this->client->request('GET', $downloadUrl);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), (string) $this->client->getResponse()->getContent());
    }

    public function testUploaderCanWithdrawTheirOwnPendingIndividualSubmission(): void
    {
        [$activity, $profile, $uploader, , $folder, $centre] = $this->individualReviewSetup();

        $this->loginAs($uploader, $centre);
        $this->submitIndividual($activity, $profile, $uploader);

        $document = $this->em->getRepository(Document::class)->findOneBy(['folder' => $folder]);
        self::assertNotNull($document);
        self::assertNotNull($document->getPendingRevision());
        $documentId = $document->getId()->toRfc4122();

        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $activity->getCategory()->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        // Neither folder-responsible, reviewer, nor (Individual scope) profile-sharing — the only
        // reason this succeeds is that the pending revision is their own.
        $component->call('askDeleteDocument', ['id' => $documentId]);
        $component->call('deleteDocument', ['id' => $documentId]);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Document::class)->find($documentId));

        // The slot resolves to nothing now, so it renders as an open dropzone again instead of the
        // deleted row — "replacing" the submission needs no separate action or permission.
        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('activity-submissions#drop', $html);
    }

    public function testUploaderCanWithdrawARejectedSubmission(): void
    {
        [$activity, $profile, $uploader, $reviewer, $folder, $centre] = $this->individualReviewSetup();

        $this->loginAs($uploader, $centre);
        $this->submitIndividual($activity, $profile, $uploader);

        $document = $this->em->getRepository(Document::class)->findOneBy(['folder' => $folder]);
        self::assertNotNull($document);
        $revision = $document->getPendingRevision();
        self::assertNotNull($revision);

        $this->loginAs($reviewer, $centre);
        $this->client->request(
            'POST',
            "/arbol-documental/carpetas/{$folder->getId()->toRfc4122()}/documentos/{$document->getId()->toRfc4122()}/revisiones/{$revision->getId()->toRfc4122()}/rechazar",
            ['_token' => $this->csrfToken('folder_document_revision_review_' . $revision->getId()->toRfc4122()), 'reviewResult' => 'Falta la firma'],
        );
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        $this->em->clear();

        $document = $this->em->getRepository(Document::class)->find($document->getId());
        self::assertNotNull($document);
        self::assertNull($document->getActiveRevision());
        self::assertNull($document->getPendingRevision()); // rejected, not pending anymore

        $this->loginAs($uploader, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('deleteDocument', ['id' => $document->getId()->toRfc4122()]);

        $this->em->clear();
        self::assertNull($this->em->getRepository(Document::class)->find($document->getId()));
    }

    public function testStrangerCannotWithdrawSomeoneElsesPendingSubmission(): void
    {
        [$activity, $profile, $uploader, , $folder, $centre] = $this->individualReviewSetup();
        $stranger = $this->teacher('ajeno');
        $this->persist($stranger);

        $this->loginAs($uploader, $centre);
        $this->submitIndividual($activity, $profile, $uploader);

        $document = $this->em->getRepository(Document::class)->findOneBy(['folder' => $folder]);
        self::assertNotNull($document);

        $this->loginAs($stranger, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->call('deleteDocument', ['id' => $document->getId()->toRfc4122()]);
    }

    public function testWithdrawingAPendingSubmissionWhileBlockedLeavesTheSlotReadOnlyInstead(): void
    {
        self::mockTime('2026-10-05 10:00:00');
        [$activity, $profile, $uploader, , $folder, $centre] = $this->individualReviewSetup();
        // Deadline already passed and strictly enforced, with no grace period: a genuinely new
        // submission would be refused by the controller, so the pending document is seeded
        // directly rather than through the (already covered) upload endpoint.
        $activity->setStart(1, 9)->setEnd(1, 10)->setEndDateEnforced(true);
        $this->flush();

        $document = new Document($folder, 'Tutor/a');
        $document->setUploadProfile($profile, null);
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, true, $uploader);
        $document->getRevisions()->add($revision);
        $this->persist($document, $file, $revision);

        $this->loginAs($uploader, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $activity->getCategory()->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $component->call('deleteDocument', ['id' => $document->getId()->toRfc4122()]);

        // Deleted, but the window is still blocked — no dropzone appears in its place, only the
        // read-only "no revision" placeholder and the deadline notice.
        $html = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('activity-submissions#drop', $html);
        self::assertStringContainsString('terminó el', $html);
    }

    // ── Cross-centre and ownership guards on client-supplied ids ──────────────

    private function otherCentre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('87654321')->setName('Otro centro')->setCity('Otra ciudad');
    }

    /**
     * A quality manager of one centre must not reach another centre's activity by feeding its id
     * to a LiveAction — e.g. someone who is quality manager here and a plain teacher there, and
     * so has seen that centre's activity ids in its URLs.
     */
    public function testDeleteActivityIgnoresAnActivityFromAnotherCentre(): void
    {
        $centre        = $this->centre();
        $category      = $this->category($centre);
        $other         = $this->otherCentre();
        $otherCategory = $this->category($other);
        $foreign       = $this->activity($otherCategory, 'Ajena');
        $qm            = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $this->persist($centre, $category, $other, $otherCategory, $foreign, $qm);
        $foreignId = $foreign->getId()->toRfc4122();

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('deleteActivity', ['id' => $foreignId]);

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        self::assertNotNull($activities->findById($foreignId), 'another centre\'s activity must survive');
    }

    public function testStartEditActivityDoesNotLoadAnActivityFromAnotherCentre(): void
    {
        $centre        = $this->centre();
        $category      = $this->category($centre);
        $other         = $this->otherCentre();
        $otherCategory = $this->category($other);
        $foreign       = $this->activity($otherCategory, 'Ajena');
        $qm            = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $this->persist($centre, $category, $other, $otherCategory, $foreign, $qm);

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startEditActivity', ['id' => $foreign->getId()->toRfc4122()]);

        self::assertSame('', $this->stringProp($component, 'formTitle'));
        self::assertSame('', $this->stringProp($component, 'formActivityId'));
    }

    /** $formActivityId is a writable LiveProp: pointing it at another centre's activity must neither overwrite it nor move it here. */
    public function testSaveActivityRefusesAnActivityIdFromAnotherCentre(): void
    {
        $centre        = $this->centre();
        $category      = $this->category($centre);
        $other         = $this->otherCentre();
        $otherCategory = $this->category($other);
        $foreign       = $this->activity($otherCategory, 'Ajena');
        $qm            = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $this->persist($centre, $category, $other, $otherCategory, $foreign, $qm);
        $foreignId = $foreign->getId()->toRfc4122();

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->call('startAddActivity');
        $component->set('formActivityId', $foreignId);
        $component->set('formTitle', 'Sobrescrita');
        $component->set('formStartDay', '1');
        $component->set('formStartMonth', '10');
        $component->set('formEndDay', '30');
        $component->set('formEndMonth', '10');

        try {
            $component->call('saveActivity');
            self::fail('saving over another centre\'s activity must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
        }

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloaded   = $activities->findById($foreignId);
        self::assertNotNull($reloaded);
        self::assertSame('Ajena', $reloaded->getTitle());
        self::assertSame($otherCategory->getId()->toRfc4122(), $reloaded->getCategory()->getId()->toRfc4122());
    }

    public function testDeleteRevisionRefusesADocumentFromAnotherCentre(): void
    {
        $centre = $this->centre();
        $other  = $this->otherCentre();
        $folder = $this->folder($other);
        $qm     = $this->teacher('calidad');
        $centre->getQualityManagers()->add($qm);
        $uploader = $this->teacher('subidor');
        $document = $this->documentWithApprovedRevision($folder, $uploader);
        $revision = $document->getActiveRevision();
        self::assertNotNull($revision);
        $this->persist($centre, $other, $folder->getDocumentSection(), $folder, $qm, $uploader, $document);
        $documentId = $document->getId()->toRfc4122();

        $this->loginAs($qm, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('askDeleteRevision', ['id' => $documentId, 'revisionId' => $revision->getId()->toRfc4122()]);
            $component->call('deleteRevision', ['id' => $documentId]);
            self::fail('deleting another centre\'s revision must be refused');
        } catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException) {
        }

        $this->em->clear();
        /** @var \App\Repository\DocumentRepository $documents */
        $documents = self::getContainer()->get(\App\Repository\DocumentRepository::class);
        $reloaded  = $documents->findById($documentId);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->getRevisions());
    }

    /** @return array{Activity, SpecificProfile, Teacher} a by-profile activity whose only upload profile is held by $holder */
    private function byProfileActivityHeldBy(EducationalCentre $centre, Teacher $holder): array
    {
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $assignment = new SpecificProfileAssignment($profile, null, $holder);
        $this->persist($category, $folder->getDocumentSection(), $folder, $profile, $activity, $holder, $assignment);

        return [$activity, $profile, $holder];
    }

    private function completionCount(): int
    {
        $this->em->clear();

        return $this->em->getRepository(ActivityCompletion::class)->count([]);
    }

    public function testMarkCompletedIsGrantedForAProfileTheTeacherHolds(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity, $profile, $tutor] = $this->byProfileActivityHeldBy($centre, $this->teacher('tutor'));

        $this->loginAs($tutor, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activity->getId()->toRfc4122(), 'profileId' => $profile->getId()->toRfc4122()]);

        self::assertSame(1, $this->completionCount());
    }

    /** The button only renders for one's own rows, but the ids are client-supplied: a crafted call must not complete someone else's. */
    public function testMarkCompletedIsDeniedForAProfileTheTeacherDoesNotHold(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity, $profile] = $this->byProfileActivityHeldBy($centre, $this->teacher('tutor'));
        $outsider = $this->teacher('ajeno');
        $this->persist($outsider);

        $this->loginAs($outsider, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('markCompleted', ['activityId' => $activity->getId()->toRfc4122(), 'profileId' => $profile->getId()->toRfc4122()]);
            self::fail('completing a profile the teacher does not hold must be refused');
        } catch (AccessDeniedException) {
        }

        self::assertSame(0, $this->completionCount());
    }

    /** @return array{0: Activity, 1: SpecificProfile} */
    private function restrictedManualActivityHeldBy(EducationalCentre $centre, Teacher $holder): array
    {
        $category = $this->category($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $activity = $this->activity($category)->setGeneral(false)->addProfileRestriction($profile);
        $assignment = new SpecificProfileAssignment($profile, null, $holder);
        $this->persist($category, $profile, $activity, $holder, $assignment);

        return [$activity, $profile];
    }

    public function testMarkCompletedIsGrantedForARestrictedManualActivityTheTeacherAppliesTo(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        $tutor = $this->teacher('tutor');
        [$activity] = $this->restrictedManualActivityHeldBy($centre, $tutor);

        $this->loginAs($tutor, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $activity->getId()->toRfc4122()]);

        self::assertSame(1, $this->completionCount());
    }

    /** The button only renders when the activity applies to the viewer, but the activity id is client-supplied: a crafted call must not complete a restricted activity the teacher is not one of the restricted profiles for. */
    public function testMarkCompletedIsDeniedForARestrictedManualActivityTheTeacherDoesNotApplyTo(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity] = $this->restrictedManualActivityHeldBy($centre, $this->teacher('tutor'));
        $outsider = $this->teacher('ajeno');
        $this->persist($outsider);

        $this->loginAs($outsider, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('markCompleted', ['activityId' => $activity->getId()->toRfc4122()]);
            self::fail('completing a restricted activity the teacher does not apply to must be refused');
        } catch (AccessDeniedException) {
        }

        self::assertSame(0, $this->completionCount());
    }

    public function testUnmarkCompletedIsDeniedForAProfileTheTeacherDoesNotHold(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity, $profile, $tutor] = $this->byProfileActivityHeldBy($centre, $this->teacher('tutor'));
        $this->persist(new ActivityCompletion($activity, null, $profile, null, $tutor, $this->cycleKey($activity)));
        $outsider = $this->teacher('ajeno');
        $this->persist($outsider);

        $this->loginAs($outsider, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('unmarkCompleted', ['activityId' => $activity->getId()->toRfc4122(), 'profileId' => $profile->getId()->toRfc4122()]);
            self::fail('undoing a profile completion the teacher does not hold must be refused');
        } catch (AccessDeniedException) {
        }

        self::assertSame(1, $this->completionCount());
    }

    /** A by-profile activity has no individual completion owner: an empty profileId must not create a stray personal completion instead. */
    public function testMarkCompletedWithoutAProfileIsDeniedForAByProfileActivity(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity, , $tutor] = $this->byProfileActivityHeldBy($centre, $this->teacher('tutor'));

        $this->loginAs($tutor, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('markCompleted', ['activityId' => $activity->getId()->toRfc4122()]);
            self::fail('a by-profile activity has no personal completion to mark');
        } catch (AccessDeniedException) {
        }

        self::assertSame(0, $this->completionCount());
    }

    public function testMarkCompletedIgnoresAnActivityFromAnotherCentre(): void
    {
        $centre        = $this->centre();
        $other         = $this->otherCentre();
        $otherCategory = $this->category($other);
        $foreign       = $this->activity($otherCategory, 'Ajena');
        $teacher       = $this->teacher('docente');
        $this->persist($centre, $other, $otherCategory, $foreign, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('markCompleted', ['activityId' => $foreign->getId()->toRfc4122()]);

        self::assertSame(0, $this->completionCount());
    }

    /** Documents already in a folder when it gets linked to an activity become that activity's submissions for the occurrence open right now. */
    public function testLinkingAFolderAdoptsItsExistingDocumentsAsThisYearsSubmissions(): void
    {
        self::mockTime('2026-10-10 10:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $admin    = $this->admin();
        $document = $this->documentWithApprovedRevision($folder, $admin);
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $admin, $document);
        self::assertNull($document->getActivityCycleYear(), 'not a submission while the folder backs no activity');

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component
            ->set('formTitle', 'Actividad')
            ->set('formStartDay', '1')->set('formStartMonth', '10')
            ->set('formEndDay', '31')->set('formEndMonth', '10')
            ->set('formFolderId', $folder->getId()->toRfc4122())
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\DocumentRepository $documents */
        $documents = self::getContainer()->get(\App\Repository\DocumentRepository::class);
        self::assertSame(2026, $documents->findById($document->getId()->toRfc4122())?->getActivityCycleYear());
    }

    // ── Overall submission progress on the card ───────────────────────────────

    /**
     * @return array{EducationalCentre, ActivityCategory, Folder, Teacher} an Oct 1–31 by-profile
     *         activity with two expected submissions, one of them sent and waiting for approval;
     *         the teacher returned manages the folder
     */
    private function activityWithOneOfTwoSubmitted(): array
    {
        self::mockTime('2025-10-10 10:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $manager  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Coordinación');
        $folder->addUploadProfile($a);
        $folder->addUploadProfile($b);
        $folder->addResponsibleProfile($manager);
        $activity = $this->activity($category, 'Memoria')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $coordinator = $this->teacher('coordinador');
        $uploader    = $this->teacher('subidor');
        $this->persist(
            $centre, $category, $folder->getDocumentSection(), $folder, $a, $b, $manager, $activity, $coordinator, $uploader,
            new SpecificProfileAssignment($manager, null, $coordinator),
        );
        $document    = (new Document($folder, 'Perfil A'))->setUploadProfile($a);
        $this->deliverFor($document, $activity);
        $file        = new DocumentFile(hash('sha256', 'memoria'), 'x', 'application/pdf', 'x.pdf', 1);
        $revision    = new DocumentRevision($document, 1, $file, true, $uploader);
        $document->getRevisions()->add($revision);
        $this->persist($file, $document, $revision);

        return [$centre, $category, $folder, $coordinator];
    }

    /**
     * @return array{EducationalCentre, ActivityCategory, Teacher, SpecificProfile, SpecificProfile, Activity} a teacher holding the two
     *         upload profiles of an Oct 1–31 by-profile activity: two empty submission rows
     */
    private function teacherWithTwoEmptyRows(): array
    {
        self::mockTime('2025-10-10 10:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $folder->addUploadProfile($a);
        $folder->addUploadProfile($b);
        $activity = $this->activity($category, 'Memoria')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $teacher  = $this->teacher('docente');
        $year     = (new \App\Entity\AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $year->addTeacher($teacher);
        $this->persist($centre, $year, $category, $folder->getDocumentSection(), $folder, $a, $b, $activity, $teacher, new SpecificProfileAssignment($a, null, $teacher), new SpecificProfileAssignment($b, null, $teacher));

        return [$centre, $category, $teacher, $a, $b, $activity];
    }

    public function testALinkWithASlotLandsOnThatEmptyRow(): void
    {
        [$centre, $category, $teacher, , $b, $activity] = $this->teacherWithTwoEmptyRows();
        $this->loginAs($teacher, $centre);

        // As the links of the dashboard and the calendar do (ActivityDashboardItem::linkParams()): category, activity and slot.
        $crawler = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
            'initialSlotKey'    => $b->getId()->toRfc4122() . ':::',
        ], $this->client)->render()->crawler();

        $landed = $crawler->filter('[data-role=submission-row][data-scroll-into-view-focus-value=true]');
        self::assertCount(1, $landed, 'only the row asked for is focused');
        self::assertStringContainsString('Perfil B', $landed->text());
        self::assertCount(0, $crawler->filter('[data-activity-submissions-target=bulk]'), 'no zone for several files at once any more');
        self::assertCount(2, $crawler->filter('[data-activity-submissions-target=dropzone][tabindex="0"]'));
    }

    public function testARejectedSubmissionShowsItsReasonAndAFormForANewVersionToItsAuthor(): void
    {
        self::mockTime('2025-10-10 10:00:00');
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $a        = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $folder->addUploadProfile($a);
        // Individual scope: the author has no active revision to go by, which is what used to leave
        // her without any way to answer the rejection.
        $activity = $this->activity($category, 'Memoria')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::Individual);
        $author   = $this->teacher('autora');
        $reviewer = $this->teacher('revisor');
        $year     = (new \App\Entity\AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $year->addTeacher($author);
        $this->persist($centre, $year, $category, $folder->getDocumentSection(), $folder, $a, $activity, $author, $reviewer, new SpecificProfileAssignment($a, null, $author));
        $document = (new Document($folder, 'Perfil A'))->setUploadProfile($a);
        $this->deliverFor($document, $activity, null, $author);
        $file     = new DocumentFile(hash('sha256', 'm'), 'x', 'application/pdf', 'm.pdf', 1);
        $revision = new DocumentRevision($document, 1, $file, true, $author);
        $revision->reject($reviewer, 'Falta la firma de la dirección');
        $document->getRevisions()->add($revision);
        $this->persist($file, $document, $revision);

        /** @var \App\Service\DocumentTreeAccessChecker $access */
        $access = self::getContainer()->get(\App\Service\DocumentTreeAccessChecker::class);
        self::assertSame($revision, $document->getLastRejectedRevision());
        self::assertTrue($access->canResubmitRejected($author, $document));
        self::assertFalse($access->canResubmitRejected($reviewer, $document), 'only the author answers a rejection');

        $this->loginAs($author, $centre);
        $crawler = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client)->render()->crawler();

        self::assertStringContainsString('Falta la firma de la dirección', $crawler->html());
        self::assertStringContainsString('fue rechazada por', $crawler->html());
        self::assertCount(1, $crawler->filter('form[action$="/revisiones"][data-controller="file-drop"]'), 'a new-version form right under the row');

        // A new version replaces it: the document is no longer "rejected, waiting".
        $document->getRevisions()->add(new DocumentRevision($document, 2, $file, true, $author));
        self::assertNull($document->getLastRejectedRevision());
    }

    public function testNextLandsOnTheFirstEmptyRowAndAMalformedKeyOnNone(): void
    {
        [$centre, $category, $teacher, , , $activity] = $this->teacherWithTwoEmptyRows();
        $this->loginAs($teacher, $centre);

        $render = fn (string $key) => $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
            'initialSlotKey'    => $key,
        ], $this->client)->render()->crawler();

        self::assertCount(1, $render('next')->filter('[data-role=submission-row][data-scroll-into-view-focus-value=true]'));
        self::assertCount(0, $render('"><script>')->filter('[data-scroll-into-view-focus-value=true]'));
    }

    public function testAnObligationStillToDoLinksToItsOwnRow(): void
    {
        [$centre, , $teacher, $a] = $this->teacherWithTwoEmptyRows();

        /** @var \App\Service\ActivityObligationFinder $finder */
        $finder = self::getContainer()->get(\App\Service\ActivityObligationFinder::class);
        $items  = $finder->forTeacher($teacher, $centre);

        self::assertCount(2, $items);
        $slots = array_map(static fn ($i): string => $i->linkParams()['slot'] ?? '', $items);
        self::assertContains($a->getId()->toRfc4122() . ':::', $slots);
    }

    public function testTheFolderManagerSeesTheOverallProgressOnTheCard(): void
    {
        [$centre, $category, , $coordinator] = $this->activityWithOneOfTwoSubmitted();

        $this->loginAs($coordinator, $centre);
        $html = (string) $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client)->render()->crawler()->html();

        self::assertStringContainsString('1/2 entregadas', $html);
        self::assertStringContainsString('1 por aprobar', $html);
    }

    public function testATeacherWhoNeitherManagesNorReviewsTheFolderDoesNotSeeIt(): void
    {
        [$centre, $category] = $this->activityWithOneOfTwoSubmitted();
        $teacher = $this->teacher('docente');
        $this->persist($teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);
        $component->set('showAllProfiles', true);
        $html = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('Memoria', $html, 'the activity itself is listed');
        self::assertStringNotContainsString('entregadas', $html);
    }

    /** Landing from "Revisiones pendientes" or the bell: the highlighted submission's activity opens with its full submission list expanded. */
    public function testAHighlightedSubmissionOpensItsCategoryWithEverySubmissionExpanded(): void
    {
        [$centre, $category, $folder, $coordinator] = $this->activityWithOneOfTwoSubmitted();
        $activity = $folder->getActivity();
        self::assertNotNull($activity);
        /** @var \App\Repository\DocumentRepository $documents */
        $documents  = self::getContainer()->get(\App\Repository\DocumentRepository::class);
        $submission = $documents->findByFolder($folder)[0];

        $this->loginAs($coordinator, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'                     => $centre,
            'initialHighlightDocumentId' => $submission->getId()->toRfc4122(),
        ], $this->client);

        self::assertSame($category->getId()->toRfc4122(), $this->stringProp($component, 'currentCategoryId'));
        self::assertContains($activity->getId()->toRfc4122(), $this->stringListProp($component, 'expandedAllSubmissions'));
        self::assertSame($submission->getId()->toRfc4122(), $this->stringProp($component, 'highlightedDocumentId'));
    }

    // ── Responsible profiles / manual completion stats ──────────────────────────

    public function testSaveActivitySavesResponsibleProfiles(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de Estudios');
        $admin    = $this->admin();
        $this->persist($centre, $category, $profile, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad con responsable')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', '')
            ->set('formResponsibleProfileKeys', [$profile->getId()->toRfc4122()])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        self::assertCount(1, $created[0]->getResponsibleProfiles());
    }

    public function testSaveActivityClearsResponsibleProfilesWhenAFolderIsSet(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de Estudios');
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $category->getId()->toRfc4122(),
        ], $this->client);

        $component
            ->set('formTitle', 'Actividad con carpeta')
            ->set('formStartDay', '1')->set('formStartMonth', '9')
            ->set('formEndDay', '30')->set('formEndMonth', '6')
            ->set('formFolderId', $folder->getId()->toRfc4122())
            ->set('formResponsibleProfileKeys', [$profile->getId()->toRfc4122()])
            ->call('saveActivity');

        $this->em->clear();
        /** @var \App\Repository\ActivityRepository $activities */
        $activities = self::getContainer()->get(\App\Repository\ActivityRepository::class);
        $reloadedCategory = self::getContainer()->get(\App\Repository\ActivityCategoryRepository::class)->findByIdAndCentre($category->getId()->toRfc4122(), $centre);
        self::assertNotNull($reloadedCategory);
        $created = $activities->findByCategory($reloadedCategory);
        self::assertCount(1, $created);
        self::assertCount(0, $created[0]->getResponsibleProfiles(), 'a folder-backed activity has no responsible profiles of its own');
    }

    public function testManualCompletionButtonIsHiddenFromATeacherTheActivityDoesNotApplyTo(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        [$activity] = $this->restrictedManualActivityHeldBy($centre, $this->teacher('tutor'));
        $outsider = $this->teacher('ajeno');
        $this->persist($outsider);

        $this->loginAs($outsider, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $activity->getCategory()->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('Marcar como completada', $html);
    }

    public function testManualCompletionButtonIsShownForAnApplicableTeacher(): void
    {
        $centre = $this->centre();
        $this->persist($centre);
        $tutor = $this->teacher('tutor');
        [$activity] = $this->restrictedManualActivityHeldBy($centre, $tutor);

        $this->loginAs($tutor, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre'            => $centre,
            'initialCategoryId' => $activity->getCategory()->getId()->toRfc4122(),
            'initialActivityId' => $activity->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Marcar como completada', $html);
    }

    public function testToggleManualCompletionForTeacherIsGrantedForAnAdmin(): void
    {
        $centre   = $this->centre();
        $year     = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $target   = $this->teacher('docente');
        $target->addAcademicYear($year);
        $admin = $this->admin();
        $this->persist($centre, $year, $category, $activity, $target, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleManualCompletionForTeacher', ['activityId' => $activity->getId()->toRfc4122(), 'teacherId' => $target->getId()->toRfc4122()]);

        self::assertSame(1, $this->completionCount());

        // Toggling again undoes it.
        $component->call('toggleManualCompletionForTeacher', ['activityId' => $activity->getId()->toRfc4122(), 'teacherId' => $target->getId()->toRfc4122()]);
        self::assertSame(0, $this->completionCount());
    }

    /** A teacher holding the activity's own responsible profile (not RESPONSIBILITIES) may also act on someone else's behalf, same as a responsable de calidad/admin. */
    public function testToggleManualCompletionForTeacherIsGrantedForATeacherHoldingOnlyTheResponsibleProfile(): void
    {
        $centre   = $this->centre();
        $year     = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $category = $this->category($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de Estudios');
        $activity = $this->activity($category)->addResponsibleProfile($profile);
        $manager  = $this->teacher('jefatura');
        $assign   = new SpecificProfileAssignment($profile, null, $manager);
        $target   = $this->teacher('docente');
        $target->addAcademicYear($year);
        $this->persist($centre, $year, $category, $profile, $activity, $manager, $assign, $target);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleManualCompletionForTeacher', ['activityId' => $activity->getId()->toRfc4122(), 'teacherId' => $target->getId()->toRfc4122()]);

        self::assertSame(1, $this->completionCount());
    }

    public function testToggleManualCompletionForTeacherIsDeniedForARandomTeacher(): void
    {
        $centre   = $this->centre();
        $year     = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $target   = $this->teacher('docente');
        $target->addAcademicYear($year);
        $stranger = $this->teacher('ajeno');
        $this->persist($centre, $year, $category, $activity, $target, $stranger);

        $this->loginAs($stranger, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);

        try {
            $component->call('toggleManualCompletionForTeacher', ['activityId' => $activity->getId()->toRfc4122(), 'teacherId' => $target->getId()->toRfc4122()]);
            self::fail('a teacher without RESPONSIBILITIES must not toggle another teacher\'s completion');
        } catch (AccessDeniedException) {
        }

        self::assertSame(0, $this->completionCount());
    }

    public function testToggleManualCompletionForTeacherIsANoOpForATeacherOutsideARestriction(): void
    {
        $centre = $this->centre();
        $year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $this->persist($centre, $year);
        [$activity] = $this->restrictedManualActivityHeldBy($centre, $this->teacher('tutor'));
        $outsider = $this->teacher('ajeno');
        $outsider->addAcademicYear($year);
        $admin = $this->admin();
        $this->persist($outsider, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre], $this->client);
        $component->call('toggleManualCompletionForTeacher', ['activityId' => $activity->getId()->toRfc4122(), 'teacherId' => $outsider->getId()->toRfc4122()]);

        self::assertSame(0, $this->completionCount(), 'an admin cannot complete a restricted activity on behalf of a teacher it does not apply to');
    }

    public function testNewActivityAsksForTheCategoryAndOpensItsForm(): void
    {
        $centre = $this->centre();
        $parent = $this->category($centre, 'Programaciones');
        $child  = $this->category($centre, 'De FP');
        $child->setParent($parent);
        $admin = $this->admin();
        $this->persist($centre, $parent, $child, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialNew' => true], $this->client);
        self::assertStringContainsString('Programaciones › De FP', $component->render()->crawler()->html());

        $component->call('addActivityIn', ['id' => $child->getId()->toRfc4122()]);
        /** @var ActivityBrowserComponent $browser */
        $browser = $component->component();
        self::assertSame($child->getId()->toRfc4122(), $browser->currentCategoryId);
        self::assertTrue($browser->activityFormOpen);
        self::assertFalse($browser->choosingCategory);
    }

    public function testNewActivityMeansNothingToWhoCannotCreateThem(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $this->category($centre), $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $centre, 'initialNew' => true], $this->client);
        self::assertStringNotContainsString('¿En qué categoría', $component->render()->crawler()->html());
    }
}
