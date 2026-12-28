<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Repository\TeacherSettingValueRepository;
use App\Tests\Integration\ControllerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The welcome card of the Inicio: worded for each profile, closed once and for all by its owner. */
final class DashboardWelcomeTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->persist($this->centre, $this->year);
    }

    /** The definition the migration seeds (the test database is built from the mapping, not from the migrations). */
    private function defineSetting(): void
    {
        $this->persist((new SettingDefinition())
            ->setKey('display.welcome')
            ->setType(SettingType::Boolean)
            ->setDefaultValue('true')
            ->setTeacherScope(true));
    }

    private function teacher(string $username): Teacher
    {
        $teacher = (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
        $this->year->addTeacher($teacher);
        $this->persist($teacher);

        return $teacher;
    }

    private function teacherWithProfile(string $profile): Teacher
    {
        $teacher = $this->teacher($profile);
        match ($profile) {
            'management' => $this->centre->getAdmins()->add($teacher),
            'quality'    => $this->centre->getQualityManagers()->add($teacher),
            'auditor'    => $this->centre->getInternalAuditors()->add($teacher),
            default      => null,
        };
        $this->flush();

        return $teacher;
    }

    /** Everything «Primeros pasos» asks for, so that card is gone. */
    private function completeOnboarding(): void
    {
        $colleague = $this->teacher('colega');
        $this->centre->getQualityManagers()->add($colleague);
        $profile  = (new SpecificProfile())->setName('Tutor/a')->setEducationalCentre($this->centre);
        $section  = (new DocumentSection())->setName('Sección')->setEducationalCentre($this->centre);
        $folder   = (new Folder())->setName('Carpeta')->setDocumentSection($section);
        $category = (new ActivityCategory())->setName('Categoría')->setEducationalCentre($this->centre);
        $activity = (new Activity())->setTitle('Actividad')->setCategory($category)->setStart(1, 9)->setEnd(30, 6);
        $this->persist(
            $profile,
            new SpecificProfileAssignment($profile, null, $colleague),
            $section,
            $folder,
            $category,
            $activity,
        );
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function profiles(): iterable
    {
        yield 'docente'                => ['teacher', ['/actividades', '/arbol-documental', '/mejora/comunicar'], 'La lista completa está en «Mis actividades»'];
        yield 'responsable de calidad' => ['quality', ['/actividades/seguimiento', '/arbol-documental', '/mejora'], 'para que las clasifiques'];
        yield 'auditoría interna'      => ['auditor', ['/mejora/auditorias', '/arbol-documental', '/mejora/comunicar'], 'Las auditorías del curso'];
        yield 'equipo directivo'       => ['management', ['/actividades/seguimiento', '/arbol-documental', '/mejora/comunicar'], 'Cómo va el resto del centro'];
    }

    /** @param list<string> $links */
    #[DataProvider('profiles')]
    public function testEachProfileGetsItsThreeLinesAndCanOpenThem(string $profile, array $links, string $text): void
    {
        $this->defineSetting();
        $this->completeOnboarding();
        $this->loginAs($this->teacherWithProfile($profile), $this->centre);

        $card = $this->client->request('GET', '/')->filter('[data-testid="welcome"]');

        self::assertCount(1, $card);
        self::assertSame($links, $card->filter('li a')->each(static fn ($a): string => (string) $a->attr('href')));
        self::assertStringContainsString($text, $card->text());
        self::assertStringNotContainsString('welcome.', $card->text(), 'A text is missing from dashboard.es.yaml.');

        foreach ($links as $link) {
            $this->client->request('GET', $link);
            self::assertResponseIsSuccessful(\sprintf('%s leads a %s to a page they cannot open.', $link, $profile));
        }
    }

    public function testClosingItIsRememberedForThatTeacherOnly(): void
    {
        $this->defineSetting();
        $teacher = $this->teacher('docente');
        $other   = $this->teacher('otra');
        $this->loginAs($teacher, $this->centre);

        $this->client->submit($this->client->request('GET', '/')->filter('[data-testid="welcome"] form')->form());

        self::assertResponseRedirects('/');
        self::assertCount(0, $this->client->followRedirect()->filter('[data-testid="welcome"]'));

        /** @var TeacherSettingValueRepository $values */
        $values = self::getContainer()->get(TeacherSettingValueRepository::class);
        self::assertSame('false', $values->findByTeacherIndexedByKey($teacher)['display.welcome']->getValue());

        // Another session of the same person (another device) does not see it again; a colleague does.
        $this->client->getCookieJar()->clear();
        $this->loginAs($teacher, $this->centre);
        self::assertCount(0, $this->client->request('GET', '/')->filter('[data-testid="welcome"]'));

        $this->client->getCookieJar()->clear();
        $this->loginAs($other, $this->centre);
        self::assertCount(1, $this->client->request('GET', '/')->filter('[data-testid="welcome"]'));
    }

    public function testClosingItNeedsTheToken(): void
    {
        $this->defineSetting();
        $this->loginAs($this->teacher('docente'), $this->centre);

        $this->client->request('POST', '/inicio/bienvenida/cerrar');

        self::assertResponseStatusCodeSame(403);
        self::assertCount(1, $this->client->request('GET', '/')->filter('[data-testid="welcome"]'));
    }

    /** «Acceder como» shows what the teacher sees, but the card is theirs to read and close. */
    public function testWhoeverAccessesAsATeacherNeitherSeesItNorClosesIt(): void
    {
        $this->defineSetting();
        $teacher = $this->teacher('docente');
        $admin   = $this->teacher('plataforma')->setAdmin(true);
        $this->flush();
        $this->loginAs($teacher, $this->centre);
        $token = (string) $this->client->request('GET', '/')->filter('[data-testid="welcome"] input[name="_token"]')->attr('value');

        $this->client->getCookieJar()->clear();
        $this->loginAs($admin, $this->centre);
        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'docente', '_target_path' => '/']);
        self::assertCount(0, $this->client->request('GET', '/')->filter('[data-testid="welcome"]'));
        $this->client->request('POST', '/inicio/bienvenida/cerrar', ['_token' => $token]);

        /** @var TeacherSettingValueRepository $values */
        $values = self::getContainer()->get(TeacherSettingValueRepository::class);
        self::assertSame([], $values->findByTeacherIndexedByKey($teacher));
    }

    public function testManagementSeesPrimerosPasosFirstAndNotBothCards(): void
    {
        $this->defineSetting();
        $this->loginAs($this->teacherWithProfile('management'), $this->centre);

        $crawler = $this->client->request('GET', '/');

        self::assertCount(1, $crawler->filter('#onboarding-title'));
        self::assertCount(0, $crawler->filter('[data-testid="welcome"]'));
    }

    /** A database that has not run the migration yet has no such setting: the page must not break, there is just no card. */
    public function testWithoutTheSettingDefinedThereIsNoCard(): void
    {
        $this->loginAs($this->teacher('docente'), $this->centre);

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="welcome"]'));
    }
}
