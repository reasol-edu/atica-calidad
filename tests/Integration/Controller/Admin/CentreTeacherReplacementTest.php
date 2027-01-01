<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Indicator;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Service\PendingImportStore;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The screens of a substitution between teachers: «Sustituir» in the list, «sustituye a» when adding, registering or importing, and
 * ending it (or the substitute leaving the year).
 */
final class CentreTeacherReplacementTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private AcademicYear $year;
    private Teacher $director;
    private Teacher $ana;
    private Teacher $ben;
    private SpecificProfile $head;
    private ListItem $physics;
    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->director = (new Teacher(new PersonName('Dire', 'Ctor')))->setUsername('director');
        $this->ana      = (new Teacher(new PersonName('Ana', 'Alonso')))->setUsername('ana');
        $this->ben      = (new Teacher(new PersonName('Ben', 'Blanco')))->setUsername('ben');
        $this->centre->getAdmins()->add($this->director);
        foreach ([$this->director, $this->ana, $this->ben] as $teacher) {
            $this->year->addTeacher($teacher);
        }
        $this->head    = (new SpecificProfile())->setName('Jefatura')->setEducationalCentre($this->centre)->setPosition(0);
        $this->physics = (new ListItem())->setEducationalCentre($this->centre)->setName('Física');
        $this->head->addAssignment($this->ana);
        $this->physics->addTeacher($this->ana);
        $this->persist($this->centre, $this->year, $this->director, $this->ana, $this->ben, $this->head, $this->physics);

        $this->base = '/centro/' . $this->centre->getId()->toRfc4122() . '/docentes-curso';
        $this->loginAs($this->director, $this->centre);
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

    private function id(Teacher $teacher): string
    {
        return $teacher->getId()->toRfc4122();
    }

    private function teacherByUsername(string $username): Teacher
    {
        $teacher = $this->em->getRepository(Teacher::class)->findOneBy(['username' => $username]);
        self::assertNotNull($teacher, $username);

        return $teacher;
    }

    private function hasInherited(string $username): bool
    {
        $teacher = $this->teacherByUsername($username);
        $physics = $this->em->find(ListItem::class, $this->physics->getId());
        self::assertNotNull($physics);

        return $physics->hasTeacher($teacher);
    }

    private function startReplacementByPost(): void
    {
        $this->client->request('GET', $this->base);
        $this->client->request('POST', $this->base . '/' . $this->id($this->ben) . '/sustituir', [
            '_token'   => $this->csrfToken('replace_centre_teacher_' . $this->id($this->ben)),
            'replaces' => $this->id($this->ana),
            'starts_on' => '',
        ]);
    }

    public function testTheReplaceFormStartsTheSubstitutionAndTheListMarksIt(): void
    {
        $this->client->request('GET', $this->base . '/' . $this->id($this->ben) . '/sustituir');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="replaces"]');

        $this->startReplacementByPost();
        self::assertResponseRedirects($this->base);
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('Sustituye a Ana Alonso', $crawler->filter('[data-testid="replaces"]')->text());
        self::assertStringContainsString('Le sustituye Ben Blanco', $crawler->filter('[data-testid="replaced-by"]')->text());
        self::assertStringContainsString('1 asignación(es) de perfil y 1 elemento(s) de lista', $crawler->filter('body')->text());
        $this->em->clear();
        self::assertTrue($this->hasInherited('ben'));
        self::assertTrue($this->hasInherited('ana'), 'a copy: she keeps hers');
    }

    public function testTheReplaceFormRefusesWhatIsNotValid(): void
    {
        $url = $this->base . '/' . $this->id($this->ben) . '/sustituir';
        $this->client->request('GET', $url);
        $token = $this->csrfToken('replace_centre_teacher_' . $this->id($this->ben));

        $this->client->request('POST', $url, ['_token' => $token, 'replaces' => '']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Elige un docente del curso distinto de este.', $this->client->getResponse()->getContent() ?: '');

        $this->client->request('POST', $url, ['_token' => $token, 'replaces' => $this->id($this->ben)]);
        self::assertStringContainsString('Elige un docente del curso distinto de este.', $this->client->getResponse()->getContent() ?: '', 'not himself');

        $this->client->request('POST', $url, ['_token' => $token, 'replaces' => $this->id($this->ana), 'starts_on' => 'ayer']);
        self::assertStringContainsString('Escribe una fecha válida.', $this->client->getResponse()->getContent() ?: '');

        $this->client->request('POST', $url, ['_token' => $token, 'replaces' => $this->id($this->ana), 'starts_on' => '2999-01-01']);
        self::assertStringContainsString('La sustitución no puede empezar en una fecha futura.', $this->client->getResponse()->getContent() ?: '');

        $this->client->request('POST', $url, ['_token' => 'malo', 'replaces' => $this->id($this->ana)]);
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(TeacherSubstitution::class)->count([]));
    }

    public function testASubstituteCannotBeAddedForSomeoneWhoAlreadyHasOne(): void
    {
        $carla = (new Teacher(new PersonName('Carla', 'Campos')))->setUsername('carla');
        $this->year->addTeacher($carla);
        $this->persist($carla);
        $this->startReplacementByPost();

        $this->client->request('POST', $this->base . '/' . $this->id($carla) . '/sustituir', [
            '_token'   => $this->csrfToken('replace_centre_teacher_' . $this->id($carla)),
            'replaces' => $this->id($this->ana),
        ]);

        self::assertStringContainsString('A Ana Alonso ya le sustituye Ben Blanco.', $this->client->getResponse()->getContent() ?: '');
    }

    public function testNobodyOutsideTheYearCanBeReplacingNorReplaced(): void
    {
        $outsider = (new Teacher(new PersonName('Fuera', 'Del Curso')))->setUsername('fuera');
        $this->persist($outsider);

        $this->client->request('GET', $this->base . '/' . $this->id($outsider) . '/sustituir');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', $this->base . '/' . $this->id($this->ben) . '/sustituir', [
            '_token'   => $this->csrfToken('replace_centre_teacher_' . $this->id($this->ben)),
            'replaces' => $this->id($outsider),
        ]);
        self::assertStringContainsString('Elige un docente del curso distinto de este.', $this->client->getResponse()->getContent() ?: '');
    }

    public function testEndingTheSubstitutionTakesAwayWhatWasCopied(): void
    {
        $this->startReplacementByPost();
        $this->client->request('GET', $this->base);

        $this->client->request('POST', $this->base . '/' . $this->id($this->ana) . '/terminar-sustitucion', [
            '_token' => $this->csrfToken('end_replacement_' . $this->id($this->ana)),
        ]);
        self::assertResponseRedirects($this->base);
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('Sustitución terminada', $crawler->filter('body')->text());
        self::assertCount(0, $crawler->filter('[data-testid="replaced-by"]'));
        $this->em->clear();
        self::assertFalse($this->hasInherited('ben'));
        self::assertTrue($this->hasInherited('ana'));

        // Nobody is replacing her any more.
        $this->client->request('POST', $this->base . '/' . $this->id($this->ana) . '/terminar-sustitucion', [
            '_token' => $this->csrfToken('end_replacement_' . $this->id($this->ana)),
        ]);
        self::assertStringContainsString('no le sustituye nadie', $this->client->followRedirect()->filter('body')->text());

        $this->client->request('POST', $this->base . '/' . $this->id($this->ana) . '/terminar-sustitucion', ['_token' => 'malo']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAddingAnExistingTeacherCanReplaceSomeone(): void
    {
        $carla = (new Teacher(new PersonName('Carla', 'Campos')))->setUsername('carla');
        $this->persist($carla);

        $this->client->request('GET', $this->base);
        $this->client->request('POST', $this->base . '/añadir', [
            '_token'   => $this->csrfToken('add_centre_teacher'),
            'username' => 'carla',
            'replaces' => $this->id($this->ana),
        ]);

        self::assertResponseRedirects($this->base);
        $this->em->clear();
        self::assertTrue($this->hasInherited('carla'));
    }

    public function testRegisteringANewTeacherCanReplaceSomeone(): void
    {
        $this->client->request('GET', $this->base . '/registrar?replaces=' . $this->id($this->ana));
        self::assertSelectorTextContains('select[name="replaces"] option[selected]', 'Alonso, Ana');

        $this->client->request('POST', $this->base . '/registrar', [
            '_token'      => $this->csrfToken('register_centre_teacher'),
            'first_name'  => 'Nuevo',
            'last_name'   => 'Docente',
            'username'    => 'nuevo',
            'email'       => '',
            'password'    => 'contraseña-larga-123',
            'active'      => '1',
            'auth_method' => 'local',
            'replaces'    => $this->id($this->ana),
        ]);

        self::assertResponseRedirects($this->base);
        $this->em->clear();
        self::assertTrue($this->hasInherited('nuevo'));
    }

    public function testUnknownUsernameKeepsTheChosenSubstitutionOnTheWayToRegister(): void
    {
        $this->client->request('GET', $this->base);
        $this->client->request('POST', $this->base . '/añadir', [
            '_token'   => $this->csrfToken('add_centre_teacher'),
            'username' => 'nadie',
            'replaces' => $this->id($this->ana),
        ]);

        self::assertResponseRedirects($this->base . '/registrar?username=nadie&replaces=' . $this->id($this->ana));
    }

    public function testRemovingTheSubstituteEndsWhatTheyWereReplacing(): void
    {
        $this->startReplacementByPost();
        $this->client->request('GET', $this->base);

        $this->client->request('POST', $this->base . '/' . $this->id($this->ben) . '/quitar', [
            '_token' => $this->csrfToken('remove_centre_teacher_' . $this->id($this->ben)),
        ]);
        $crawler = $this->client->followRedirect();

        self::assertStringContainsString('También ha terminado la sustitución de Ana Alonso.', $crawler->filter('body')->text());
        $this->em->clear();
        self::assertSame([], $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]));
        self::assertFalse($this->hasInherited('ben'));
    }

    public function testTheImportPreviewOffersAndAppliesTheSubstitution(): void
    {
        $header = "\"Empleado/a\",\"Usuario IdEA\",\"Cuenta Google/Microsoft\"\n";
        $crawler = $this->upload($header . "\"Campos, Carla\",\"carla\",\"\"\n\"Ana, Ana\",\"ana\",\"\"\n");

        self::assertCount(1, $crawler->filter('select[name="replaces[carla]"]'), 'only whoever joins the year now');
        self::assertCount(0, $crawler->filter('select[name="replaces[ana]"]'));

        $form = $crawler->filter('form[data-controller="teacher-import-preview"]');
        $this->client->request('POST', $this->base . '/importar', [
            'import_confirmed' => '1',
            'import_id'        => $form->filter('input[name="import_id"]')->attr('value'),
            '_token'           => $form->filter('input[name="_token"]')->attr('value'),
            'usernames'        => ['carla'],
            'replaces'         => ['carla' => $this->id($this->ana), 'ben' => $this->id($this->ana)],
        ]);

        self::assertResponseRedirects($this->base);
        $this->em->clear();
        self::assertTrue($this->hasInherited('carla'));
        self::assertFalse($this->hasInherited('ben'), 'someone not being imported cannot get a substitution through the form');
    }

    /** @return list<string> «replaced>substitute» of the substitutions going on */
    private function open(): array
    {
        $open = array_map(
            static fn (TeacherSubstitution $s): string => $s->getReplaced()->getUsername() . '>' . $s->getSubstitute()->getUsername(),
            $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]),
        );
        sort($open);

        return $open;
    }

    public function testAnImportThatReplacesAndRemovesTheSameTeacherPassesTheChainOn(): void
    {
        // Ben replaces Ana, who only has list items (so he can be taken out of the year), and Carla comes to replace him.
        foreach ($this->head->getAssignments() as $assignment) {
            $this->head->removeAssignment($assignment);
        }
        $this->em->flush();
        $this->startReplacementByPost();

        $header  = "\"Empleado/a\",\"Usuario IdEA\",\"Cuenta Google/Microsoft\"\n";
        $form    = $this->upload($header . "\"Campos, Carla\",\"carla\",\"\"\n\"Alonso, Ana\",\"ana\",\"\"\n")->filter('form[data-controller="teacher-import-preview"]');
        $this->client->request('POST', $this->base . '/importar', [
            'import_confirmed' => '1',
            'import_id'        => $form->filter('input[name="import_id"]')->attr('value'),
            '_token'           => $form->filter('input[name="_token"]')->attr('value'),
            'usernames'        => ['carla'],
            'replaces'         => ['carla' => $this->id($this->ben)],
            'remove_missing'   => '1',
            'remove_teachers'  => [$this->id($this->ben)],
        ]);

        self::assertResponseRedirects($this->base);
        $this->em->clear();
        self::assertSame(['ana>carla'], $this->open());
        self::assertTrue($this->hasInherited('carla'));
        self::assertFalse($this->hasInherited('ben'));
    }

    public function testClearingTheChosenTeacherWhenRegisteringCancelsTheSubstitution(): void
    {
        $url = $this->base . '/registrar?username=nuevo&replaces=' . $this->id($this->ana);
        $this->client->request('GET', $url);
        $this->client->request('POST', $url, [
            '_token'      => $this->csrfToken('register_centre_teacher'),
            'first_name'  => 'Nuevo',
            'last_name'   => 'Docente',
            'username'    => 'nuevo',
            'active'      => '1',
            'auth_method' => 'external',
            'replaces'    => '',
        ]);

        self::assertResponseRedirects($this->base);
        $this->em->clear();
        self::assertSame([], $this->open());
        self::assertFalse($this->hasInherited('nuevo'));
    }

    public function testAMalformedTeacherToReplaceIsIgnored(): void
    {
        $this->client->request('GET', $this->base . '/registrar?replaces=abc');
        self::assertResponseIsSuccessful();

        $url = $this->base . '/' . $this->id($this->ben) . '/sustituir';
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('replace_centre_teacher_' . $this->id($this->ben)), 'replaces' => 'abc']);
        self::assertStringContainsString('Elige un docente del curso distinto de este.', $this->client->getResponse()->getContent() ?: '');
    }

    /** @param list<Teacher> $teachers */
    private function activateNewYear(array $teachers): void
    {
        $centre = $this->em->find(EducationalCentre::class, $this->centre->getId());
        self::assertNotNull($centre);
        $next = (new AcademicYear())->setName('2027-2028')->setEducationalCentre($centre);
        foreach ($teachers as $teacher) {
            $next->addTeacher($this->teacherByUsername($teacher->getUsername()));
        }
        $this->persist($next);
        $years = '/centro/' . $this->centre->getId()->toRfc4122() . '/cursos';
        $this->client->request('GET', $years);
        $this->client->request('POST', $years . '/' . $next->getId()->toRfc4122() . '/activar', [
            '_token' => $this->csrfToken('activate_year_' . $next->getId()->toRfc4122()),
        ]);
        self::assertResponseRedirects($years);
    }

    public function testActivatingAnotherYearEndsTheOpenSubstitutions(): void
    {
        $this->startReplacementByPost();
        $this->activateNewYear([$this->director, $this->ana, $this->ben]);

        self::assertStringContainsString('Ha terminado 1 sustitución', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertSame([], $this->open());
        self::assertFalse($this->hasInherited('ben'), 'what was copied goes away');
        self::assertTrue($this->hasInherited('ana'));
        self::assertCount(0, $this->client->request('GET', $this->base)->filter('[data-testid="replaced-by"]'));
    }

    public function testActivatingAYearAsksFirstOnlyWhenThereAreOpenSubstitutions(): void
    {
        $this->persist((new AcademicYear())->setName('2027-2028')->setEducationalCentre($this->centre));
        $years = '/centro/' . $this->centre->getId()->toRfc4122() . '/cursos';
        $ends  = 'Terminará 1 sustitución';

        self::assertCount(0, $this->client->request('GET', $years)->filter('form[action$="/activar"][data-confirm]'));
        self::assertStringNotContainsString($ends, (string) $this->client->request('GET', $years . '/preparar')->filter('form[action$="/activar"]')->attr('data-confirm'));

        $this->startReplacementByPost();

        self::assertStringContainsString($ends, (string) $this->client->request('GET', $years)->filter('form[action$="/activar"]')->attr('data-confirm'));
        self::assertStringContainsString($ends, (string) $this->client->request('GET', $years . '/preparar')->filter('form[action$="/activar"]')->attr('data-confirm'));
    }

    public function testActivatingFromTheChecklistEndsThemToo(): void
    {
        $this->persist((new AcademicYear())->setName('2027-2028')->setEducationalCentre($this->centre));
        $this->startReplacementByPost();
        $setup = '/centro/' . $this->centre->getId()->toRfc4122() . '/cursos/preparar';
        $form  = $this->client->request('GET', $setup)->filter('form[action$="/activar"]');

        $this->client->request('POST', $setup . '/activar', ['_token' => $form->filter('input[name="_token"]')->attr('value')]);

        self::assertResponseRedirects($setup);
        $this->em->clear();
        self::assertSame([], $this->open());
        self::assertFalse($this->hasInherited('ben'));
    }

    /** Version 2.24 did not end them with their year. */
    private function leaveItOpenInAnOldYear(): AcademicYear
    {
        $this->startReplacementByPost();
        $this->em->clear();
        $centre = $this->em->find(EducationalCentre::class, $this->centre->getId());
        self::assertNotNull($centre);
        $old  = $centre->getActiveAcademicYear();
        $next = (new AcademicYear())->setName('2027-2028')->setEducationalCentre($centre);
        $next->addTeacher($this->teacherByUsername('director'));
        $centre->setActiveAcademicYear($next);
        $this->persist($next, $centre);
        self::assertNotNull($old);

        return $old;
    }

    public function testOneLeftOpenByAnEarlierVersionIsShownApartAndCanBeManaged(): void
    {
        $this->leaveItOpenInAnOldYear();

        $notice = $this->client->request('GET', $this->base)->filter('[data-testid="unlisted-substitutions"]');
        self::assertStringContainsString('Ben Blanco sustituye a Ana Alonso', $notice->text());

        $this->client->request('GET', (string) $notice->filter('a')->attr('href'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="replacement-summary"]', 'Ben Blanco sustituye a Ana Alonso');
    }

    public function testDeletingItsYearEndsOneLeftOpenByAnEarlierVersion(): void
    {
        $old   = $this->leaveItOpenInAnOldYear();
        $years = '/centro/' . $this->centre->getId()->toRfc4122() . '/cursos';
        $form  = $this->client->request('GET', $years)->filter('form[action$="/' . $old->getId()->toRfc4122() . '/eliminar"]');
        self::assertStringContainsString('El registro de 1 sustitución entre docentes', (string) $form->attr('data-confirm'));
        $this->client->submit($form->form());

        self::assertStringContainsString('Curso académico eliminado', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertFalse($this->hasInherited('ben'));
    }

    public function testTheManagePageShowsWhereEachThingComesFrom(): void
    {
        $own = (new ListItem())->setEducationalCentre($this->centre)->setName('Química');
        $own->addTeacher($this->ben);
        $this->persist($own);
        $this->startReplacementByPost();
        self::assertCount(1, $this->client->request('GET', $this->base)->filter('a[href$="/' . $this->id($this->ana) . '/sustitucion"]'));

        // The list item is taken away from him meanwhile.
        $this->em->clear();
        $physics = $this->em->find(ListItem::class, $this->physics->getId());
        $physics?->removeTeacher($this->teacherByUsername('ben'));
        $this->em->flush();

        $page = $this->client->request('GET', $this->base . '/' . $this->id($this->ana) . '/sustitucion');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Jefatura', $page->filter('[data-testid="breakdown-inherited"]')->text());
        self::assertStringContainsString('Química', $page->filter('[data-testid="breakdown-own"]')->text());
        self::assertStringContainsString('Física', $page->filter('[data-testid="breakdown-lost"]')->text());
        self::assertCount(0, $page->filter('[data-testid="breakdown-others"]'));

        // Starting it again does not give it back, and says so.
        $this->startReplacementByPost();
        self::assertStringContainsString('No se le han devuelto a Ben Blanco 1 cosa(s)', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertFalse($this->hasInherited('ben'));
    }

    public function testTheEndingFormProposesTheUsualAndTellsWhatWasDone(): void
    {
        $indicator = (new Indicator($this->centre, 'Satisfacción', new \DateTimeImmutable()))->assignTo($this->ana, null);
        $this->persist($indicator);
        $this->startReplacementByPost();
        $this->em->clear();
        $this->em->find(ListItem::class, $this->physics->getId())?->removeTeacher($this->teacherByUsername('ben'));
        $this->em->flush();
        $manage = $this->base . '/' . $this->id($this->ana) . '/sustitucion';

        $form = $this->client->request('GET', $manage)->filter('form[action$="/terminar-sustitucion"]');
        self::assertSelectorTextContains('[data-testid="ending-pass"]', 'Satisfacción');
        self::assertSelectorExists('[data-testid="ending-pass"] input[checked]');
        self::assertSelectorTextContains('[data-testid="ending-drop"]', 'Física');
        self::assertSelectorNotExists('[data-testid="ending-drop"] input[checked]');
        self::assertSelectorTextContains('[data-testid="ending-leave"]', 'Ben Blanco');
        self::assertSelectorExists('[data-testid="ending-leave"] input[checked]');

        // An impossible day ends nothing and says why.
        foreach (['ayer' => 'Escribe una fecha válida', '2999-01-01' => 'no puede ser posterior a hoy', '2000-01-01' => 'no puede ser anterior'] as $day => $error) {
            $this->client->request('POST', (string) $form->attr('action'), ['_token' => $form->filter('input[name="_token"]')->attr('value'), 'ended_on' => $day]);
            self::assertResponseRedirects($manage);
            self::assertStringContainsString($error, $this->client->followRedirect()->filter('body')->text());
        }

        $this->client->submit($form->form());
        self::assertResponseRedirects($this->base);
        $text = $this->client->followRedirect()->filter('body')->text();
        self::assertStringContainsString('Han pasado a Ana Alonso 1', $text);
        self::assertStringContainsString('Ya no está(n) en el curso: Ben Blanco', $text);
        $this->em->clear();
        self::assertSame('ana', $this->em->find(Indicator::class, $indicator->getId())?->getResponsibleTeacher()?->getUsername());
        self::assertFalse($this->em->find(AcademicYear::class, $this->year->getId())?->getTeachers()->contains($this->teacherByUsername('ben')));
    }

    public function testWhoeverKeepsAResponsibilityStaysInTheYear(): void
    {
        $this->persist((new Indicator($this->centre, 'Satisfacción', new \DateTimeImmutable()))->assignTo($this->ana, null));
        $this->startReplacementByPost();
        $this->client->request('GET', $this->base);
        $this->client->request('POST', $this->base . '/' . $this->id($this->ana) . '/terminar-sustitucion', [
            '_token' => $this->csrfToken('end_replacement_' . $this->id($this->ana)),
            'leave'  => [$this->id($this->ben)],
        ]);

        self::assertStringContainsString('Siguen en el curso porque conservan responsabilidades vigentes: Ben Blanco', $this->client->followRedirect()->filter('body')->text());
    }

    public function testTheManagePageCorrectsTheDate(): void
    {
        $this->startReplacementByPost();
        $url = $this->base . '/' . $this->id($this->ana) . '/sustitucion';
        $this->client->request('GET', $url);
        $token = $this->csrfToken('change_replacement_' . $this->id($this->ana));

        $this->client->request('POST', $url, ['_token' => $token, 'starts_on' => '2026-01-10']);
        self::assertResponseRedirects($url);
        self::assertStringContainsString('desde el 10/01/2026', $this->client->followRedirect()->filter('body')->text());

        $this->client->request('POST', $url, ['_token' => $token, 'starts_on' => '2999-01-01']);
        self::assertSelectorTextContains('#replacement-starts-on-error', 'La sustitución no puede empezar en una fecha futura.');
        $this->client->request('POST', $url, ['_token' => $token, 'starts_on' => 'ayer']);
        self::assertSelectorTextContains('#replacement-starts-on-error', 'Escribe una fecha válida.');
        $this->client->request('POST', $url, ['_token' => 'malo', 'starts_on' => '2026-01-11']);
        self::assertResponseStatusCodeSame(403);

        $this->em->clear();
        self::assertSame('2026-01-10', $this->em->getRepository(TeacherSubstitution::class)->findOneBy([])?->getStartsOn()->format('Y-m-d'));
    }

    public function testTheManagePageOfSomeoneNobodyReplacesGoesBackToTheList(): void
    {
        $this->client->request('GET', $this->base . '/' . $this->id($this->ana) . '/sustitucion');

        self::assertResponseRedirects($this->base);
        self::assertStringContainsString('no le sustituye nadie', $this->client->followRedirect()->filter('body')->text());
    }

    public function testDeletingTheReplacedAccountTakesAwayWhatWasCopied(): void
    {
        // A profile assignment refuses the deletion of its teacher: only with list items.
        foreach ($this->head->getAssignments() as $assignment) {
            $this->head->removeAssignment($assignment);
        }
        $platform = (new Teacher(new PersonName('Admin', 'Global')))->setUsername('global')->setAdmin(true);
        $this->persist($platform);
        $this->startReplacementByPost();

        $this->loginAs($platform, $this->centre);
        $this->client->request('GET', '/admin/docentes');
        $this->client->request('POST', '/admin/docentes/' . $this->id($this->ana) . '/eliminar', [
            '_token' => $this->csrfToken('delete_teacher_' . $this->id($this->ana)),
        ]);

        $this->em->clear();
        self::assertNull($this->em->find(Teacher::class, $this->ana->getId()));
        self::assertFalse($this->hasInherited('ben'));
    }

    public function testNothingIsChangedWhileViewingAPastYear(): void
    {
        $past = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($this->centre);
        $this->persist($past);
        $this->viewPastYear($past);

        $this->client->request('POST', $this->base . '/' . $this->id($this->ben) . '/sustituir', [
            '_token'   => 'x',
            'replaces' => $this->id($this->ana),
        ]);

        self::assertResponseStatusCodeSame(403);
    }

    private function upload(string $csv): Crawler
    {
        $crawler = $this->client->request('GET', $this->base . '/importar');
        $token   = $crawler->filter('[name="_token"]')->first()->attr('value');

        $tmp = tempnam(sys_get_temp_dir(), 'atica_rep_');
        file_put_contents($tmp, $csv);
        $result = $this->client->request('POST', $this->base . '/importar', ['_token' => $token], ['csv' => new UploadedFile($tmp, 'docentes.csv', 'text/csv', null, true)]);
        @unlink($tmp);

        return $result;
    }

    protected function tearDown(): void
    {
        foreach (glob(self::getContainer()->get(PendingImportStore::class)->directory() . '/teachers-*') ?: [] as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }
}
