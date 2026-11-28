<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class NotificationBellComponentTest extends ControllerTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use \App\Tests\Support\RecordsDeliveries;

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    public function testShowsNoBadgeWhenNothingIsPending(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('No tienes nada pendiente.', $html);
    }

    public function testListsAPendingActivityDeadline(): void
    {
        self::mockTime('2025-09-15 10:00:00');

        $centre   = $this->centre();
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $activity = (new Activity())->setCategory($category)->setTitle('Lectura de la política de calidad')->setStart(1, 9)->setEnd(30, 9);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $activity, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Lectura de la política de calidad', $html);
        self::assertSame(1, $component->component()->getTotal());
    }

    public function testTheBadgeCountsOnlyWhatIsUrgentAndTheDropdownStillListsEverything(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        // Past its deadline, due in three days, and due in a month and a half.
        $overdue  = (new Activity())->setCategory($category)->setTitle('Vencida')->setStart(1, 9)->setEnd(30, 9);
        $soon     = (new Activity())->setCategory($category)->setTitle('Próxima')->setStart(1, 10)->setEnd(8, 10);
        $far      = (new Activity())->setCategory($category)->setTitle('Lejana')->setStart(1, 10)->setEnd(30, 11);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $overdue, $soon, $far, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);
        $html      = (string) $component->render()->crawler()->html();

        self::assertSame(3, $component->component()->getTotal());
        self::assertSame(2, $component->component()->getUrgentCount(), 'the one due in a month and a half is not urgent');
        self::assertStringContainsString('2 urgentes · 3 en total', $html);
        self::assertStringContainsString('Lejana', $html, 'it is still in the list');
        self::assertStringContainsString('Ver todas mis actividades', $html);
        self::assertStringContainsString('Notificaciones: 2 urgentes. Total: 3', $html);
    }

    public function testWithNothingUrgentTheBellShowsAQuietDotInsteadOfANumber(): void
    {
        self::mockTime('2025-10-05 10:00:00');

        $centre   = $this->centre();
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $far      = (new Activity())->setCategory($category)->setTitle('Lejana')->setStart(1, 10)->setEnd(30, 11);
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $far, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);
        $crawler   = $component->render()->crawler();

        self::assertSame(1, $component->component()->getTotal());
        self::assertSame(0, $component->component()->getUrgentCount());
        self::assertCount(0, $crawler->filter('button span.bg-red-500'), 'no red badge');
        self::assertCount(1, $crawler->filter('button span.bg-gray-300'), 'a quiet dot tells there is something');
        self::assertStringContainsString('Nada urgente · 1 en total', $crawler->html());
    }

    /**
     * The bell only ever shows what's personally the teacher's own to review (see
     * PendingReviewFinder's docblock) — the quality-manager role alone isn't enough, so this
     * fixture also assigns the manager a review profile on the folder.
     */
    public function testListsAPendingRevisionForAQualityManagerWhoHoldsTheReviewProfile(): void
    {
        $centre  = $this->centre();
        $manager = $this->teacher('gestor');
        $centre->addQualityManager($manager);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor')->setPosition(0);
        $uploader = $this->teacher('subidor');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección')->setPosition(0);
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta de calidad')->setPosition(0);
        $folder->addReviewProfile($profile, null);
        $assignment = new SpecificProfileAssignment($profile, null, $manager);
        $document   = new Document($folder, 'Acta de la reunión');
        $file       = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision   = new DocumentRevision($document, 1, $file, true, $uploader);
        $this->persist($centre, $manager, $profile, $assignment, $uploader, $section, $folder, $document, $file, $revision);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Acta de la reunión', $html);
        self::assertStringContainsString('Subido por', $html);
        // A document of a folder that backs no activity is not a delivery.
        self::assertStringContainsString('Documentos pendientes de revisar', $html);
        self::assertStringNotContainsString('Entregas pendientes de revisar', $html);

        // Deep-links straight to the section/folder/document, not just the tree's landing page
        // (rendered HTML entity-encodes the query string's '&' as '&amp;').
        $expectedUrl = sprintf(
            '/arbol-documental?section=%s&amp;folder=%s&amp;document=%s',
            $section->getId()->toRfc4122(),
            $folder->getId()->toRfc4122(),
            $document->getId()->toRfc4122(),
        );
        self::assertStringContainsString($expectedUrl, $html);
    }

    public function testBadgeCombinesActivitiesAndPendingReviews(): void
    {
        self::mockTime('2025-09-15 10:00:00');

        $centre   = $this->centre();
        $manager  = $this->teacher('gestor');
        $centre->addQualityManager($manager);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor')->setPosition(0);
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $activity = (new Activity())->setCategory($category)->setTitle('Actividad')->setStart(1, 9)->setEnd(30, 9);
        $uploader = $this->teacher('subidor');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección')->setPosition(0);
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta')->setPosition(0);
        $folder->addReviewProfile($profile, null);
        $assignment = new SpecificProfileAssignment($profile, null, $manager);
        $document   = new Document($folder, 'Acta');
        $file       = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision   = new DocumentRevision($document, 1, $file, true, $uploader);
        $this->persist($centre, $manager, $profile, $assignment, $category, $activity, $uploader, $section, $folder, $document, $file, $revision);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        self::assertSame(2, $component->component()->getTotal());

        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('Actividades pendientes de completar', $html);
        self::assertStringContainsString('Documentos pendientes de revisar', $html);
    }

    /** A new revision of a document model waiting for review is said to be a model, not a delivery (nor any document). */
    public function testAModelRevisionPendingReviewIsListedAsAModel(): void
    {
        $centre  = $this->centre();
        $manager = $this->teacher('gestor');
        $centre->addQualityManager($manager);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Revisor')->setPosition(0);
        $section = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección')->setPosition(0);
        $folder  = (new Folder())->setDocumentSection($section)->setName('Modelos')->setPosition(0);
        $folder->addReviewProfile($profile, null);
        $this->persist($centre, $manager, $profile, new SpecificProfileAssignment($profile, null, $manager), $section, $folder);

        /** @var \App\Service\Form\FormModelService $models */
        $models = self::getContainer()->get(\App\Service\Form\FormModelService::class);
        $model  = $models->create($folder, 'Memoria de departamento', null);
        $models->saveDraft($model, ['version' => 1, 'sections' => [['key' => \App\Service\Form\FormDefinition::newKey(), 'title' => 'Datos', 'numbered' => true, 'help' => '', 'children' => [], 'blocks' => [
            ['key' => \App\Service\Form\FormDefinition::newKey(), 'type' => 'field', 'name' => 'grupo', 'fieldType' => 'short', 'label' => 'Grupo'],
        ]]]], $model->getDraftVersion(), $manager);
        self::assertTrue($models->sendToReview($model, $manager, null)->isPendingReview());

        $this->loginAs($manager, $centre);
        $html = (string) $this->createLiveComponent('NotificationBellComponent', [], $this->client)->render()->crawler()->html();

        self::assertStringContainsString('Modelos pendientes de revisar', $html);
        self::assertStringContainsString('Modelo de documento · Modelos', $html);
        self::assertStringNotContainsString('Entregas pendientes de revisar', $html);
        self::assertStringNotContainsString('Documentos pendientes de revisar', $html);
    }

    /**
     * The bell must never widen to "everything an admin/quality manager is entitled to review" —
     * that broader view is the dashboard's separate, admin-only "Todas las revisiones pendientes"
     * section (DashboardAllPendingReviewComponent), never the bell.
     */
    public function testDoesNotListAPendingRevisionForAQualityManagerWithNoReviewProfileOfTheirOwn(): void
    {
        $centre  = $this->centre();
        $manager = $this->teacher('gestor');
        $centre->addQualityManager($manager);
        $uploader = $this->teacher('subidor');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección')->setPosition(0);
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta de calidad')->setPosition(0);
        $document = new Document($folder, 'Acta de la reunión');
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'text/plain', 'f.txt', 1);
        $revision = new DocumentRevision($document, 1, $file, true, $uploader);
        $this->persist($centre, $manager, $uploader, $section, $folder, $document, $file, $revision);

        $this->loginAs($manager, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        $html = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('Acta de la reunión', $html);
        self::assertSame(0, $component->component()->getTotal());
    }

    /**
     * The bell lists only what the teacher can act on: a submission waiting for approval is the
     * reviewer's move (even past its deadline), and an activity that hasn't opened yet isn't due.
     */
    public function testIgnoresASubmissionAwaitingApprovalAndAnActivityNotOpenYet(): void
    {
        self::mockTime('2025-11-05 10:00:00');

        $centre   = $this->centre();
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta');
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura');
        $folder->addUploadProfile($profile);
        $submitted = (new Activity())->setCategory($category)->setTitle('Ya entregada')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder);
        $future    = (new Activity())->setCategory($category)->setTitle('Aún no abierta')->setStart(1, 12)->setEnd(20, 12);
        $teacher   = $this->teacher('docente');
        $assign    = new SpecificProfileAssignment($profile, null, $teacher);
        $this->persist($centre, $category, $section, $folder, $profile, $submitted, $future, $teacher, $assign);
        $document  = (new Document($folder, 'Jefatura'))->setUploadProfile($profile);
        $this->deliverFor($document, $submitted);
        $file      = new DocumentFile(hash('sha256', 'entrega'), 'x', 'application/pdf', 'x.pdf', 1);
        $revision  = new DocumentRevision($document, 1, $file, true, $teacher);
        $document->getRevisions()->add($revision);
        $this->persist($file, $document, $revision);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('NotificationBellComponent', [], $this->client);

        self::assertSame(0, $component->component()->getTotal());
        $html = (string) $component->render()->crawler()->html();
        self::assertStringNotContainsString('Ya entregada', $html);
        self::assertStringNotContainsString('Aún no abierta', $html);
    }
}
