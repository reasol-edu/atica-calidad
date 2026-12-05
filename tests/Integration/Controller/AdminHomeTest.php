<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\ActivityLog;
use App\Entity\GlobalSettingValue;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

/** The cards of Administración: every one says something about its own state, not just what it is for. */
final class AdminHomeTest extends ControllerTestCase
{
    private function admin(): Teacher
    {
        $admin = (new Teacher(new PersonName('Admin', 'Global')))->setUsername('admin.home')->setAdmin(true);
        $this->persist($admin);
        $this->loginAs($admin);

        return $admin;
    }

    public function testTheActivityLogCardSaysWhenTheLastEntryWasWrittenOrThatThereIsNone(): void
    {
        $this->admin();
        $this->client->request('GET', '/admin');
        self::assertSelectorTextContains('body', 'Aún no hay ningún registro.');

        $this->persist(new ActivityLog(new \DateTimeImmutable('2026-03-04 10:15:00'), '203.0.113.9', 'auth.login'));
        $this->persist(new ActivityLog(new \DateTimeImmutable('2026-03-02 08:00:00'), '203.0.113.9', 'auth.login'));
        $this->client->request('GET', '/admin');

        self::assertSelectorTextContains('body', 'Último registro: 04/03/2026 10:15');
    }

    public function testTheSettingsCardIsAlwaysTheLastOne(): void
    {
        $this->admin();
        $crawler = $this->client->request('GET', '/admin');

        $cards = $crawler->filter('main .grid > a');
        self::assertGreaterThan(1, $cards->count());
        self::assertSame('/admin/ajustes', $cards->last()->attr('href'));
        self::assertCount(1, $crawler->filter('main .grid > a[href="/admin/ajustes"]'));
    }

    public function testTheSettingsCardSaysEverythingIsDefaultWhenNothingWasChanged(): void
    {
        $this->admin();
        $this->client->request('GET', '/admin');

        self::assertSelectorTextContains('body', 'Todos los ajustes tienen su valor por defecto.');
    }

    public function testTheSettingsCardCountsTheSettingsThatHaveAValueOfTheirOwn(): void
    {
        $one = (new SettingDefinition())->setKey('a.one')->setType(SettingType::String)->setDefaultValue('x')->setGlobalScope(true);
        $two = (new SettingDefinition())->setKey('a.two')->setType(SettingType::String)->setDefaultValue('x')->setGlobalScope(true);
        $this->persist($one, $two, (new GlobalSettingValue())->setDefinition($one)->setValue('y'), (new GlobalSettingValue())->setDefinition($two)->setValue('z'));

        $this->admin();
        $this->client->request('GET', '/admin');

        self::assertSelectorTextContains('body', '2 ajustes con valor propio.');
    }

    public function testTheSettingsCardUsesTheSingularForOne(): void
    {
        $one = (new SettingDefinition())->setKey('a.one')->setType(SettingType::String)->setDefaultValue('x')->setGlobalScope(true);
        $this->persist($one, (new GlobalSettingValue())->setDefinition($one)->setValue('y'));

        $this->admin();
        $this->client->request('GET', '/admin');

        self::assertSelectorTextContains('body', '1 ajuste con valor propio.');
    }

    /**
     * The new-version notice: nothing, and no request, while it is off (as it ships); turned on, a strip in Administración when a
     * later version is published, and the details with the project's own link in System status.
     */
    public function testTheNewVersionNoticeIsOptInAndLinksToTheProjectsRelease(): void
    {
        \App\Tests\Support\ReleaseHttpClient::clear();
        \App\Tests\Support\ReleaseHttpClient::willPublish('v99.0.0');
        $definition = (new SettingDefinition())->setKey('updates.check_enabled')->setType(SettingType::Boolean)->setDefaultValue('false')
            ->setGlobalScope(true)->setCentreScope(false)->setTeacherScope(false)->setCategory('settings.category.maintenance');
        $this->persist($definition);
        $this->admin();

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-update-notice]'));
        $crawler = $this->client->request('GET', '/admin/estado');
        self::assertStringContainsString('El aviso de versiones nuevas está desactivado', $crawler->filter('#version')->text());
        self::assertSame(0, \App\Tests\Support\ReleaseHttpClient::$requests, 'off: nothing leaves the server');

        $this->persist((new GlobalSettingValue())->setDefinition($this->em->getRepository(SettingDefinition::class)->findOneBy(['key' => 'updates.check_enabled']))->setValue('true'));
        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('la 99.0.0', $crawler->filter('[data-update-notice]')->text());
        $crawler = $this->client->request('GET', '/admin/estado');
        $link    = $crawler->filter('#version a[target="_blank"]');
        self::assertSame('https://github.com/reasol-edu/atica-calidad/releases/tag/v99.0.0', $link->attr('href'), 'not the address in the answer');
        self::assertStringNotContainsString('<script>alert(1)', (string) $this->client->getResponse()->getContent(), 'the release\'s text is never shown');
    }
}
