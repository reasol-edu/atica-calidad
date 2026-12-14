<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\GlobalSettingValue;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Entity\TeacherSettingValue;
use App\Tests\Integration\ControllerTestCase;

/** The colour theme: what is written on <html> from each teacher's and the platform's «display.theme» setting. */
final class ThemeTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private Teacher $teacher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('70' . substr(md5(uniqid('', true)), 0, 6))->setName('IES Tema')->setCity('Sevilla');
        $year         = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($year);
        $this->teacher = (new Teacher(new PersonName('Tema', 'Docente')))->setUsername('tema' . substr(md5(uniqid('', true)), 0, 6));
        $year->addTeacher($this->teacher);
        $this->persist($this->centre, $year, $this->teacher);
    }

    /** The definition the migration seeds (the test database is built from the mapping, not from the migrations). */
    private function definition(): SettingDefinition
    {
        $definition = (new SettingDefinition())
            ->setKey('display.theme')
            ->setType(SettingType::Choice)
            ->setDefaultValue('system')
            ->setChoices('system,light,dark')
            ->setGlobalScope(true)
            ->setTeacherScope(true);
        $this->persist($definition);

        return $definition;
    }

    private function themeOf(string $url): string
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $crawler->filter('html')->attr('data-theme');
    }

    public function testWithoutAChoiceTheThemeFollowsTheDevice(): void
    {
        $this->definition();
        $this->loginAs($this->teacher, $this->centre);

        self::assertSame('system', $this->themeOf('/calendario'));
    }

    /** A database that has not run the migration yet has no such setting: the page must not break, it follows the device. */
    public function testWithoutTheSettingDefinedTheThemeFollowsTheDevice(): void
    {
        self::assertSame('system', $this->themeOf('/login'));

        $this->loginAs($this->teacher, $this->centre);
        self::assertSame('system', $this->themeOf('/calendario'));
    }

    public function testEveryPageLoadsTheThemeScriptInTheHeadWithTheNonce(): void
    {
        $this->loginAs($this->teacher, $this->centre);

        $crawler = $this->client->request('GET', '/calendario');

        $script = $crawler->filter('head script[src$="/static/theme.js"]');
        self::assertCount(1, $script);
        self::assertNotSame('', (string) $script->attr('nonce'), 'The CSP (strict-dynamic) ignores a script without the request\'s nonce.');
        self::assertFileExists(\dirname(__DIR__, 3) . '/public/static/theme.js');
    }

    public function testATeachersChoiceWins(): void
    {
        $this->persist((new TeacherSettingValue())->setDefinition($this->definition())->setTeacher($this->teacher)->setValue('dark'));
        $this->loginAs($this->teacher, $this->centre);

        self::assertSame('dark', $this->themeOf('/calendario'));
    }

    public function testThePlatformDefaultAppliesToWhoHasNotChosenAndToTheLoginPage(): void
    {
        $this->persist((new GlobalSettingValue())->setDefinition($this->definition())->setValue('dark'));

        self::assertSame('dark', $this->themeOf('/login'));

        $this->loginAs($this->teacher, $this->centre);
        self::assertSame('dark', $this->themeOf('/calendario'));
    }

    public function testALockedPlatformValueBeatsTheTeachersChoice(): void
    {
        $definition = $this->definition();
        $this->persist(
            (new GlobalSettingValue())->setDefinition($definition)->setValue('light')->setLocked(true),
            (new TeacherSettingValue())->setDefinition($definition)->setTeacher($this->teacher)->setValue('dark'),
        );
        $this->loginAs($this->teacher, $this->centre);

        self::assertSame('light', $this->themeOf('/calendario'));
    }

    public function testAnUnknownValueFallsBackToTheDevice(): void
    {
        $this->persist((new TeacherSettingValue())->setDefinition($this->definition())->setTeacher($this->teacher)->setValue('sepia'));
        $this->loginAs($this->teacher, $this->centre);

        self::assertSame('system', $this->themeOf('/calendario'));
    }
}
