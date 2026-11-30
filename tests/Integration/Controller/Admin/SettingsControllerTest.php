<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\EducationalCentre;
use App\Entity\GlobalSettingValue;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

final class SettingsControllerTest extends ControllerTestCase
{
    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    public function testDeniedToANonAdmin(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', '/admin/ajustes');

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testRendersForAnAdmin(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('admin');
        $admin->setAdmin(true);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $this->client->request('GET', '/admin/ajustes');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /**
     * The search bar: the search on a line of its own, «only the modified ones» below it (shown only when some setting has a
     * value of its own), and every setting carries what the browser filters by.
     */
    public function testTheSearchBarAndWhatItFiltersBy(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('admin');
        $admin->setAdmin(true);
        $string = (new SettingDefinition())->setKey('test.nombre')->setType(SettingType::String)->setDefaultValue('a')->setGlobalScope(true)->setCategory('settings.category.display');
        $other  = (new SettingDefinition())->setKey('test.otro')->setType(SettingType::String)->setDefaultValue('b')->setGlobalScope(true)->setCategory('settings.category.trash');
        $this->persist($centre, $admin, $string, $other);

        $this->loginAs($admin, $centre);
        $crawler = $this->client->request('GET', '/admin/ajustes');
        $bar     = $crawler->filter('[data-controller="settings-nav"] [data-live-ignore]');
        self::assertCount(1, $bar->filter('input[type="search"][data-settings-nav-target="input"]'));
        $label = $bar->filter('label[data-settings-nav-target="modifiedLabel"]');
        self::assertStringContainsString('hidden', (string) $label->attr('class'), 'nothing modified: the checkbox is hidden');
        self::assertSame('0', $crawler->filter('li[data-settings-nav-target="item"]')->first()->attr('data-modified'));
        self::assertGreaterThanOrEqual(2, $bar->filter('a[data-settings-nav-target="chip"]')->count(), 'one chip per category');

        $definition = $this->em->getRepository(SettingDefinition::class)->findOneBy(['key' => 'test.nombre']);
        self::assertNotNull($definition);
        $this->persist((new GlobalSettingValue())->setDefinition($definition)->setValue('otro valor'));
        $crawler = $this->client->request('GET', '/admin/ajustes');
        $label   = $crawler->filter('label[data-settings-nav-target="modifiedLabel"]');
        self::assertStringNotContainsString('hidden', (string) $label->attr('class'));
        self::assertSame('1', trim($label->filter('[data-settings-nav-target="modifiedCount"]')->text()));
        $item = $crawler->filter('li[data-settings-nav-target="item"][data-search*="test.nombre"]');
        self::assertSame('1', $item->attr('data-modified'));
        self::assertSame('0', $crawler->filter('li[data-settings-nav-target="item"][data-search*="test.otro"]')->attr('data-modified'));
    }
}
