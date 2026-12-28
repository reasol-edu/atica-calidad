<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\Audit;
use App\Entity\AuditChecklistTemplate;
use App\Entity\AuditStatus;
use App\Entity\CentreSettingValue;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Service\ActivityDeadlineChecker;
use App\Tests\Integration\ControllerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/** The corners of the audit screens: editing and deleting, validation, blocked transitions, copying the programme. */
final class AuditControllerEditingTest extends ControllerTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;

    private EducationalCentre $centre;
    private AcademicYear $year;
    private Teacher $manager;
    private Teacher $director;
    private Teacher $auditor;
    private Teacher $auditee;
    private Teacher $stranger;
    private DocumentSection $section;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-10-05 10:00:00');

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->manager  = $this->teacher('calidad', 'Laura');
        $this->director = $this->teacher('director', 'Javier');
        $this->auditor  = $this->teacher('auditora', 'Irene');
        $this->auditee  = $this->teacher('jefa', 'Paula');
        $this->stranger = $this->teacher('otro', 'Olga');
        $this->centre->addQualityManager($this->manager);
        $this->centre->addAdmin($this->director);
        $this->centre->addInternalAuditor($this->auditor);

        $this->section = (new DocumentSection())->setName('8.1 Planificación')->setEducationalCentre($this->centre)->setPosition(0);
        $folder        = (new Folder())->setName('Programaciones')->setDocumentSection($this->section)->setPosition(0);
        $profile       = (new SpecificProfile())->setName('Jefatura')->setEducationalCentre($this->centre)->setPosition(0);
        $profile->addAssignment($this->auditee);
        $folder->addResponsibleProfile($profile);
        $template = (new AuditChecklistTemplate($this->centre, '8.1 Planificación', '8.1'))->setItems([
            ['clause' => '8.1', 'question' => '¿Se planifica el curso?', 'guidance' => null],
            ['clause' => '8.1', 'question' => '¿Se entregan las programaciones en plazo?', 'guidance' => 'Ver la actividad'],
        ]);

        $this->persist($this->centre, $this->year, $this->manager, $this->director, $this->auditor, $this->auditee, $this->stranger, $this->section, $folder, $profile, $template);
    }

    private function teacher(string $username, string $first): Teacher
    {
        $teacher = (new Teacher(new PersonName($first, ucfirst($username))))->setUsername($username)->setEmail($username . '@example.com');
        $teacher->addAcademicYear($this->year);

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

    private function audit(string $id): Audit
    {
        $this->em->clear();
        $audit = $this->em->find(Audit::class, $id);
        self::assertNotNull($audit);

        return $audit;
    }

    /** The manager plans the audit (with the auditee on the team, to see the warning); returns its id. */
    private function plan(bool $withAuditeeOnTeam = false): string
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/mejora/auditorias/nueva');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/mejora/auditorias/nueva', [
            '_token'       => $this->csrfToken('quality_audit_form'),
            'title'        => 'Planificación y control operacional',
            'objective'    => 'Ver plazos',
            'scope'        => [$this->section->getId()->toRfc4122()],
            'plannedMonth' => '2026-10',
            'lead'         => $this->auditor->getId()->toRfc4122(),
            'auditors'     => $withAuditeeOnTeam ? [$this->auditee->getId()->toRfc4122()] : [],
        ]);
        preg_match('#/mejora/auditorias/([0-9a-f-]{36})#', (string) $this->client->getResponse()->headers->get('Location'), $m);
        self::assertNotEmpty($m[1] ?? null);

        return $m[1];
    }

    public function testAPlannedAuditCanBeEditedAndDeleted(): void
    {
        $id = $this->plan();
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/editar');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // Nothing valid: every message shows and nothing is saved.
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/editar', [
            '_token' => $this->csrfToken('quality_audit_form'), 'title' => '  ', 'scope' => ['no-existe'], 'plannedMonth' => '1999-01', 'lead' => 'nadie',
        ]);
        $page = (string) $this->client->getResponse()->getContent();
        self::assertSame(422, $this->client->getResponse()->getStatusCode(), mb_substr(strip_tags($page), 0, 600));
        foreach (['Pon un título.', 'Elige al menos un proceso.', 'Elige el mes.'] as $message) {
            self::assertStringContainsString($message, $page);
        }
        self::assertSame('Planificación y control operacional', $this->audit($id)->getTitle());

        $this->client->request('POST', '/mejora/auditorias/' . $id . '/editar', [
            '_token' => $this->csrfToken('quality_audit_form'), 'title' => 'Nuevo título', 'scope' => [$this->section->getId()->toRfc4122()],
            'plannedMonth' => '2026-11', 'lead' => $this->auditor->getId()->toRfc4122(), 'auditors' => [],
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect('/mejora/auditorias/' . $id));
        self::assertSame('Nuevo título', $this->audit($id)->getTitle());
        self::assertSame('2026-11', $this->audit($id)->getPlannedMonth()->format('Y-m'));

        $this->client->request('POST', '/mejora/auditorias/' . $id . '/eliminar', ['_token' => 'malo']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/eliminar', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        self::assertTrue($this->client->getResponse()->isRedirect('/mejora/auditorias'));
        $this->em->clear();
        self::assertNull($this->em->find(Audit::class, $id));
    }

    public function testAnAuditInProgressCannotBeDeleted(): void
    {
        $id = $this->prepared();
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/empezar', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        self::assertSame(AuditStatus::InProgress, $this->audit($id)->getStatus());

        $this->loginAs($this->manager, $this->centre);
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/eliminar', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($this->audit($id));
    }

    public function testThePreparationRefusesABadDateAndAnEmptyQuestion(): void
    {
        $id = $this->plan();
        $this->loginAs($this->auditor, $this->centre);
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/preparar');
        $token = $this->csrfToken('quality_audit_' . $id);

        $this->client->request('POST', '/mejora/auditorias/' . $id . '/preparar', [
            '_token' => $token, 'date' => '2026-13-45', 'time' => '99:99', 'items' => [
                ['id' => '', 'clause' => '8.1', 'question' => '', 'guidance' => 'Algo'],
                ['id' => '', 'clause' => '', 'question' => '', 'guidance' => ''],
                ['id' => '', 'clause' => '8.2', 'question' => 'Quitada', 'guidance' => '', 'remove' => '1'],
                'no-es-una-fila',
            ],
        ]);
        $page = (string) $this->client->getResponse()->getContent();
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Fecha u hora no válidas.', $page);
        self::assertStringContainsString('Cada punto necesita decir qué se comprueba.', $page);
        self::assertCount(0, $this->audit($id)->getItems());
    }

    public function testStartingAndIssuingAreRefusedWhileTheyAreBlocked(): void
    {
        $id = $this->plan();
        $this->loginAs($this->auditor, $this->centre);
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/preparar');
        $token = $this->csrfToken('quality_audit_' . $id);
        // Prepared with a single point, but no date: it can't start.
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/preparar', [
            '_token' => $token, 'items' => [['id' => '', 'clause' => '8.1', 'question' => 'Un punto', 'guidance' => '']],
        ]);
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/empezar', ['_token' => $token]);
        self::assertTrue($this->client->getResponse()->isRedirect('/mejora/auditorias/' . $id));
        self::assertSame(AuditStatus::Preparation, $this->audit($id)->getStatus());

        // The report of one that has not started doesn't exist; and an unanswered one can't be issued.
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/informe.pdf');
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $id = $this->prepared();
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/empezar', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/emitir', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        self::assertTrue($this->client->getResponse()->isRedirect('/mejora/auditorias/' . $id . '/realizar'));
        self::assertSame(AuditStatus::InProgress, $this->audit($id)->getStatus());
    }

    public function testEvidenceNeedsAFileAndAcceptableOnes(): void
    {
        $id = $this->prepared();
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/empezar', ['_token' => $this->csrfToken('quality_audit_' . $id)]);
        $itemId = $this->audit($id)->getItems()->first()?->getId()->toRfc4122();
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/realizar');
        $this->client->request('POST', '/mejora/auditorias/puntos/' . $itemId . '/adjuntos', ['_token' => $this->csrfToken('quality_audit_item_' . $itemId)]);
        self::assertTrue($this->client->getResponse()->isRedirect());
        $this->client->followRedirect();
        self::assertStringContainsString('Elige', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $this->audit($id)->getItems()->first()?->getAttachments() ?? []);
    }

    public function testTheProgrammeIsCopiedFromThePreviousYear(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('POST', '/mejora/auditorias/copiar', ['_token' => $this->csrfToken('quality_audit_program')]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'No previous year to copy from.');

        $this->plan();
        // The manager and the centre are re-read: the screens have cleared the entity manager.
        $centre  = $this->em->find(EducationalCentre::class, $this->centre->getId());
        $manager = $this->em->find(Teacher::class, $this->manager->getId());
        self::assertNotNull($centre);
        self::assertNotNull($manager);
        $next = (new AcademicYear())->setName('2027-2028')->setEducationalCentre($centre);
        $manager->addAcademicYear($next);
        $this->persist($next);
        $centre->setActiveAcademicYear($next);
        $this->persist($centre, $manager);
        $this->client->request('GET', '/mejora/auditorias');
        $this->client->request('POST', '/mejora/auditorias/copiar', ['_token' => $this->csrfToken('quality_audit_program')]);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        self::assertSame('/mejora/auditorias', $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertStringContainsString('Copiada 1 auditoría de 2026-2027', (string) $this->client->getResponse()->getContent());
        self::assertCount(2, $this->em->getRepository(Audit::class)->findAll());
    }

    /**
     * The programme offers the twelve months from the one the centre's year starts in.
     *
     * @param array{string, string} $ends first and last month offered
     */
    #[DataProvider('courseStarts')]
    public function testTheMonthsStartWithTheYearOfTheCentre(?string $start, string $year, array $ends): void
    {
        $this->year->setName($year);
        $this->em->flush();
        $this->startOn($start);
        $this->loginAs($this->manager, $this->centre);

        $months = $this->client->request('GET', '/mejora/auditorias/nueva')->filter('#audit-month option')->extract(['value']);
        self::assertCount(13, $months, 'twelve and the empty one');
        self::assertSame($ends, [$months[1], $months[12]]);
        self::assertSame($months, array_values(array_unique($months)));
    }

    /** @return iterable<string, array{?string, string, array{string, string}}> */
    public static function courseStarts(): iterable
    {
        yield '15 September, by default'          => [null, '2026-2027', ['2026-09', '2027-08']];
        yield '15 September'                      => ['09-15', '2026-2027', ['2026-09', '2027-08']];
        yield '1 July'                            => ['07-01', '2026-2027', ['2026-07', '2027-06']];
        yield '1 January'                         => ['01-01', '2027', ['2027-01', '2027-12']];
        yield 'the last day of a month'           => ['08-31', '2026-2027', ['2026-08', '2027-07']];
        yield 'no year in the name: today\'s'     => ['07-01', 'Curso actual', ['2026-07', '2027-06']];
    }

    /** An audit planned for a month that is no longer offered keeps it: seen in the programme and in the form, and saved with it. */
    public function testAnAuditKeepsAMonthThatIsNoLongerOffered(): void
    {
        $id = $this->plan();
        $this->startOn('01-01');
        $audit = $this->audit($id);
        $audit->setPlannedMonth(new \DateTimeImmutable('2027-02-01'));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/mejora/auditorias');
        self::assertCount(2, $crawler->filter('main a[href$="' . $id . '"]'), 'in its month and in the list');
        $select = $this->client->request('GET', '/mejora/auditorias/' . $id . '/editar')->filter('#audit-month');
        self::assertSame(['2027-02'], $select->filter('option[selected]')->extract(['value']));
        self::assertSame(14, $select->filter('option')->count());
        self::assertCount(13, $this->client->request('GET', '/mejora/auditorias/nueva')->filter('#audit-month option'), 'only for that audit');

        $fields = ['title' => 'Otro título', 'scope' => [$this->section->getId()->toRfc4122()], 'lead' => $this->auditor->getId()->toRfc4122(), 'auditors' => []];
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/editar');
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/editar', ['_token' => $this->csrfToken('quality_audit_form'), 'plannedMonth' => '2027-02'] + $fields);
        self::assertSame(302, $this->client->getResponse()->getStatusCode());
        $saved = $this->audit($id);
        self::assertSame(['Otro título', '2027-02'], [$saved->getTitle(), $saved->getPlannedMonth()->format('Y-m')]);

        // Another one out of the list is still refused.
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/editar');
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/editar', ['_token' => $this->csrfToken('quality_audit_form'), 'plannedMonth' => '2027-03'] + $fields);
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
    }

    /** The day the year of the centre starts, as «MM-DD»; null leaves the default of the application. */
    private function startOn(?string $start): void
    {
        if ($start === null) {
            return;
        }
        $definition = (new SettingDefinition())->setKey(ActivityDeadlineChecker::START_DATE_SETTING)->setType(SettingType::DayMonth)->setDefaultValue('09-15')->setGlobalScope(true)->setCentreScope(true);
        $centre     = $this->em->find(EducationalCentre::class, $this->centre->getId());
        self::assertNotNull($centre);
        $this->persist($definition, (new CentreSettingValue())->setDefinition($definition)->setCentre($centre)->setValue($start));
    }

    /** An audit with one point and a date, in preparation; returns its id (logged in as the auditor). */
    private function prepared(): string
    {
        $id = $this->plan();
        $this->loginAs($this->auditor, $this->centre);
        $this->client->request('GET', '/mejora/auditorias/' . $id . '/preparar');
        $this->client->request('POST', '/mejora/auditorias/' . $id . '/preparar', [
            '_token' => $this->csrfToken('quality_audit_' . $id), 'date' => '2026-10-20', 'time' => '09:30',
            'items' => [['id' => '', 'clause' => '8.1', 'question' => 'Un punto', 'guidance' => '']],
        ]);

        return $id;
    }
}
