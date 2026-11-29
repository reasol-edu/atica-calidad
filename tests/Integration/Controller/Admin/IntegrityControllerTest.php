<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Service\DocumentCreationService;
use App\Service\Integrity\RevisionIntegrity;
use App\Tests\Integration\ControllerTestCase;

/** «Integridad de los documentos»: off by default, and with the chain on, sealing, checking and taking the chain away. */
final class IntegrityControllerTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private Teacher $admin;

    private function setUpCentre(bool $chainOn): void
    {
        $this->persist((new SettingDefinition())->setKey(RevisionIntegrity::SETTING)->setType(SettingType::Boolean)->setDefaultValue($chainOn ? 'true' : 'false')->setGlobalScope(true)->setCentreScope(true));
        $this->centre = (new EducationalCentre())->setCode('29000003')->setName('IES Prueba')->setCity('Málaga');
        $this->admin  = (new Teacher(new PersonName('Javier', 'Morales')))->setUsername('direccion');
        $this->centre->getAdmins()->add($this->admin);
        $section = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Calidad');
        $folder  = (new Folder())->setDocumentSection($section)->setName('Actas');
        $this->persist($this->centre, $this->admin, $section, $folder);

        /** @var DocumentCreationService $creation */
        $creation = self::getContainer()->get(DocumentCreationService::class);
        foreach (['Acta 1', 'Acta 2'] as $name) {
            $creation->createFromStoredFile($folder, $name, null, null, $creation->storeFile($name, 'text/plain', 'acta.txt'), $this->admin);
        }
        $this->flush();
    }

    private function url(string $suffix = ''): string
    {
        return '/centro/' . $this->centre->getId()->toRfc4122() . '/integridad' . $suffix;
    }

    public function testOffItSaysSoAndSealsNothing(): void
    {
        $this->setUpCentre(false);
        $this->loginAs($this->admin, $this->centre);

        $crawler = $this->client->request('GET', $this->url());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="integrity-off"]'));
        self::assertCount(0, $crawler->filter('[data-testid="integrity-seal"]'));
    }

    public function testOnTheRevisionsAreSealedAndTheChainChecksAndDownloads(): void
    {
        $this->setUpCentre(true);
        $this->loginAs($this->admin, $this->centre);

        $crawler = $this->client->request('GET', $this->url());
        self::assertSelectorTextContains('[data-testid="integrity-status"] dd', '2');

        $this->client->submit($crawler->filter('[data-testid="integrity-verify"]')->form());
        self::assertSelectorTextContains('[data-testid="integrity-report"]', 'íntegra');

        $this->client->request('GET', $this->url('/cadena.json'));
        self::assertResponseIsSuccessful();
        $chain = json_decode($this->getStreamedContent(), true);
        self::assertIsArray($chain);
        self::assertCount(2, $chain['links']);
        self::assertSame(RevisionIntegrity::hashOf($chain['links'][0]['prev_hash'], $chain['links'][0]['payload']), $chain['links'][0]['hash'], 'an auditor can recompute it');
    }

    public function testATeacherOfTheCentreCannotOpenIt(): void
    {
        $this->setUpCentre(true);
        $teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz');
        $this->persist($teacher);
        $this->loginAs($teacher, $this->centre);

        $this->client->request('GET', $this->url());
        self::assertResponseStatusCodeSame(403);
    }
}
