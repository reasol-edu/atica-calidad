<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Measurement;
use App\Entity\MeasurementCalendar;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** The corners of the indicator screens: the calendar editor, using and copying calendars, reviewing an off-target value, the board filter. */
final class IndicatorCalendarsTest extends ControllerTestCase
{
    use ClockSensitiveTrait;

    private EducationalCentre $centre;
    private AcademicYear $year;
    private Teacher $manager;
    private Teacher $responsible;
    private Teacher $auditor;
    private Teacher $stranger;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-12-28 10:00:00');

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->manager     = $this->teacher('calidad', 'Laura');
        $this->responsible = $this->teacher('jefa', 'Ana');
        $this->auditor     = $this->teacher('auditora', 'Irene');
        $this->stranger    = $this->teacher('otro', 'Olga');
        $this->centre->addQualityManager($this->manager);
        $this->centre->addInternalAuditor($this->auditor);
        $this->persist($this->centre, $this->year, $this->manager, $this->responsible, $this->auditor, $this->stranger);
    }

    private function teacher(string $username, string $first): Teacher
    {
        $teacher = (new Teacher(new PersonName($first, ucfirst($username))))->setUsername($username);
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

    private function idFrom(string $pattern): string
    {
        preg_match($pattern, (string) $this->client->getResponse()->headers->get('Location'), $m);
        self::assertNotEmpty($m[1] ?? null, (string) $this->client->getResponse()->headers->get('Location'));

        return $m[1];
    }

    /** The manager creates "Evaluaciones" from its template and an indicator on it for Ana; returns [indicator id, 1st period id, calendar id]. */
    private function setUpIndicator(): array
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/mejora/indicadores/calendarios');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/mejora/indicadores/calendarios', [
            '_token'   => $this->csrfToken('quality_calendar_new'),
            'name'     => 'Evaluaciones',
            'template' => 'evaluations',
        ]);
        $calendarId = $this->idFrom('#/calendarios/([0-9a-f-]{36})#');

        $this->client->request('GET', '/mejora/indicadores/nuevo');
        $this->client->request('POST', '/mejora/indicadores/nuevo', [
            '_token'         => $this->csrfToken('quality_indicator'),
            'name'           => 'Alumnado que promociona',
            'description'    => 'Promocionan / matriculados × 100',
            'section'        => '',
            'unit'           => '%',
            'direction'      => 'higher',
            'responsible'    => 't:' . $this->responsible->getId()->toRfc4122(),
            'calendar'       => $calendarId,
            'target'         => '85',
            'alertThreshold' => '80,5',
        ]);
        $indicatorId = $this->idFrom('#/mejora/indicadores/([0-9a-f-]{36})#');

        $this->em->clear();
        $calendar = $this->em->find(MeasurementCalendar::class, $calendarId);
        self::assertNotNull($calendar);

        return [$indicatorId, ($calendar->getPeriods()->first() ?: throw new \LogicException())->getId()->toRfc4122(), $calendarId];
    }

    public function testTheCalendarEditorValidatesAndSaves(): void
    {
        [, , $calendarId] = $this->setUpIndicator();
        $this->client->request('GET', '/mejora/indicadores/calendarios/' . $calendarId);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $url = '/mejora/indicadores/calendarios/' . $calendarId;

        $bad = [
            'no name, nothing to keep' => [['name' => '', 'periods' => [['id' => '', 'name' => 'A', 'start' => '2026-09-01', 'end' => '2026-12-22']]], 'Pon un nombre.'],
            'row without a name'       => [['name' => 'X', 'periods' => [['id' => '', 'name' => '', 'start' => '2026-09-01', 'end' => '2026-12-22']]], 'Cada periodo necesita'],
            'inverted dates'           => [['name' => 'X', 'periods' => [['id' => '', 'name' => 'A', 'start' => '2026-12-22', 'end' => '2026-09-01']]], 'Cada periodo necesita'],
            'not a date'               => [['name' => 'X', 'periods' => [['id' => '', 'name' => 'A', 'start' => 'ayer', 'end' => '2026-09-01']]], 'Cada periodo necesita'],
            'only blank or removed'    => [['name' => 'X', 'periods' => [['id' => '', 'name' => '', 'start' => '', 'end' => ''], ['id' => '', 'name' => 'B', 'start' => '2026-09-01', 'end' => '2026-10-01', 'remove' => '1'], 'basura']], 'Añade al menos un periodo.'],
        ];
        foreach ($bad as $case => [$data, $message]) {
            $this->client->request('POST', $url, ['_token' => $this->csrfToken('quality_calendar_' . $calendarId)] + $data);
            self::assertSame(422, $this->client->getResponse()->getStatusCode(), $case);
            self::assertStringContainsString($message, (string) $this->client->getResponse()->getContent(), $case);
        }
        $this->em->clear();
        self::assertSame('Evaluaciones', $this->em->find(MeasurementCalendar::class, $calendarId)?->getName());

        // A valid one: the first period is kept (and renamed), the second is new, a foreign id is not trusted.
        $first = $this->em->find(MeasurementCalendar::class, $calendarId)?->getPeriods()->first();
        self::assertNotFalse($first);
        $this->client->request('POST', $url, ['_token' => $this->csrfToken('quality_calendar_' . $calendarId), 'name' => 'Trimestres', 'periods' => [
            ['id' => $first->getId()->toRfc4122(), 'name' => 'Primero', 'start' => '2026-09-10', 'end' => '2026-12-22'],
            ['id' => '00000000-0000-4000-8000-000000000000', 'name' => 'Segundo', 'start' => '2027-01-08', 'end' => '2027-03-20'],
        ]]);
        self::assertSame($url, $this->client->getResponse()->headers->get('Location'));
        $this->em->clear();
        $calendar = $this->em->find(MeasurementCalendar::class, $calendarId);
        self::assertSame('Trimestres', $calendar?->getName());
        self::assertSame(['Primero', 'Segundo'], array_map(static fn ($p): string => $p->getName(), $calendar?->getPeriods()->toArray() ?? []));
    }

    public function testACalendarInUseCannotBeDeletedButAFreeOneCan(): void
    {
        [, , $calendarId] = $this->setUpIndicator();
        $this->client->request('GET', '/mejora/indicadores/calendarios/' . $calendarId);
        $this->client->request('POST', '/mejora/indicadores/calendarios/' . $calendarId . '/eliminar', ['_token' => $this->csrfToken('quality_calendar_' . $calendarId)]);
        self::assertSame('/mejora/indicadores/calendarios/' . $calendarId, $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertStringContainsString('Lo usa algún indicador', (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        self::assertNotNull($this->em->find(MeasurementCalendar::class, $calendarId));

        // An empty calendar nobody uses: created from the screen, then deleted.
        $this->client->request('GET', '/mejora/indicadores/calendarios');
        $this->client->request('POST', '/mejora/indicadores/calendarios', ['_token' => $this->csrfToken('quality_calendar_new'), 'name' => 'Vacío', 'template' => 'empty']);
        $freeId = $this->idFrom('#/calendarios/([0-9a-f-]{36})#');
        $this->client->request('GET', '/mejora/indicadores/calendarios/' . $freeId);
        $this->client->request('POST', '/mejora/indicadores/calendarios/' . $freeId . '/eliminar', ['_token' => 'malo']);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', '/mejora/indicadores/calendarios/' . $freeId . '/eliminar', ['_token' => $this->csrfToken('quality_calendar_' . $freeId)]);
        self::assertSame('/mejora/indicadores/calendarios', $this->client->getResponse()->headers->get('Location'));
        $this->em->clear();
        self::assertNull($this->em->find(MeasurementCalendar::class, $freeId));
    }

    public function testTheNewCalendarFormRefusesWhatItMust(): void
    {
        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/mejora/indicadores/calendarios');
        $this->client->request('POST', '/mejora/indicadores/calendarios', ['_token' => $this->csrfToken('quality_calendar_new'), 'name' => ' ', 'template' => 'inventada']);
        $page = (string) $this->client->getResponse()->getContent();
        self::assertSame(422, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Pon un nombre.', $page);
        self::assertStringContainsString('Elige con qué empezar.', $page);
    }

    public function testCalendarsAreCopiedFromThePreviousYear(): void
    {
        $this->setUpIndicator();
        $this->client->request('POST', '/mejora/indicadores/calendarios/copiar', ['_token' => $this->csrfToken('quality_calendars_copy')]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'No previous year.');

        // The centre moves on to the next year (re-reading what the screens left detached).
        $centre  = $this->em->find(EducationalCentre::class, $this->centre->getId());
        $manager = $this->em->find(Teacher::class, $this->manager->getId());
        self::assertNotNull($centre);
        self::assertNotNull($manager);
        $next = (new AcademicYear())->setName('2027-2028')->setEducationalCentre($centre);
        $manager->addAcademicYear($next);
        $this->persist($next);
        $centre->setActiveAcademicYear($next);
        $this->persist($centre, $manager);

        $this->client->request('GET', '/mejora/indicadores/calendarios');
        $this->client->request('POST', '/mejora/indicadores/calendarios/copiar', ['_token' => $this->csrfToken('quality_calendars_copy')]);
        self::assertSame('/mejora/indicadores/calendarios', $this->client->getResponse()->headers->get('Location'));
        $this->client->followRedirect();
        self::assertStringContainsString('Copiado de 2026-2027: 1 calendarios y 1 metas.', (string) $this->client->getResponse()->getContent());
        self::assertCount(2, $this->em->getRepository(MeasurementCalendar::class)->findAll());
    }

    public function testAnOffTargetValueIsDismissedWithAReasonAndTheBoardFiltersByState(): void
    {
        [$indicatorId, $periodId] = $this->setUpIndicator();
        $this->loginAs($this->responsible, $this->centre);
        $this->client->request('GET', '/mejora/indicadores/' . $indicatorId);
        $this->client->request('POST', '/mejora/indicadores/' . $indicatorId . '/periodos/' . $periodId, ['_token' => $this->csrfToken('quality_measurement_' . $indicatorId), 'value' => '70']);
        // A value that isn't a number is refused with a message, nothing recorded twice.
        $this->client->request('POST', '/mejora/indicadores/' . $indicatorId . '/periodos/' . $periodId, ['_token' => $this->csrfToken('quality_measurement_' . $indicatorId), 'value' => 'mucho']);
        $this->client->followRedirect();
        self::assertStringContainsString('número', (string) $this->client->getResponse()->getContent());
        // And a period of another calendar doesn't exist.
        $this->client->request('POST', '/mejora/indicadores/' . $indicatorId . '/periodos/00000000-0000-4000-8000-000000000000', ['_token' => $this->csrfToken('quality_measurement_' . $indicatorId), 'value' => '90']);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        $measurement = $this->em->getRepository(Measurement::class)->findOneBy([]);
        self::assertNotNull($measurement);
        $mid = $measurement->getId()->toRfc4122();

        $this->loginAs($this->manager, $this->centre);
        $this->client->request('GET', '/mejora/indicadores/' . $indicatorId);
        $review = $this->csrfToken('quality_review_' . $mid);
        $this->client->request('POST', '/mejora/indicadores/mediciones/' . $mid . '/descartar', ['_token' => $review, 'note' => '  ']);
        $this->client->followRedirect();
        self::assertStringContainsString('Explica por qué no requiere actuación.', (string) $this->client->getResponse()->getContent());
        self::assertFalse($this->em->find(Measurement::class, $mid)?->isReviewed());

        // Not calculated from documents: it can't be "made manual".
        $this->client->request('POST', '/mejora/indicadores/mediciones/' . $mid . '/manual', ['_token' => $this->csrfToken('quality_review_' . $mid)]);
        self::assertSame(404, $this->client->getResponse()->getStatusCode());

        $this->client->request('GET', '/mejora/indicadores');
        $this->client->request('POST', '/mejora/indicadores/mediciones/' . $mid . '/descartar', ['_token' => $this->csrfToken('quality_review_' . $mid), 'note' => 'Cohorte atípica']);
        $this->client->followRedirect();
        self::assertStringContainsString('Cohorte atípica', (string) $this->client->getResponse()->getContent());

        // The board by state: the value is off target, so "on target" shows no row for it.
        $this->client->request('GET', '/mejora/indicadores?estado=off_target');
        self::assertStringContainsString('Alumnado que promociona', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/mejora/indicadores?estado=on_target');
        self::assertStringNotContainsString('Alumnado que promociona', (string) $this->client->getResponse()->getContent());
    }
}
