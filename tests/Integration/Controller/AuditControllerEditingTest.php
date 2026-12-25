<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\Audit;
use App\Entity\AuditChecklistTemplate;
use App\Entity\AuditStatus;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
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
