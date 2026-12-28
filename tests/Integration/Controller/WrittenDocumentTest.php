<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\AllowedFileFormat;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentOutline;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\CentreSettingValue;
use App\Entity\Teacher;
use App\Repository\DocumentDraftRepository;
use App\Repository\DocumentFileRepository;
use App\Repository\DocumentOutlineRepository;
use App\Repository\DocumentRepository;
use App\Repository\FolderRepository;
use App\Repository\WrittenImageRepository;
use App\Repository\WrittenRevisionRepository;
use App\Search\Extractor\PdfExtractor;
use App\Service\DocumentMasterListBuilder;
use App\Service\DocumentRevisionReviewer;
use App\Service\TrashService;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Writing a document in the application, from the folder to the revision in force, and who sees what meanwhile. */
final class WrittenDocumentTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private Folder $folder;
    private SpecificProfile $uploaders;
    private Teacher $manager;
    private Teacher $author;
    private Teacher $colleague;
    private Teacher $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre    = (new EducationalCentre())->setCode('29000001')->setName('IES Uno')->setCity('Málaga');
        $section         = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Procesos');
        $this->folder    = (new Folder())->setDocumentSection($section)->setName('Definiciones');
        $this->uploaders = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Redacción');
        $reviewers       = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Calidad');
        $this->folder->addUploadProfile($this->uploaders);
        $this->folder->addReviewProfile($reviewers);
        $this->manager   = $this->teacher('gestora')->setAdmin(true);
        $this->author    = $this->teacher('autora');
        $this->colleague = $this->teacher('companera');
        $this->reader    = $this->teacher('lectora');
        $this->persist(
            $this->centre, $section, $this->folder, $this->uploaders, $reviewers, $this->manager, $this->author, $this->colleague, $this->reader,
            new SpecificProfileAssignment($this->uploaders, null, $this->author),
            new SpecificProfileAssignment($this->uploaders, null, $this->colleague),
        );
    }

    public function testFromAnOutlineToARevisionInForceAndTheNextOne(): void
    {
        $outline = (new DocumentOutline($this->centre, 'Proceso'))->edit('Proceso', null, '<h2>Objeto</h2><p>Para qué</p>');
        $this->persist($outline);
        $footer = (new SettingDefinition())->setKey('forms.document_footer')->setType(SettingType::Layout)->setDefaultValue('')->setCentreScope(true)->setGlobalScope(true);
        $this->persist($footer, (new CentreSettingValue())->setDefinition($footer)->setCentre($this->centre)->setValue('<p>Prepara {preparado_por}; aprueba {aprobado_por}.</p>'));
        $this->loginAs($this->author, $this->centre);

        $id = $this->start('Evaluación', $outline);
        self::assertSame('<h2>Objeto</h2><p>Para qué</p>', $this->draftOf($id)?->getContent());
        self::assertTrue($this->document($id)->getRevisions()->isEmpty());

        // Changing or deleting the outline does not touch what was started with it.
        $this->em->remove($this->service(DocumentOutlineRepository::class)->findByCentre($this->centreNow())[0]);
        $this->em->flush();
        self::assertStringContainsString('Para qué', (string) $this->draftOf($id)?->getContent());

        $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        self::assertResponseIsSuccessful();
        self::assertSame(200, $this->save($id, 1, '<h2>Objeto</h2><p>Evaluar</p><script>x</script>', 'PR1'));
        self::assertSame('<h2>Objeto</h2><p>Evaluar</p>', $this->draftOf($id)?->getContent());

        // Published: pending, with its PDF and its text frozen, and the draft gone.
        $this->publish($id, 2, ['description' => 'Primera']);
        $revision = $this->document($id)->getPendingRevision();
        self::assertNotNull($revision);
        self::assertSame(1, $revision->getVersion());
        self::assertSame('Primera', $revision->getDescription());
        // (Read once: a file's content is a stream.)
        $pdf = $revision->getFile()->getContent();
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertStringContainsString('Prepara Nombre autora; aprueba .', self::textOf($pdf));
        self::assertNull($this->draftOf($id));
        self::assertSame('PR1', $this->service(WrittenRevisionRepository::class)->findByRevision($revision)?->getCode());

        // While it waits it cannot be edited.
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertNull($this->draftOf($id));

        // Approved: the PDF is made again, now with who approved it.
        $this->approve($id);
        $active = $this->document($id)->getActiveRevision();
        self::assertNotNull($active);
        $text = self::textOf($active->getFile()->getContent());
        self::assertStringContainsString('aprueba Nombre gestora.', $text);
        self::assertStringContainsString('1. Objeto', $text);

        // Edited: from the version in force, which stays in force until the next one is approved.
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertResponseRedirects("/arbol-documental/redactar/{$id}");
        self::assertSame('<h2>Objeto</h2><p>Evaluar</p>', $this->draftOf($id)?->getContent());
        self::assertSame(200, $this->save($id, 1, '<p>Nuevo</p>', 'PR1'));
        $this->publish($id, 2);
        self::assertSame(2, $this->document($id)->getPendingRevision()?->getVersion());
        self::assertSame(1, $this->document($id)->getActiveRevision()?->getVersion());
        self::assertStringContainsString('Evaluar', (string) $this->service(WrittenRevisionRepository::class)->findByRevision($this->document($id)->getActiveRevision())?->getContent());
    }

    public function testARejectedVersionIsWhereItsAuthorStartsAgain(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Normas');
        $this->save($id, 1, '<p>Primera versión</p>');
        $this->publish($id, 2);
        $revision = $this->document($id)->getPendingRevision();
        self::assertNotNull($revision);
        $this->service(DocumentRevisionReviewer::class)->reject($revision, $this->em->getReference(Teacher::class, $this->manager->getId()) ?? $this->manager, 'Falta el ámbito', $this->centreNow());

        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertSame('<p>Primera versión</p>', $this->draftOf($id)?->getContent());
    }

    public function testAReturnedVersionIsCorrectedWithoutLosingItWhileTheOldOneStaysInForce(): void
    {
        $id = $this->published('Normas', '<p>Texto en vigor</p>');
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertSame(1, $this->draftOf($id)?->getSource()?->getVersion());
        $this->save($id, 1, '<p>Texto devuelto</p>');
        $this->publish($id, 2);
        $second = $this->document($id)->getPendingRevision();
        self::assertNotNull($second);
        $this->service(DocumentRevisionReviewer::class)->reject($second, $this->em->getReference(Teacher::class, $this->manager->getId()) ?? $this->manager, 'Falta el <b>ámbito</b>', $this->centreNow());

        self::assertStringContainsString('Editar', $this->tree());
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertSame('<p>Texto devuelto</p>', $this->draftOf($id)?->getContent());
        self::assertSame(1, $this->document($id)->getActiveRevision()?->getVersion(), 'still in force');

        $crawler = $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        $notice  = $crawler->filter('[data-testid=returned]')->text();
        self::assertStringContainsString('Partes de la versión 2, que devolvió Nombre gestora.', $notice);
        self::assertStringContainsString('Motivo: Falta el <b>ámbito</b>', $notice, 'as text, not as HTML');
        self::assertStringContainsString('Empezar desde la versión 1, en vigor', $notice);

        // Nobody else, and not without its token.
        $restart = "/arbol-documental/redactar/{$id}/desde-la-vigente";
        $this->client->request('POST', $restart, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);
        $this->loginAs($this->reader, $this->centre);
        $this->client->request('POST', $restart, ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('<p>Texto devuelto</p>', $this->draftOf($id)?->getContent());

        $this->loginAs($this->author, $this->centre);
        $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        $this->client->request('POST', $restart, ['_token' => $this->csrfToken('write_restart_' . $id)]);
        self::assertResponseRedirects("/arbol-documental/redactar/{$id}");
        $draft = $this->draftOf($id);
        self::assertSame('<p>Texto en vigor</p>', $draft?->getContent());
        self::assertSame(1, $draft->getSource()?->getVersion());
        self::assertSame(409, $this->save($id, 1, '<p>otra pestaña</p>'), 'a page opened before does not bring the old text back');
        self::assertCount(0, $this->client->request('GET', "/arbol-documental/redactar/{$id}")->filter('[data-testid=returned]'));
        $this->client->request('POST', $restart, ['_token' => $this->csrfToken('write_restart_' . $id)]);
        self::assertSame(2, $this->draftOf($id)?->getVersion(), 'nothing left to start again from');
    }

    public function testWithoutReviewItIsInForceAtOnce(): void
    {
        $folder = (new Folder())->setDocumentSection($this->folder->getDocumentSection())->setName('Sin revisión');
        $folder->addUploadProfile($this->uploaders);
        $this->persist($folder);
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Directo', null, $folder);
        $this->save($id, 1, '<p>Hola</p>');
        $this->publish($id, 2);

        self::assertSame(1, $this->document($id)->getActiveRevision()?->getVersion());
    }

    public function testTwoPeopleDoNotOverwriteEachOther(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Normas');
        self::assertSame(200, $this->save($id, 1, '<p>Una</p>'));
        self::assertSame(409, $this->save($id, 1, '<p>Otra</p>'));
        self::assertSame('<p>Una</p>', $this->draftOf($id)?->getContent());

        // Nor publishes what is not what the page shows.
        $this->publish($id, 1);
        self::assertNotNull($this->draftOf($id));
        self::assertTrue($this->document($id)->getRevisions()->isEmpty());
    }

    public function testAnEmptyDocumentIsNotPublished(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Vacío');
        $this->publish($id, 1);
        self::assertTrue($this->document($id)->getRevisions()->isEmpty());
        self::assertNotNull($this->draftOf($id));
    }

    public function testSavingNeedsItsTokenAndASaneBody(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id  = $this->start('Normas');
        $url = "/arbol-documental/redactar/{$id}/borrador";
        $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json'], '{"version":1,"content":"x"}');
        self::assertResponseStatusCodeSame(403);
        $token = $this->csrfToken('write_' . $id);
        $this->client->request('POST', $url, [], [], ['HTTP_X_CSRF_TOKEN' => $token], 'nada');
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', $url, [], [], ['HTTP_X_CSRF_TOKEN' => $token], str_repeat('a', 2000001));
        self::assertResponseStatusCodeSame(413);
        foreach (['publicar', 'descartar', 'editar'] as $action) {
            $this->client->request('POST', "/arbol-documental/redactar/{$id}/{$action}", ['_token' => 'falso']);
            self::assertResponseStatusCodeSame(403);
        }
        self::assertNotNull($this->draftOf($id));
    }

    public function testADraftIsNobodyElsesBusiness(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id      = $this->start('Secreto a medias');
        $imageId = $this->addImage($id);
        $this->save($id, 1, '<p>Texto</p><img data-image="' . $imageId . '">');

        // Its author and whoever manages the folder see it; a reader and a colleague with the same profile do not, on any address.
        self::assertStringContainsString('Secreto a medias', $this->tree());
        $this->loginAs($this->manager, $this->centre);
        self::assertStringContainsString('Secreto a medias', $this->tree());
        foreach ([$this->reader, $this->colleague] as $other) {
            $this->loginAs($other, $this->centre);
            self::assertStringNotContainsString('Secreto a medias', $this->tree());
            foreach (['', '/vista.pdf', '/imagenes/' . $imageId] as $path) {
                $this->client->request('GET', "/arbol-documental/redactar/{$id}{$path}");
                self::assertResponseStatusCodeSame(404, $path);
            }
            $token = $this->csrfToken('write_' . $id);
            foreach (['borrador', 'imagenes'] as $path) {
                $this->client->request('POST', "/arbol-documental/redactar/{$id}/{$path}", [], [], ['HTTP_X_CSRF_TOKEN' => $token], '{"version":2,"content":"x"}');
                self::assertResponseStatusCodeSame(404, $path);
            }
            foreach (['publicar' => 'write_publish_', 'descartar' => 'write_discard_', 'editar' => 'write_edit_'] as $path => $token) {
                $this->client->request('POST', "/arbol-documental/redactar/{$id}/{$path}", ['_token' => $this->csrfToken($token . $id)]);
                self::assertResponseStatusCodeSame(404, $path);
            }
        }

        // Nor does any search or list name it.
        $documents = $this->service(DocumentRepository::class);
        $centre    = $this->centreNow();
        self::assertSame([], $documents->searchByCentre($centre, 'Secreto'));
        self::assertSame([], $documents->searchByCentreOrFolderName($centre, 'Secreto'));
        self::assertSame([], $this->service(DocumentMasterListBuilder::class)->build($centre));
        $this->document($id)->setNextReviewAt(new \DateTimeImmutable('2020-01-01'));
        $this->em->flush();
        self::assertSame([], $documents->findWithNextReviewUpTo($centre, new \DateTimeImmutable('2030-01-01')));
    }

    public function testWhoeverCannotUploadCannotStartNorWhereItIsNotOffered(): void
    {
        $url = '/arbol-documental/carpetas/' . $this->folder->getId()->toRfc4122() . '/redactar';
        $this->loginAs($this->reader, $this->centre);
        self::assertStringNotContainsString('Redactar documento', $this->tree());
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('write_new_' . $this->folder->getId()->toRfc4122()), 'name' => 'X']);
        self::assertResponseStatusCodeSame(403);

        $this->loginAs($this->author, $this->centre);
        self::assertStringContainsString('Redactar documento', $this->tree());
        $this->folderNow()->setAllowedFormats([AllowedFileFormat::Spreadsheet]);
        $this->em->flush();
        self::assertStringNotContainsString('Redactar documento', $this->tree());
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);

        $folder   = $this->folderNow()->setAllowedFormats([]);
        $category = (new ActivityCategory())->setEducationalCentre($this->centreNow())->setName('Categoría');
        $activity = (new Activity())->setCategory($category)->setTitle('Entrega')
            ->setStart(1, 9)->setEnd(30, 6);
        $activity->setFolder($folder);
        $this->persist($category, $activity);
        $this->client->request('GET', $url);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAnotherCentresDocumentAndOutlineDoNotExist(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('De uno');

        $other   = (new EducationalCentre())->setCode('29000002')->setName('IES Dos')->setCity('Ronda');
        $section = (new DocumentSection())->setEducationalCentre($other)->setName('S');
        $folder  = (new Folder())->setDocumentSection($section)->setName('C');
        $outline = (new DocumentOutline($other, 'Ajeno'))->edit('Ajeno', null, '<p>ajeno</p>');
        $quality = $this->teacher('calidad2');
        $other->addQualityManager($quality);
        $this->persist($other, $section, $folder, $outline, $quality);

        // An outline of another centre is not accepted to start a document.
        $folderId = $this->folder->getId()->toRfc4122();
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/redactar", ['_token' => $this->csrfToken('write_new_' . $folderId), 'name' => 'X', 'outline' => $outline->getId()->toRfc4122()]);
        self::assertResponseStatusCodeSame(422);

        $this->loginAs($quality, $other);
        $this->client->request('GET', "/arbol-documental/redactar/{$id}");
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', "/arbol-documental/carpetas/{$folderId}/redactar");
        self::assertResponseStatusCodeSame(404);
        $own = new DocumentOutline($this->centreNow(), 'De uno');
        $this->persist($own);
        $this->client->request('GET', '/arbol-documental/guiones/' . $own->getId()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/arbol-documental/guiones/' . $own->getId()->toRfc4122() . '/delete', ['_token' => $this->csrfToken('document_outline_' . $own->getId()->toRfc4122())]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testImagesAreCheckedByContentAndKeptOnlyWhileShown(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Con imagen');
        $this->addImage($id, '<svg xmlns="http://www.w3.org/2000/svg"/>', 422);
        $this->addImage($id, 'GIF89a-no', 422);
        $kept    = $this->addImage($id, self::png(10));
        $dropped = $this->addImage($id, self::png(20));
        $files   = $this->service(DocumentFileRepository::class);
        self::assertSame(2, $files->count([]));

        // An orphan sweep does not take the images of a draft.
        self::assertSame(0, $files->deleteOrphans());

        $this->save($id, 1, '<p>Mira</p><img data-image="' . $kept . '"><img data-image="019b6000-0000-7000-8000-000000000001">');
        self::assertSame(1, substr_count((string) $this->draftOf($id)?->getContent(), '<img'));
        $this->publish($id, 2);
        self::assertSame([$kept], array_keys($this->service(WrittenImageRepository::class)->findByDocument($this->document($id))));
        self::assertSame(2, $files->count([]), 'the PDF and the image that is shown');

        // Published, whoever sees the document sees its image.
        $this->loginAs($this->reader, $this->centre);
        $this->client->request('GET', "/arbol-documental/redactar/{$id}/imagenes/{$kept}");
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        $this->client->request('GET', "/arbol-documental/redactar/{$id}/imagenes/{$dropped}");
        self::assertResponseStatusCodeSame(404);
    }

    public function testDiscardingAnUnpublishedOneGoesToTheTrashAndComesBack(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('A la papelera');
        $this->addImage($id);
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/descartar", ['_token' => $this->csrfToken('write_discard_' . $id)]);
        self::assertResponseRedirects();
        $documents = $this->service(DocumentRepository::class);
        self::assertNull($documents->findById($id));

        $trashed = $documents->findTrashedByIdAndCentre($id, $this->centreNow());
        self::assertNotNull($trashed);
        $trash = $this->service(TrashService::class);
        $trash->restoreDocument($trashed);
        self::assertNotNull($this->draftOf($id));

        // Deleted for good: the draft, the images and their files go too.
        $trash->purgeDocument($this->document($id));
        $this->service(DocumentFileRepository::class)->deleteOrphans();
        self::assertSame(0, $this->service(DocumentDraftRepository::class)->count([]));
        self::assertSame(0, $this->service(WrittenImageRepository::class)->count([]));
        self::assertSame(0, $this->service(DocumentFileRepository::class)->count([]));
    }

    public function testDiscardingChangesLeavesTheVersionInForce(): void
    {
        $id = $this->published('Vigente', '<p>Uno</p>');
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);

        // Meanwhile, no file goes in the middle.
        $folderId = $this->folder->getId()->toRfc4122();
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/documentos/{$id}/revisiones", ['_token' => $this->csrfToken('folder_document_revision_' . $id)], ['file' => $this->file('%PDF-1.4', 'otro.pdf')]);
        self::assertCount(1, $this->document($id)->getRevisions());

        $this->client->request('POST', "/arbol-documental/redactar/{$id}/descartar", ['_token' => $this->csrfToken('write_discard_' . $id)]);
        self::assertNull($this->draftOf($id));
        self::assertSame(1, $this->document($id)->getActiveRevision()?->getVersion());
    }

    public function testAnUploadedFileIsNotEditedHere(): void
    {
        $document = new Document($this->folder, 'Subido');
        $file     = new DocumentFile(hash('sha256', 'x'), 'x', 'application/pdf', 'x.pdf', 1);
        $revision = new DocumentRevision($document, 1, $file, false, $this->author);
        $document->setActiveRevision($revision);
        $this->persist($document, $file, $revision);
        $id = $document->getId()->toRfc4122();
        $this->loginAs($this->author, $this->centre);
        self::assertStringNotContainsString('/redactar/' . $id, $this->tree());
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/editar", ['_token' => $this->csrfToken('write_edit_' . $id)]);
        self::assertNull($this->draftOf($id));
    }

    public function testOnlyTheFoldersManagerChoosesTheNumber(): void
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start('Autora');
        $this->save($id, 1, '<p>a</p>');
        $this->publish($id, 2, ['version' => '7']);
        self::assertSame(1, $this->document($id)->getPendingRevision()?->getVersion());

        $this->loginAs($this->manager, $this->centre);
        $id = $this->start('Gestora');
        $this->save($id, 1, '<p>a</p>');
        $this->publish($id, 2, ['version' => '-1']);
        self::assertTrue($this->document($id)->getRevisions()->isEmpty());
        $this->publish($id, 2, ['version' => '7']);
        self::assertSame(7, $this->document($id)->getPendingRevision()?->getVersion());
    }

    public function testOutlinesAreManagedByQualityOnly(): void
    {
        $this->loginAs($this->author, $this->centre);
        self::assertStringNotContainsString('Gestionar guiones', $this->tree());
        foreach (['', '/nuevo'] as $path) {
            $this->client->request('GET', '/arbol-documental/guiones' . $path);
            self::assertResponseStatusCodeSame(403);
        }
        $this->client->request('POST', '/arbol-documental/guiones/ejemplos', ['_token' => $this->csrfToken('document_outlines')]);
        self::assertResponseStatusCodeSame(403);

        $this->loginAs($this->manager, $this->centre);
        self::assertStringContainsString('Gestionar guiones', $this->tree());
        for ($i = 0; $i < 2; ++$i) {
            $this->client->request('POST', '/arbol-documental/guiones/ejemplos', ['_token' => $this->csrfToken('document_outlines')]);
        }
        $this->client->request('POST', '/arbol-documental/guiones/nuevo', ['_token' => $this->csrfToken('document_outline_new'), 'name' => 'Acta', 'content' => '<h2>Orden del día</h2><img data-image="019b6000-0000-7000-8000-000000000001">']);
        self::assertResponseRedirects();
        self::assertSame(['Definición de proceso', 'Acta'], $this->outlineNames());
        $outlines = $this->service(DocumentOutlineRepository::class)->findByCentre($this->centreNow());
        self::assertSame('<h2>Orden del día</h2>', $outlines[1]->getContent());
        self::assertSame(5, substr_count($outlines[0]->getContent(), '<h2>'));

        $this->act($outlines[1]->getId()->toRfc4122(), 'up');
        self::assertSame(['Acta', 'Definición de proceso'], $this->outlineNames());
        $this->act($outlines[1]->getId()->toRfc4122(), 'duplicate');
        self::assertSame(['Acta', 'Acta (2)', 'Definición de proceso'], $this->outlineNames());
        $this->act($outlines[1]->getId()->toRfc4122(), 'off');
        self::assertSame(['Acta (2)', 'Definición de proceso'], $this->outlineNames(true));
        $this->client->request('GET', '/arbol-documental/guiones');
        self::assertResponseIsSuccessful();
        $this->act($outlines[1]->getId()->toRfc4122(), 'delete');
        self::assertSame(['Acta (2)', 'Definición de proceso'], $this->outlineNames());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return list<string> */
    private function outlineNames(bool $active = false): array
    {
        $this->em->clear();

        return array_map(static fn (DocumentOutline $o): string => $o->getName(), $this->service(DocumentOutlineRepository::class)->findByCentre($this->centreNow(), $active));
    }

    private function act(string $id, string $action): void
    {
        $this->client->request('POST', "/arbol-documental/guiones/{$id}/{$action}", ['_token' => $this->csrfToken('document_outline_' . $id)]);
        self::assertResponseRedirects('/arbol-documental/guiones');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    private function start(string $name, ?DocumentOutline $outline = null, ?Folder $folder = null): string
    {
        $folderId = ($folder ?? $this->folder)->getId()->toRfc4122();
        $this->client->request('POST', "/arbol-documental/carpetas/{$folderId}/redactar", [
            '_token'  => $this->csrfToken('write_new_' . $folderId),
            'name'    => $name,
            'outline' => $outline?->getId()->toRfc4122() ?? '',
        ]);
        self::assertResponseRedirects();

        return basename((string) $this->client->getResponse()->headers->get('Location'));
    }

    private function save(string $id, int $version, string $html, ?string $code = null): int
    {
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/borrador", [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrfToken('write_' . $id)], (string) json_encode(['version' => $version, 'content' => $html, 'code' => $code]));

        return $this->client->getResponse()->getStatusCode();
    }

    /** @param array<string, string> $fields */
    private function publish(string $id, int $version, array $fields = []): void
    {
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/publicar", $fields + ['_token' => $this->csrfToken('write_publish_' . $id), 'draftVersion' => $version]);
        self::assertResponseRedirects();
    }

    private function approve(string $id): void
    {
        $revision = $this->document($id)->getPendingRevision();
        self::assertNotNull($revision);
        $this->service(DocumentRevisionReviewer::class)->approve($revision, $this->em->getReference(Teacher::class, $this->manager->getId()) ?? $this->manager, null, $this->centreNow());
    }

    private function published(string $name, string $html): string
    {
        $this->loginAs($this->author, $this->centre);
        $id = $this->start($name);
        $this->save($id, 1, $html);
        $this->publish($id, 2);
        $this->approve($id);

        return $id;
    }

    private static function textOf(string $pdf): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'written_pdf_');
        file_put_contents($path, $pdf);

        return (string) preg_replace('/\s+/', ' ', (new PdfExtractor())->extract($path, 100000));
    }

    private function addImage(string $id, ?string $content = null, int $status = 201): string
    {
        $this->client->request('POST', "/arbol-documental/redactar/{$id}/imagenes", [], ['image' => $this->file($content ?? self::png(), 'foto.png')], ['HTTP_X_CSRF_TOKEN' => $this->csrfToken('write_' . $id)]);
        self::assertResponseStatusCodeSame($status);
        $answer = json_decode((string) $this->client->getResponse()->getContent(), true);

        return \is_array($answer) && \is_string($answer['id'] ?? null) ? $answer['id'] : '';
    }

    private static function png(int $side = 4): string
    {
        $picture = imagecreatetruecolor(max(1, $side), 4);
        self::assertNotFalse($picture);
        ob_start();
        imagepng($picture);

        return (string) ob_get_clean();
    }

    private function file(string $content, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'written_test_');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** The folder open in the document tree. */
    private function tree(): string
    {
        $this->client->request('GET', '/arbol-documental', ['section' => $this->folder->getDocumentSection()->getId()->toRfc4122(), 'folder' => $this->folder->getId()->toRfc4122()]);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function document(string $id): Document
    {
        $this->em->clear();

        return $this->service(DocumentRepository::class)->findById($id) ?? self::fail('The document is gone.');
    }

    private function draftOf(string $id): ?\App\Entity\DocumentDraft
    {
        return $this->service(DocumentDraftRepository::class)->findByDocument($this->document($id));
    }

    private function centreNow(): EducationalCentre
    {
        return $this->folderNow()->getEducationalCentre();
    }

    private function folderNow(): Folder
    {
        return $this->service(FolderRepository::class)->findById($this->folder->getId()->toRfc4122()) ?? self::fail('The folder is gone.');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    private function csrfToken(string $id): string
    {
        $requestStack = $this->service(\Symfony\Component\HttpFoundation\RequestStack::class);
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
}
