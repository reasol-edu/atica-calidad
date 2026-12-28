<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\Activity;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\FormSubmission;
use App\Service\DocumentRevisionReviewer;
use App\Service\Form\FormModelInUseException;
use App\Service\Form\FormModelUse;
use App\Service\Form\FormSubmissionService;
use App\Service\TrashService;
use App\Service\Writing\WritingException;
use App\Twig\Components\SectionBrowserComponent;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use App\Entity\ActivityCategory;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\FormModel;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\DocumentRepository;
use App\Repository\FormModelRepository;
use App\Repository\FormSubmissionRepository;
use App\Repository\FormSubmissionRevisionRepository;
use App\Service\Form\FormDefinition;
use App\Service\Form\FormModelService;
use App\Tests\Integration\ControllerTestCase;

/**
 * A model an activity is delivered with: it cannot be deleted by any way nor replaced with a file, and a centre that has it like that
 * from before it was refused loses nothing and has a way back.
 */
final class FormModelInUseTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private EducationalCentre $centre;
    private Folder $modelFolder;
    private Folder $activityFolder;
    private SpecificProfile $profile;
    private Activity $activity;
    private Teacher $admin;
    private Teacher $teacher;

    /** @var array<string, string> keys of the model's elements */
    private array $keys = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $section      = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Sección');
        $this->modelFolder    = (new Folder())->setDocumentSection($section)->setName('Modelos');
        $this->activityFolder = (new Folder())->setDocumentSection($section)->setName('Entregas');
        $this->profile        = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Jefatura');
        $this->activityFolder->addUploadProfile($this->profile);
        $category       = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Categoría');
        $this->activity = (new Activity())->setCategory($category)->setTitle('Ficha de actividad')->setStart(1, 9)->setEnd(30, 6)->setFolder($this->activityFolder);
        $this->admin    = (new Teacher(new PersonName('Ana', 'Admin')))->setUsername('admin')->setAdmin(true);
        $this->teacher  = (new Teacher(new PersonName('Tomás', 'Docente')))->setUsername('docente');

        $this->persist(
            $this->centre, $section, $this->modelFolder, $this->activityFolder, $this->profile, $category, $this->activity,
            $this->admin, $this->teacher, new SpecificProfileAssignment($this->profile, null, $this->teacher),
        );
    }

    /** @return array<string, mixed> */
    private function definition(): array
    {
        $this->keys = [
            'section' => FormDefinition::newKey(), 'title' => FormDefinition::newKey(), 'hours' => FormDefinition::newKey(),
            'table' => FormDefinition::newKey(), 'col' => FormDefinition::newKey(), 'causes' => FormDefinition::newKey(),
        ];

        return ['version' => 1, 'sections' => [[
            'key' => $this->keys['section'], 'title' => 'Datos de la actividad', 'numbered' => true, 'help' => '', 'children' => [],
            'blocks' => [
                ['key' => $this->keys['title'], 'type' => 'field', 'fieldType' => 'short', 'label' => 'Nombre', 'required' => true],
                ['key' => $this->keys['hours'], 'type' => 'field', 'fieldType' => 'number', 'label' => 'Horas', 'min' => 1, 'max' => 12, 'unit' => 'h'],
                ['key' => $this->keys['table'], 'type' => 'table', 'label' => 'Participantes', 'mode' => 'free', 'columns' => [
                    ['key' => $this->keys['col'], 'label' => 'Alumno', 'fieldType' => 'short', 'required' => true],
                ]],
                ['key' => $this->keys['causes'], 'type' => 'text', 'mode' => 'fill', 'label' => 'Observaciones', 'required' => false],
            ],
        ]]];
    }

    /** A model with an approved revision (its folder asks for no review) and the activity pointed at it. */
    private function modelInForce(): FormModel
    {
        $service = self::getContainer()->get(FormModelService::class);
        $model   = $service->create($this->modelFolder, 'Ficha de actividad', 'MD850703');
        $service->saveDraft($model, $this->definition(), $model->getDraftVersion(), $this->admin);
        $service->sendToReview($model, $this->admin, null);

        $this->activity->setFormModel($model);
        $this->flush();

        return $model;
    }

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

    /** @param array<string, mixed> $body */
    private function postJson(string $url, string $csrfId, array $body): \Symfony\Component\HttpFoundation\Response
    {
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken($csrfId)], json_encode($body, JSON_THROW_ON_ERROR));

        return $this->client->getResponse();
    }

    private function slotKey(): string
    {
        return $this->profile->getId()->toRfc4122() . ':::';
    }

    private function fillUrl(string $suffix = ''): string
    {
        return '/actividades/' . $this->activity->getId()->toRfc4122() . '/formulario/' . $this->slotKey() . $suffix;
    }

    // ── The model ────────────────────────────────────────────────────────────

    /** The document of $model as it is stored now. */
    private function document(FormModel $model): Document
    {
        $this->em->clear();
        $document = $this->em->getRepository(Document::class)->find($model->getDocument()->getId());
        self::assertNotNull($document);

        return $document;
    }

    /** What a centre may have from before it was refused: the model thrown away with its activity still asking for it. */
    private function throwAway(FormModel $model): string
    {
        $id = $model->getDocument()->getId()->toRfc4122();
        $this->em->getConnection()->executeStatement('UPDATE document SET deleted_at = ?', ['2020-01-01 00:00:00']);
        $this->em->clear();

        return $id;
    }

    /** The other thing from before: a file uploaded as a version of the model, in force. */
    private function replaceWithAFile(FormModel $model, bool $pending = false): string
    {
        $document = $this->document($model);
        $file     = new DocumentFile(hash('sha256', 'suelto'), 'x', 'text/plain', 'suelto.txt', 1);
        $revision = new DocumentRevision($document, 9, $file, $pending, $this->em->getRepository(Teacher::class)->find($this->admin->getId()) ?? $this->admin);
        $document->getRevisions()->add($revision);
        if (!$pending) {
            $document->setActiveRevision($revision);
        }
        $this->persist($file, $revision);

        return $revision->getId()->toRfc4122();
    }

    private function startFilling(): void
    {
        $this->loginAs($this->teacher, $this->centre);
        $this->client->request('GET', $this->fillUrl());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /** @return list<mixed> */
    private function flashes(): array
    {
        $session = $this->client->getRequest()->getSession();
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface::class, $session);

        return $session->getFlashBag()->peek('error');
    }

    public function testAModelInUseIsNotDeletedFromTheTree(): void
    {
        $model    = $this->modelInForce();
        $folderId = $this->modelFolder->getId()->toRfc4122();
        $id       = $model->getDocument()->getId()->toRfc4122();
        $this->loginAs($this->admin, $this->centre);
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centre, 'initialSectionId' => $this->modelFolder->getDocumentSection()->getId()->toRfc4122()], $this->client);
        $component->call('askDeleteDocument', ['folderId' => $folderId, 'id' => $id])->call('deleteDocument', ['folderId' => $folderId, 'id' => $id]);
        $instance = $component->component();
        self::assertInstanceOf(SectionBrowserComponent::class, $instance);
        self::assertStringContainsString('«' . $this->activity->getTitle() . '»', $instance->errors['deleteDocument']);
        self::assertFalse($this->document($model)->isTrashed());

        // Not in use any more, it can go.
        $this->em->getConnection()->executeStatement('UPDATE activity SET form_model_id = NULL');
        $this->em->clear();
        self::getContainer()->get(TrashService::class)->trashDocument($this->document($model), $this->admin);
        self::assertNull($this->em->createQuery('SELECT d FROM ' . Document::class . ' d WHERE d.id = :id')->setParameter('id', $model->getDocument()->getId(), 'uuid')->getOneOrNullResult());
    }

    /** The activity asks for another model now, but what was filled in with this one still needs it. */
    public function testAModelSomethingWasFilledInWithIsNotDeleted(): void
    {
        $model = $this->modelInForce();
        $this->startFilling();
        $this->em->getConnection()->executeStatement('UPDATE activity SET form_model_id = NULL');

        $this->expectException(FormModelInUseException::class);
        self::getContainer()->get(TrashService::class)->trashDocument($this->document($model), $this->admin);
    }

    public function testAModelInUseInTheTrashOnlyComesBack(): void
    {
        $model = $this->modelInForce();
        $this->startFilling();
        $id = $this->throwAway($model);

        // Neither the nightly purge, nor by hand, nor with its folder or section.
        self::getContainer()->get(TrashService::class)->purgeExpired();
        $this->loginAs($this->admin, $this->centre);
        $url = '/centro/' . $this->centre->getId()->toRfc4122() . '/papelera';
        $this->client->request('GET', $url);
        $this->client->request('POST', "{$url}/documentos/{$id}/eliminar", ['_token' => $this->csrfToken('trash_document_' . $id)]);
        self::assertStringContainsString('No se puede eliminar el modelo', (string) $this->flashes()[0]);
        $centre = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId());
        $folder = $this->em->getRepository(Folder::class)->find($this->modelFolder->getId());
        self::assertNotNull($centre);
        self::assertNotNull($folder);
        foreach ([$folder, $folder->getDocumentSection()] as $container) {
            try {
                self::getContainer()->get(FormModelUse::class)->refuseIfInUse($container);
                self::fail('it would go with it');
            } catch (FormModelInUseException) {
            }
        }
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $centre, 'initialSectionId' => $folder->getDocumentSection()->getId()->toRfc4122()], $this->client);
        $component->call('deleteFolder', ['id' => $folder->getId()->toRfc4122()]);
        self::assertNotNull($this->em->getRepository(Folder::class)->find($folder->getId()));

        $this->client->request('POST', "{$url}/documentos/{$id}/recuperar", ['_token' => $this->csrfToken('trash_document_' . $id)]);
        $this->startFilling();
    }

    public function testFillingInAModelThatIsInTheTrashSaysSoAndLosesNothing(): void
    {
        $model = $this->modelInForce();
        $this->startFilling();
        $submission = $this->em->getRepository(FormSubmission::class)->findAll()[0];
        $sid        = $submission->getId()->toRfc4122();
        $draft      = $submission->getDraftData();
        $token      = $this->csrfToken('form_fill_' . $sid);
        $this->throwAway($model);

        $this->client->request('GET', $this->fillUrl());
        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertStringContainsString('está en la papelera', (string) $this->flashes()[0]);

        // A page left open: the autosave answers with the reason, not with an error of its own.
        $this->client->request('POST', $this->fillUrl('/guardar'), [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $token], '{"version":1,"data":{}}');
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('model_gone', (string) $this->client->getResponse()->getContent());

        $this->em->clear();
        self::assertEquals($draft, $this->em->getRepository(FormSubmission::class)->findAll()[0]->getDraftData());
        self::assertSame(0, self::getContainer()->get(FormSubmissionService::class)->createMissingDrafts($this->em->getRepository(Activity::class)->find($this->activity->getId()) ?? $this->activity));

        // One not started yet says the same.
        $this->em->getConnection()->executeStatement('DELETE FROM form_submission');
        $this->client->request('GET', $this->fillUrl());
        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertStringContainsString('está en la papelera', (string) $this->flashes()[0]);
    }

    public function testAFileIsNotUploadedAsAVersionOfAModel(): void
    {
        $model = $this->modelInForce();
        $id    = $model->getDocument()->getId()->toRfc4122();
        $this->loginAs($this->admin, $this->centre);
        $this->client->request('GET', '/arbol-documental');
        $path = (string) tempnam(sys_get_temp_dir(), 'model');
        file_put_contents($path, 'hola');
        $this->client->request('POST', '/arbol-documental/carpetas/' . $this->modelFolder->getId()->toRfc4122() . "/documentos/{$id}/revisiones", ['_token' => $this->csrfToken('folder_document_revision_' . $id)], ['file' => new UploadedFile($path, 'x.txt', 'text/plain', null, true)]);

        self::assertTrue($this->client->getResponse()->isRedirect('/modelos/' . $model->getId()->toRfc4122()));
        self::assertStringContainsString('se cambia en su editor', (string) $this->flashes()[0]);
        self::assertCount(1, $this->document($model)->getRevisions());

        // The tree offers its editor where the drop zone would be.
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centre, 'initialSectionId' => $this->modelFolder->getDocumentSection()->getId()->toRfc4122(), 'initialFolderId' => $this->modelFolder->getId()->toRfc4122()], $this->client);
        $html      = (string) $component->call('toggleRevisionPanel', ['id' => $id])->render();
        self::assertStringContainsString('/modelos/' . $model->getId()->toRfc4122(), $html);
        self::assertStringNotContainsString('revision-upload-' . $id, $html);
    }

    /** A centre that has it from before: said in the list, with a way back. */
    public function testAModelReplacedWithAFileGoesBackToItsLastRevision(): void
    {
        $model = $this->modelInForce();
        $this->replaceWithAFile($model);
        $this->loginAs($this->teacher, $this->centre);
        $this->client->request('GET', $this->fillUrl());
        self::assertTrue($this->client->getResponse()->isRedirect());
        self::assertStringContainsString('ninguna revisión en vigor', (string) $this->flashes()[0]);

        $mid = $model->getId()->toRfc4122();
        $this->loginAs($this->admin, $this->centre);
        $crawler = $this->client->request('GET', '/modelos');
        self::assertStringContainsString('Sustituido por un fichero', $crawler->filter('li[data-model-list-target="row"]')->text());
        $this->client->submit($crawler->filter('[data-testid="recover"]')->form());
        self::assertSame(1, $this->document($model)->getActiveRevision()?->getVersion());
        self::assertCount(0, $this->client->request('GET', '/modelos')->filter('[data-testid="recover"]'));
        $this->startFilling();

        $this->client->request('POST', "/modelos/{$mid}/recuperar", ['_token' => $this->csrfToken('form_model_recover_' . $mid)]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode(), 'only for whoever manages the models');
    }

    public function testAFileIsNotPutInForceInsteadOfAModelNorAUsedRevisionDeleted(): void
    {
        $model  = $this->modelInForce();
        $fileId = $this->replaceWithAFile($model, true);
        $this->startFilling();
        $this->em->clear();
        $file = $this->em->getRepository(DocumentRevision::class)->find($fileId);
        self::assertNotNull($file);
        try {
            self::getContainer()->get(DocumentRevisionReviewer::class)->approve($file, $this->admin, null, $this->centre);
            self::fail('it would be in force instead of the model');
        } catch (WritingException $e) {
            self::assertSame('not_the_model', $e->reason);
        }

        $folderId = $this->modelFolder->getId()->toRfc4122();
        $document = $this->document($model);
        $id       = $document->getId()->toRfc4122();
        $used     = $document->getActiveRevision()?->getId()->toRfc4122();
        $this->loginAs($this->admin, $this->centre);
        $component = $this->createLiveComponent('SectionBrowserComponent', ['centre' => $this->centre, 'initialSectionId' => $this->modelFolder->getDocumentSection()->getId()->toRfc4122()], $this->client);
        $component->call('askDeleteRevision', ['folderId' => $folderId, 'id' => $id, 'revisionId' => $used])->call('deleteRevision', ['folderId' => $folderId, 'id' => $id]);
        self::assertSame($used, $this->document($model)->getActiveRevision()?->getId()->toRfc4122());
    }
}
