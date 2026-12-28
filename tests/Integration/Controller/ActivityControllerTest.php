<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySubmissionScope;
use App\Entity\AllowedFileFormat;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\DocumentRepository;
use App\Repository\EmailNotificationLogRepository;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class ActivityControllerTest extends ControllerTestCase
{
    use ClockSensitiveTrait;

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function folder(EducationalCentre $centre): Folder
    {
        $section = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');

        return (new Folder())->setDocumentSection($section)->setName('Carpeta');
    }

    private function category(EducationalCentre $centre): ActivityCategory
    {
        return (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
    }

    private function activity(ActivityCategory $category): Activity
    {
        return (new Activity())->setCategory($category)->setTitle('Actividad')->setStart(1, 9)->setEnd(30, 6);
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
        $path = tempnam(sys_get_temp_dir(), 'activity_controller_test_');
        self::assertNotFalse($path);
        file_put_contents($path, $content);

        return new UploadedFile($path, $originalName, 'application/pdf', null, true);
    }

    // ── index() tab gating ───────────────────────────────────────────────────

    public function testEditTabIsForcedBackToMineWithoutResponsibilitiesPermission(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', '/actividades?tab=edit');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pestañas de Actividades', $body);
        self::assertStringContainsString('MyActivitiesComponent', $body);
        self::assertStringNotContainsString('Nueva categoría', $body);
    }

    public function testAnOldLinkToEditCategoriesOpensAllTheActivities(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $this->client->request('GET', '/actividades?tab=edit');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Pestañas de Actividades', $body);
        self::assertStringContainsString('ActivityBrowserComponent', $body);
        self::assertStringContainsString('Nueva categoría', $body);
        self::assertCount(3, $this->client->getCrawler()->filter('nav[aria-label="Pestañas de Actividades"] a'));
    }

    public function testABareVisitDefaultsToTheMineTab(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', '/actividades');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('aria-current="page"', $body);
        self::assertMatchesRegularExpression('/tab=mine"\s*\n?\s*aria-current="page"/', $body);
    }

    /**
     * A link carrying category/activity (dashboard widget, calendar, notification bell, search
     * results…) always means "open this specific activity in the tree" — it must win over the new
     * "mine" default even without an explicit ?tab=view.
     */
    public function testACategoryDeepLinkOpensTheViewTabEvenWithoutAnExplicitTabParam(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $teacher);
        $categoryId = $category->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', "/actividades?category={$categoryId}");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $body = (string) $this->client->getResponse()->getContent();
        self::assertMatchesRegularExpression('/tab=view"\s*\n?\s*aria-current="page"/', $body);
    }

    // ── uploadSubmissions() ──────────────────────────────────────────────────

    public function testUploadSubmissionsOnAnActivityWithoutAFolderIs404(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $activity = $this->activity($category);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
        ]);

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    public function testUploadSubmissionsCreatesADocumentForAByProfileSlot(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);
        $activityId = $activity->getId()->toRfc4122();

        // Compute the slot key the same way the server will: profileId:::  (no listItem/nameListItem/teacher segments).
        $slotKey = $profile->getId()->toRfc4122() . ':::';

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $slotKey]],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        $docs      = $documents->findByFolder($folder);
        self::assertCount(1, $docs);
        self::assertSame('Secretario/a', $docs[0]->getName());
        $activeRevision = $docs[0]->getActiveRevision();
        self::assertNotNull($activeRevision);
        self::assertSame('secretario', $activeRevision->getUploadedBy()->getUsername());
    }

    /** The same notice as an upload in the tree: a delivery to a folder that requires review reaches whoever reviews it. */
    public function testUploadSubmissionsNotifiesTheReviewersWhenTheFolderRequiresReview(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $reviewProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor');
        $folder->addReviewProfile($reviewProfile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);
        $reviewer   = $this->teacher('revisor')->setEmail('revisor@example.com');
        $reviewing  = new SpecificProfileAssignment($reviewProfile, null, $reviewer);

        $this->persist(
            $centre, $category, $folder->getDocumentSection(), $folder, $profile, $reviewProfile, $activity, $teacher, $assignment, $reviewer, $reviewing,
            (new SettingDefinition())->setKey('notifications.pending_review_notification_mode')->setType(SettingType::Choice)->setDefaultValue('individual')->setChoices('disabled,individual,daily_digest')->setTeacherScope(true),
            (new SettingDefinition())->setKey('notifications.email_notifications_enabled')->setType(SettingType::Boolean)->setDefaultValue('true')->setTeacherScope(true),
            (new SettingDefinition())->setKey('notifications.email_log_enabled')->setType(SettingType::Boolean)->setDefaultValue('true')->setCentreScope(true),
        );
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $profile->getId()->toRfc4122() . ':::']],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        /** @var EmailNotificationLogRepository $logs */
        $logs    = self::getContainer()->get(EmailNotificationLogRepository::class);
        $entries = $logs->findAll();
        self::assertCount(1, $entries);
        self::assertSame('pending_review_reminder', $entries[0]->getEventKey());
    }

    public function testUploadSubmissionsReturnsToTheDashboardWhenAskedTo(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $profile->getId()->toRfc4122() . ':::']],
            'return' => 'dashboard',
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertStringEndsWith($this->client->getContainer()->get('router')->generate('app_dashboard'), (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testUploadSubmissionsReturnsToMyActivitiesWhenAskedTo(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $profile->getId()->toRfc4122() . ':::']],
            'return' => 'mine',
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertStringEndsWith('/actividades?tab=mine', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testUploadSubmissionsRejectedWhenTheFormatIsNotAllowed(): void
    {
        $centre  = $this->centre();
        $category = $this->category($centre);
        $folder  = $this->folder($centre);
        $folder->setAllowedFormats([AllowedFileFormat::Image]);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $activity   = $this->activity($category)->setFolder($folder);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);
        $activityId = $activity->getId()->toRfc4122();
        $slotKey    = $profile->getId()->toRfc4122() . ':::';

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $slotKey]],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')], // a PDF, not an image
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(0, $documents->findByFolder($folder));
    }

    public function testUploadSubmissionsRejectedWithInvalidCsrfToken(): void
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
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => 'invalido',
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testUploadSubmissionsWithNoFilesFlashesAnErrorWithoutCreatingAnything(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $activity = $this->activity($category)->setFolder($folder);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $activity, $teacher);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(0, $documents->findByFolder($folder));
    }

    public function testUploadSubmissionsSkipsASlotTheTeacherIsNotAllowedToFill(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        $activity = $this->activity($category)->setFolder($folder);
        // $stranger holds NO assignment to $profile at all.
        $stranger = $this->teacher('ajeno');

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $stranger);
        $activityId = $activity->getId()->toRfc4122();
        $slotKey    = $profile->getId()->toRfc4122() . ':::';

        $this->loginAs($stranger, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $slotKey]],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(0, $documents->findByFolder($folder), 'created=0 because the only submitted file matched a slot the uploader may not fill');
    }

    public function testUploadSubmissionsSkipsAnUnknownSlotKey(): void
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $activity = $this->activity($category)->setFolder($folder);
        $admin    = $this->admin();
        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => 'clave-inventada-que-no-existe']],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(0, $documents->findByFolder($folder));
    }

    /**
     * A file large enough to trip either size guard (the Content-Length/post_max_size check or the
     * per-file limit of UploadLimits — whichever fires first under this environment's php.ini)
     * must be rejected without creating anything.
     */
    public function testUploadSubmissionsRejectsAnOversizedFileAndCreatesNothing(): void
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
        $activityId = $activity->getId()->toRfc4122();
        $slotKey    = $profile->getId()->toRfc4122() . ':::';

        $path = tempnam(sys_get_temp_dir(), 'activity_controller_test_');
        self::assertNotFalse($path);
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        fseek($handle, 20 * 1024 * 1024, SEEK_SET);
        fwrite($handle, 'x');
        fclose($handle);
        $oversized = new UploadedFile($path, 'grande.pdf', 'application/pdf', null, true);

        $this->loginAs($teacher, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $slotKey]],
        ], [
            'files' => [0 => $oversized],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(0, $documents->findByFolder($folder));
    }

    /**
     * Regression test for the index-desync bug: browsers (mobile Safari included) can omit an
     * untouched <input type="file"> entirely from the multipart body, so files[]/items[] MUST use
     * the SAME explicit index rather than relying on PHP's implicit renumbering of files[] — a
     * request presenting only index 1 (index 0 missing entirely, as if the first dropzone's input
     * was never touched) must still land in the row items[1] names, not be silently misattributed
     * to items[0].
     */
    public function testUploadSubmissionsHandlesAGapInFileIndicesWithoutDesync(): void
    {
        $centre = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profileA = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $profileB = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $folder->addUploadProfile($profileA);
        $folder->addUploadProfile($profileB);
        $activity = $this->activity($category)->setFolder($folder);
        $admin    = $this->admin();

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profileA, $profileB, $activity, $admin);
        $activityId = $activity->getId()->toRfc4122();
        $slotKeyB   = $profileB->getId()->toRfc4122() . ':::';

        $this->loginAs($admin, $centre);
        // Only index 1 is present in the request — as a browser that skipped an untouched
        // index-0 dropzone would send — and its slotKey names profile B, not A.
        $this->client->request(
            'POST',
            "/actividades/{$activityId}/entregas/subir",
            [
                '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
                'items'  => [1 => ['slotKey' => $slotKeyB]],
            ],
            ['files' => [1 => $this->uploadedFile('contenido')]],
        );

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        $docs      = $documents->findByFolder($folder);
        self::assertCount(1, $docs, 'the file at index 1 must be attributed to profile B (its own items[1] row), not silently dropped or misfiled');
        self::assertSame('Perfil B', $docs[0]->getName());
    }

    /**
     * Regression test for the Individual-scope misattribution bug: when a folder MANAGER uploads on
     * behalf of a specific teacher's Individual-scope slot, the created document must record that
     * teacher as the uploader ($slot->teacher), not the manager who physically submitted it — or
     * resolveSlot() would never again recognise the slot as filled from that teacher's own
     * perspective.
     */
    public function testUploadSubmissionsAttributesAnIndividualSlotToItsOwnTeacherNotTheManager(): void
    {
        $centre = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $responsibleProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefe/a de Estudios');
        $folder->addResponsibleProfile($responsibleProfile);
        $tutorProfile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutor/a');
        $folder->addUploadProfile($tutorProfile);

        $activity = $this->activity($category)->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::Individual);

        $manager           = $this->teacher('jefatura_estudios');
        $managerAssignment = new SpecificProfileAssignment($responsibleProfile, null, $manager);
        $tutor             = $this->teacher('tutor');
        $tutorAssignment   = new SpecificProfileAssignment($tutorProfile, null, $tutor);

        $this->persist(
            $centre, $category, $folder->getDocumentSection(), $folder,
            $responsibleProfile, $tutorProfile, $activity,
            $manager, $managerAssignment, $tutor, $tutorAssignment,
        );
        $activityId = $activity->getId()->toRfc4122();
        $slotKey    = $tutorProfile->getId()->toRfc4122() . ':::' . $tutor->getId()->toRfc4122();

        // The MANAGER submits on the tutor's behalf.
        $this->loginAs($manager, $centre);
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $slotKey]],
        ], [
            'files' => [0 => $this->uploadedFile('contenido')],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect());

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        $docs      = $documents->findByFolder($folder);
        self::assertCount(1, $docs);
        $activeRevision = $docs[0]->getActiveRevision();
        self::assertNotNull($activeRevision);
        self::assertSame('tutor', $activeRevision->getUploadedBy()->getUsername(), 'the submission must be recorded under the tutor, not the manager who physically uploaded it');
    }

    /** A slot resolveSlot() already finds a document for must never receive a second, duplicate document. */
    public function testUploadSubmissionsSkipsASlotThatAlreadyHasADocument(): void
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
        $activityId = $activity->getId()->toRfc4122();
        $slotKey    = $profile->getId()->toRfc4122() . ':::';

        $this->loginAs($teacher, $centre);
        $requestPayload = static fn () => [
            'items' => [0 => ['slotKey' => $slotKey]],
        ];

        // First upload fills the slot.
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", array_merge(
            ['_token' => $this->csrfToken('activity_submission_upload_' . $activityId)],
            $requestPayload(),
        ), ['files' => [0 => $this->uploadedFile('primero')]]);
        self::assertTrue($this->client->getResponse()->isRedirect());

        // A second attempt at the SAME slot must be ignored, not create a duplicate document.
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", array_merge(
            ['_token' => $this->csrfToken('activity_submission_upload_' . $activityId)],
            $requestPayload(),
        ), ['files' => [0 => $this->uploadedFile('segundo')]]);

        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        self::assertCount(1, $documents->findByFolder($folder), 'a duplicate submission to an already-filled slot must never create a second document');
    }

    // ── Enforced deadlines ───────────────────────────────────────────────────

    /**
     * @return array{0: Activity, 1: SpecificProfile, 2: Teacher, 3: EducationalCentre}
     */
    private function strictSubmissionSetup(bool $start, bool $end, int $grace = 0): array
    {
        $centre   = $this->centre();
        $category = $this->category($centre);
        $folder   = $this->folder($centre);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Secretario/a');
        $folder->addUploadProfile($profile);
        // Non-wrapping range 1/3 – 30/6 so "before start" / "after end" is unambiguous under mockTime.
        $activity   = (new Activity())->setCategory($category)->setTitle('Actividad')->setStart(1, 3)->setEnd(30, 6);
        $activity->setFolder($folder)->setStartDateEnforced($start)->setEndDateEnforced($end)->setEndDateGraceDays($grace);
        $teacher    = $this->teacher('secretario');
        $assignment = new SpecificProfileAssignment($profile, null, $teacher);

        $this->persist($centre, $category, $folder->getDocumentSection(), $folder, $profile, $activity, $teacher, $assignment);

        return [$activity, $profile, $teacher, $centre];
    }

    private function submit(Activity $activity, SpecificProfile $profile): void
    {
        $activityId = $activity->getId()->toRfc4122();
        $this->client->request('POST', "/actividades/{$activityId}/entregas/subir", [
            '_token' => $this->csrfToken('activity_submission_upload_' . $activityId),
            'items'  => [0 => ['slotKey' => $profile->getId()->toRfc4122() . ':::']],
        ], ['files' => [0 => $this->uploadedFile('contenido')]]);
    }

    private function folderDocsCount(Activity $activity): int
    {
        $this->em->clear();
        /** @var DocumentRepository $documents */
        $documents = self::getContainer()->get(DocumentRepository::class);
        $folder    = $activity->getFolder();
        self::assertNotNull($folder);

        return count($documents->findByFolder($folder));
    }

    public function testUploadSubmissionsBlockedBeforeTheEnforcedStartDate(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        [$activity, $profile, $teacher, $centre] = $this->strictSubmissionSetup(start: true, end: true);

        $this->loginAs($teacher, $centre);
        $this->submit($activity, $profile);

        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertSame(0, $this->folderDocsCount($activity));
    }

    public function testUploadSubmissionsAllowedInsideTheGracePeriod(): void
    {
        self::mockTime('2026-07-03 12:00:00'); // deadline 30/6 + 7 grace days
        [$activity, $profile, $teacher, $centre] = $this->strictSubmissionSetup(start: true, end: true, grace: 7);

        $this->loginAs($teacher, $centre);
        $this->submit($activity, $profile);

        self::assertSame(1, $this->folderDocsCount($activity));
    }

    public function testUploadSubmissionsBlockedAfterTheGracePeriodExpires(): void
    {
        self::mockTime('2026-07-15 12:00:00');
        [$activity, $profile, $teacher, $centre] = $this->strictSubmissionSetup(start: true, end: true, grace: 7);

        $this->loginAs($teacher, $centre);
        $this->submit($activity, $profile);

        self::assertSame(0, $this->folderDocsCount($activity));
    }

    public function testUploadSubmissionsAllowedForAFolderResponsibleOutOfPeriod(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        [$activity, $profile, $teacher, $centre] = $this->strictSubmissionSetup(start: true, end: true);
        $activity->getFolder()?->addResponsibleProfile($profile); // $teacher already holds $profile
        $this->flush();

        $this->loginAs($teacher, $centre);
        $this->submit($activity, $profile);

        self::assertSame(1, $this->folderDocsCount($activity));
    }

    public function testUploadSubmissionsUnrestrictedWhenTheEnforceFlagsAreOff(): void
    {
        self::mockTime('2026-02-01 12:00:00');
        [$activity, $profile, $teacher, $centre] = $this->strictSubmissionSetup(start: false, end: false);

        $this->loginAs($teacher, $centre);
        $this->submit($activity, $profile);

        self::assertSame(1, $this->folderDocsCount($activity));
    }
}
