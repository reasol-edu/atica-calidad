<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\AuditChecklistTemplate;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** The audit checklists screens that the library test of AuditControllerTest doesn't walk: the editor, the deletion, a single export and the refusals. */
final class AuditChecklistControllerTest extends ControllerTestCase
{
    private const BASE = '/mejora/auditorias/listas';

    private EducationalCentre $centre;
    private Teacher $manager;
    private Teacher $stranger;
    private AuditChecklistTemplate $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $year         = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($year);
        $this->manager  = $this->teacher('calidad', $year);
        $this->stranger = $this->teacher('otro', $year);
        $this->centre->addQualityManager($this->manager);
        $this->template = (new AuditChecklistTemplate($this->centre, 'Compras', '8.4'))->setItems([
            ['clause' => '8.4', 'question' => '¿Se evalúa a los proveedores?', 'guidance' => null],
        ]);
        $this->persist($this->centre, $year, $this->manager, $this->stranger, $this->template);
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

    private function names(): array
    {
        $this->em->clear();
        $names = array_map(static fn (AuditChecklistTemplate $t): string => $t->getName(), $this->em->getRepository(AuditChecklistTemplate::class)->findAll());
        sort($names);

        return $names;
    }

    private function id(): string
    {
        return $this->template->getId()->toRfc4122();
    }

    private function save(?string $id, array $fields): void
    {
        $url = $id === null ? self::BASE . '/nueva' : self::BASE . '/' . $id;
        $this->client->request('GET', $url);
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('quality_checklist_' . ($id ?? 'new'))] + $fields);
    }

    public function testANewChecklistIsCreatedFromTheEditor(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', self::BASE . '/nueva');
        self::assertResponseIsSuccessful();

        $this->save(null, ['name' => ' Formación ', 'clause' => '7.2', 'items' => [
            ['clause' => '7.2', 'question' => ' ¿Hay plan de formación? ', 'guidance' => 'Ver el plan'],
            ['clause' => '', 'question' => '', 'guidance' => ''],
        ]]);

        self::assertResponseRedirects();
        self::assertSame(['Compras', 'Formación'], $this->names());
        $saved = $this->em->getRepository(AuditChecklistTemplate::class)->findOneBy(['name' => 'Formación']);
        // Whatever the order of the keys: MySQL sorts those of a JSON column its own way.
        self::assertEquals([['clause' => '7.2', 'question' => '¿Hay plan de formación?', 'guidance' => 'Ver el plan']], $saved->getItems());
    }

    public function testEditingKeepsWhatIsNotRemovedAndDropsWhatIs(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', self::BASE . '/' . $this->id());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('¿Se evalúa a los proveedores?', (string) $this->client->getResponse()->getContent());

        $this->save($this->id(), ['name' => 'Compras y proveedores', 'clause' => '8.4', 'items' => [
            ['clause' => '8.4', 'question' => '¿Se evalúa a los proveedores?', 'guidance' => '', 'remove' => '1'],
            ['clause' => '8.4.1', 'question' => '¿Se reevalúan cada año?', 'guidance' => ''],
        ]]);

        self::assertResponseRedirects(self::BASE . '/' . $this->id());
        self::assertSame(['Compras y proveedores'], $this->names());
        $saved = $this->em->getRepository(AuditChecklistTemplate::class)->findAll()[0];
        self::assertSame(['¿Se reevalúan cada año?'], array_column($saved->getItems(), 'question'));
    }

    public function testTheEditorShowsWhatIsWrongAndSavesNothing(): void
    {
        $this->loginAs($this->manager, $this->centre);

        // No name, and a point with a guidance but no question.
        $this->save($this->id(), ['name' => '', 'items' => [['clause' => '', 'question' => '', 'guidance' => 'Sin pregunta']]]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Pon un nombre.', (string) $this->client->getResponse()->getContent());

        // A name but no points at all.
        $this->save($this->id(), ['name' => 'Vacía', 'items' => []]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Añade al menos un punto.', (string) $this->client->getResponse()->getContent());

        self::assertSame(['Compras'], $this->names());
    }

    public function testASingleChecklistCanBeExportedAndOneOfAnotherCentreIsNotFound(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', self::BASE . '/exportar?lista=' . $this->id());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Compras.json', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertCount(1, $data['templates']);

        $this->client->request('GET', self::BASE . '/exportar?lista=01a2a739-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', self::BASE . '/01a2a739-0000-7000-8000-000000000000');
        self::assertResponseStatusCodeSame(404);
    }

    public function testDeletingNeedsTheTokenAndRemovesTheChecklist(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', self::BASE);

        $this->client->request('POST', self::BASE . '/' . $this->id() . '/eliminar', ['_token' => 'mal']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['Compras'], $this->names());

        $this->client->request('GET', self::BASE);
        $this->client->request('POST', self::BASE . '/' . $this->id() . '/eliminar', ['_token' => $this->csrfToken('quality_checklist_' . $this->id())]);
        self::assertResponseRedirects(self::BASE);
        self::assertSame([], $this->names());
    }

    public function testImportRefusesWhatIsNotAFileOrIsTooBigOrBroken(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', self::BASE);

        // No file at all.
        $this->client->request('POST', self::BASE . '/importar', ['_token' => $this->csrfToken('quality_checklists')]);
        $this->client->followRedirect();
        self::assertStringContainsString('Elige un fichero JSON', (string) $this->client->getResponse()->getContent());

        $path = tempnam(sys_get_temp_dir(), 'lists_');
        foreach ([
            'no es json'                                                     => 'no es un JSON válido',
            '{"format":"atica-calidad-audit-checklists","templates":[{"name":"","items":[]}]}' => 'sin nombre o sin puntos',
            '{"format":"atica-calidad-audit-checklists","templates":[{"name":"X","items":[{"question":""}]}]}' => 'sin texto',
        ] as $contents => $message) {
            file_put_contents($path, $contents);
            $this->client->request('GET', self::BASE);
            $this->client->request('POST', self::BASE . '/importar', ['_token' => $this->csrfToken('quality_checklists')], ['file' => new UploadedFile($path, 'x.json', 'application/json', null, true)]);
            $this->client->followRedirect();
            self::assertStringContainsString($message, (string) $this->client->getResponse()->getContent(), $contents);
        }

        // Over 2 MB.
        file_put_contents($path, str_repeat('a', 2 * 1024 * 1024 + 1));
        $this->client->request('GET', self::BASE);
        $this->client->request('POST', self::BASE . '/importar', ['_token' => $this->csrfToken('quality_checklists')], ['file' => new UploadedFile($path, 'x.json', 'application/json', null, true)]);
        $this->client->followRedirect();
        self::assertStringContainsString('2 MB como máximo', (string) $this->client->getResponse()->getContent());

        self::assertSame(['Compras'], $this->names());
    }

    public function testNobodyButTheQualityManagerGetsInOrDeletesOrImports(): void
    {
        $this->loginAs($this->stranger, $this->centre);
        foreach (['/nueva', '/' . $this->id(), '/exportar'] as $path) {
            $this->client->request('GET', self::BASE . $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
        foreach (['/iso', '/importar', '/' . $this->id() . '/eliminar'] as $path) {
            $this->client->request('POST', self::BASE . $path);
            self::assertResponseStatusCodeSame(403, $path);
        }
        self::assertSame(['Compras'], $this->names());
    }
}
