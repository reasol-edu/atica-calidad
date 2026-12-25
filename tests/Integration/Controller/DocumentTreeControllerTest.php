<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Repository\DocumentSectionRepository;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** The document tree's own screens: who sees the editing tab, and the JSON export and import (a full replace). */
final class DocumentTreeControllerTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private Teacher $manager;
    private Teacher $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $year         = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($year);
        $this->manager = $this->teacher('calidad', $year);
        $this->member  = $this->teacher('docente', $year);
        $this->centre->addQualityManager($this->manager);
        $this->persist($this->centre, $year, $this->manager, $this->member);
    }

    private function teacher(string $username, AcademicYear $year): Teacher
    {
        $teacher = (new Teacher(new PersonName(ucfirst($username), 'Prueba')))->setUsername($username);
        $teacher->addAcademicYear($year);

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

    /** @return list<string> the names of the centre's sections */
    private function sectionNames(): array
    {
        $this->em->clear();
        $names = array_map(
            static fn (DocumentSection $s): string => $s->getName(),
            self::getContainer()->get(DocumentSectionRepository::class)->findAllByCentre($this->em->getRepository(EducationalCentre::class)->find($this->centre->getId())),
        );
        sort($names);

        return $names;
    }

    private function upload(string $contents, bool $withToken = true): void
    {
        $this->client->request('GET', '/arbol-documental/importar');
        $path = tempnam(sys_get_temp_dir(), 'tree');
        file_put_contents($path, $contents);
        $this->client->request(
            'POST',
            '/arbol-documental/importar',
            $withToken ? ['_token' => $this->csrfToken('import_document_sections')] : [],
            ['json' => new UploadedFile($path, 'arbol.json', 'application/json', null, true)],
        );
    }

    public function testEveryoneSeesTheTreeButOnlyTheQualityManagerGetsTheEditingTab(): void
    {
        $this->loginAs($this->member, $this->centre);
        $this->client->request('GET', '/arbol-documental?tab=edit');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('href="/arbol-documental?tab=edit"', (string) $this->client->getResponse()->getContent());

        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/arbol-documental?tab=edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('href="/arbol-documental?tab=edit"', (string) $this->client->getResponse()->getContent());
    }

    public function testOnlyTheQualityManagerCanExportOrImport(): void
    {
        $this->loginAs($this->member, $this->centre);
        $this->client->request('GET', '/arbol-documental/exportar');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/arbol-documental/importar');
        self::assertResponseStatusCodeSame(403);
    }

    public function testExportDownloadsTheTreeAsJson(): void
    {
        $this->persist((new DocumentSection())->setEducationalCentre($this->centre)->setName('Procesos')->setPosition(0));

        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/arbol-documental/exportar');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('arbol-documental-12345678.json', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('document_sections', $data['type']);
        self::assertSame('Procesos', $data['sections'][0]['name']);
    }

    public function testImportReplacesTheWholeTreeWithWhatTheFileBrings(): void
    {
        $this->persist((new DocumentSection())->setEducationalCentre($this->centre)->setName('Antigua')->setPosition(0));
        $this->loginAs($this->manager, $this->centre);

        $this->upload((string) json_encode(['type' => 'document_sections', 'sections' => [
            ['name' => 'Gestión', 'profiles' => [['profile' => 'Perfil que no existe', 'listItemPath' => null]], 'children' => [
                ['name' => 'Compras', 'profiles' => [], 'children' => []],
            ]],
        ]]));

        self::assertResponseRedirects('/arbol-documental?tab=edit');
        self::assertSame(['Compras', 'Gestión'], $this->sectionNames());
    }

    public function testImportRefusesAFileThatIsNotATreeAndKeepsTheCurrentOne(): void
    {
        $this->persist((new DocumentSection())->setEducationalCentre($this->centre)->setName('Se queda')->setPosition(0));
        $this->loginAs($this->manager, $this->centre);

        foreach (['no es json', '[1, 2]', '{"type": "otra cosa", "sections": []}', '"texto"'] as $contents) {
            $this->upload($contents);
            self::assertResponseIsSuccessful();
            self::assertSame(['Se queda'], $this->sectionNames(), $contents);
        }
    }

    public function testImportNeedsAFileAndAValidToken(): void
    {
        $this->loginAs($this->manager, $this->centre);

        $this->client->request('GET', '/arbol-documental/importar');
        $this->client->request('POST', '/arbol-documental/importar', ['_token' => $this->csrfToken('import_document_sections')]);
        self::assertResponseIsSuccessful();

        $this->upload('{"type": "document_sections", "sections": []}', false);
        self::assertResponseStatusCodeSame(403);
    }
}
