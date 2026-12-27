<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AcademicYear;
use App\Entity\Audit;
use App\Entity\AuditItem;
use App\Entity\AuditProgram;
use App\Entity\DocumentFile;
use App\Entity\EducationalCentre;
use App\Entity\ImprovementAction;
use App\Entity\ImprovementActionType;
use App\Entity\Indicator;
use App\Entity\IndicatorTarget;
use App\Entity\ManagementReview;
use App\Entity\Measurement;
use App\Entity\MeasurementCalendar;
use App\Entity\NonWorkingDay;
use App\Entity\PersonName;
use App\Entity\QualityAttachment;
use App\Entity\SchoolEvent;
use App\Entity\SchoolEventProfile;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Repository\AcademicYearRepository;
use App\Tests\Integration\ControllerTestCase;

final class AcademicYearControllerTest extends ControllerTestCase
{
    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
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

    public function testIndexDeniedWithoutSectionPermission(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testAddCreatesANewYear(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");
        $this->client->request('POST', "/centro/{$centreId}/cursos/nuevo", [
            '_token' => $this->csrfToken('add_year_' . $centreId),
            'name'   => '2026-2027',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years    = self::getContainer()->get(AcademicYearRepository::class);
        $reloaded = self::getContainer()->get(\App\Repository\EducationalCentreRepository::class)->findById($centreId);
        self::assertNotNull($reloaded);
        $names = array_map(static fn (AcademicYear $y): string => $y->getName(), $years->findByCentreOrderedByName($reloaded));
        self::assertContains('2026-2027', $names);
    }

    public function testAddRejectsAnEmptyName(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");
        $this->client->request('POST', "/centro/{$centreId}/cursos/nuevo", [
            '_token' => $this->csrfToken('add_year_' . $centreId),
            'name'   => '   ',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years    = self::getContainer()->get(AcademicYearRepository::class);
        $reloaded = self::getContainer()->get(\App\Repository\EducationalCentreRepository::class)->findById($centreId);
        self::assertNotNull($reloaded);
        self::assertCount(0, $years->findByCentreOrderedByName($reloaded));
    }

    public function testEditRenamesTheYear(): void
    {
        $centre = $this->centre();
        $year   = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $year, $admin);
        $centreId = $centre->getId()->toRfc4122();
        $yearId   = $year->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos/{$yearId}/editar");
        $this->client->request('POST', "/centro/{$centreId}/cursos/{$yearId}/editar", [
            '_token' => $this->csrfToken('edit_year_' . $yearId),
            'name'   => '2025-2026 (renombrado)',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years    = self::getContainer()->get(AcademicYearRepository::class);
        $reloaded = $years->findById($yearId);
        self::assertNotNull($reloaded);
        self::assertSame('2025-2026 (renombrado)', $reloaded->getName());
    }

    public function testDeleteRemovesANonActiveYear(): void
    {
        $centre     = $this->centre();
        $activeYear = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $pastYear   = (new AcademicYear())->setName('2024-2025')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($activeYear);
        $admin = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $activeYear, $pastYear, $admin);
        $centreId   = $centre->getId()->toRfc4122();
        $pastYearId = $pastYear->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");
        $form = $this->client->getCrawler()->filter("form[action$=\"/{$pastYearId}/eliminar\"]");
        self::assertSame('¿Eliminar el curso «2024-2025»? No tiene datos asociados.', $form->attr('data-confirm'));
        $this->client->submit($form->form());

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years = self::getContainer()->get(AcademicYearRepository::class);
        self::assertNull($years->findById($pastYearId));
    }

    /** Two years, the past one with something of every kind that goes with it; the active one with an audit that must not be counted. */
    private function pastYearWithEverything(): AcademicYear
    {
        $now    = new \DateTimeImmutable('2025-01-15');
        $centre = $this->centre();
        $active = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $past   = (new AcademicYear())->setName('2024-2025')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($active);
        $admin = $this->teacher('director');
        $other = $this->teacher('otra');
        $centre->getAdmins()->add($admin);
        $past->addTeacher($admin)->addTeacher($other);
        $this->persist($centre, $active, $past, $admin, $other);

        $substitution = new TeacherSubstitution($past, $other, $admin, $now);
        $substitution->end($now);
        $program  = new AuditProgram($centre, $past);
        $audit    = new Audit($program, 'AI-1', 'Una', $now, $now);
        $item     = new AuditItem($audit, 0, null, '¿Se cumple?', null);
        $file     = new DocumentFile(hash('sha256', 'acta'), 'acta', 'text/plain', 'acta.txt', 4);
        $calendar = new MeasurementCalendar($centre, $past, 'Trimestral');
        $period   = $calendar->addPeriod('Primero', $now, $now);
        $indicator = new Indicator($centre, 'Satisfacción', $now);
        $this->persist(
            $substitution,
            $program,
            $audit,
            new Audit($program, 'AI-2', 'Otra', $now, $now),
            $item,
            $file,
            QualityAttachment::forAuditItem($item, $file, 'acta.txt', null, $now),
            new ManagementReview($centre, $past, 'Revisión', $now, $now, $now, null, $now),
            $calendar,
            $indicator,
            new IndicatorTarget($indicator, $past),
            new Measurement($indicator, $period, 7.5, null, null, $now),
            (new ImprovementAction($centre, null, ImprovementActionType::Improvement, 'Mejorar', null, $now))->setAcademicYear($past),
        );
        // The event restricted to a profile: that row hangs from the event.
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Tutoría');
        $event   = (new SchoolEvent())->setAcademicYear($past)->setName('Claustro')->setDate($now)->setStartTime($now)->setEndTime($now);
        $this->persist(
            $profile,
            $event,
            new SchoolEventProfile($event, $profile, null),
            (new NonWorkingDay())->setDate($now)->setAcademicYear($past),
            (new NonWorkingDay())->setDate($now)->setAcademicYear($active),
        );
        $activeProgram = new AuditProgram($centre, $active);
        $this->persist($activeProgram, new Audit($activeProgram, 'AI-3', 'Del activo', $now, $now));
        $this->loginAs($admin, $centre);

        return $past;
    }

    private const array LOSSES = [
        '1 día no lectivo',
        '1 evento del calendario',
        'La pertenencia de 2 docentes al curso (sus cuentas se conservan)',
        'El registro de 1 sustitución entre docentes',
        '2 auditorías internas, con sus listas de comprobación e informes',
        '1 evidencia adjunta a las auditorías',
        '1 revisión por la dirección',
        'La meta de 1 indicador',
        '1 calendario de medición',
        '1 medición registrada de los indicadores',
        '1 acción del plan de mejora, que se conserva pero deja de aparecer en el plan',
    ];

    public function testDeleteAsksSayingEverythingThatWouldBeLost(): void
    {
        $past = $this->pastYearWithEverything();
        $url  = '/centro/' . $past->getEducationalCentre()->getId()->toRfc4122() . '/cursos';
        $form = $this->client->request('GET', $url)->filter('form[action$="/' . $past->getId()->toRfc4122() . '/eliminar"]');

        self::assertSame(
            "¿Eliminar el curso «2024-2025»? Esto es lo que se perdería:\n• " . implode("\n• ", self::LOSSES) . "\nEsta acción no se puede deshacer.",
            $form->attr('data-confirm'),
        );

        $this->client->submit($form->form());
        self::assertStringContainsString('Curso académico eliminado', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertNull($this->em->find(AcademicYear::class, $past->getId()));
        // What the dialog said: gone, except the action. What the active year has stays.
        self::assertSame(1, $this->em->getRepository(NonWorkingDay::class)->count());
        self::assertSame(0, $this->em->getRepository(SchoolEvent::class)->count());
        self::assertSame(0, $this->em->getRepository(Measurement::class)->count());
        self::assertSame(1, $this->em->getRepository(Audit::class)->count());
        self::assertSame(1, $this->em->getRepository(ImprovementAction::class)->count(['academicYear' => null]));
    }

    public function testDeleteAsksAgainWhenWhatWouldBeLostHasChanged(): void
    {
        $past = $this->pastYearWithEverything();
        $url  = '/centro/' . $past->getEducationalCentre()->getId()->toRfc4122() . '/cursos';
        $form = $this->client->request('GET', $url)->filter('form[action$="/' . $past->getId()->toRfc4122() . '/eliminar"]')->form();

        $now = new \DateTimeImmutable('2025-02-01');
        $this->em->clear();
        $year = $this->em->find(AcademicYear::class, $past->getId());
        self::assertNotNull($year);
        $this->persist(new ManagementReview($year->getEducationalCentre(), $year, 'Segunda', $now, $now, $now, null, $now));

        $this->client->submit($form);
        self::assertStringContainsString('No se ha eliminado «2024-2025»', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertNotNull($this->em->find(AcademicYear::class, $past->getId()));
    }

    /** Without what the dialog sends (a request made by hand), nobody has been told what would be lost. */
    public function testDeleteWithoutHavingBeenToldWhatIsLostIsRefused(): void
    {
        $past   = $this->pastYearWithEverything();
        $yearId = $past->getId()->toRfc4122();
        $url    = '/centro/' . $past->getEducationalCentre()->getId()->toRfc4122() . '/cursos';
        $this->client->request('GET', $url);
        $this->client->request('POST', "{$url}/{$yearId}/eliminar", ['_token' => $this->csrfToken('delete_year_' . $yearId)]);

        self::assertStringContainsString('No se ha eliminado «2024-2025»', $this->client->followRedirect()->filter('body')->text());
        $this->em->clear();
        self::assertNotNull($this->em->find(AcademicYear::class, $past->getId()));
        self::assertSame(2, $this->em->getRepository(NonWorkingDay::class)->count());
    }

    /** A new entity hanging from the year would be deleted, or would hold it, without being said. */
    public function testEveryEntityThatReferencesAYearIsCounted(): void
    {
        $referencing = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            foreach ($metadata->getAssociationNames() as $association) {
                if ($metadata->getAssociationTargetClass($association) === AcademicYear::class) {
                    $referencing[] = $metadata->getReflectionClass()->getShortName();
                }
            }
        }
        sort($referencing);

        self::assertSame([
            'ActivityLog', // kept, without its year
            'AuditProgram',
            'EducationalCentre', // the active year, which cannot be deleted
            'ImprovementAction',
            'IndicatorTarget',
            'ManagementReview',
            'MeasurementCalendar',
            'NonWorkingDay',
            'SchoolEvent',
            'Teacher',
            'TeacherSubstitution',
        ], $referencing, 'Add the new one to AcademicYearRepository::countContentsByCentre() and to years.losses.* in admin.es.yaml.');
    }

    public function testDeleteBlockedForTheActiveYear(): void
    {
        $centre     = $this->centre();
        $activeYear = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($activeYear);
        $admin = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $activeYear, $admin);
        $centreId = $centre->getId()->toRfc4122();
        $yearId   = $activeYear->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");
        $this->client->request('POST', "/centro/{$centreId}/cursos/{$yearId}/eliminar", [
            '_token' => $this->csrfToken('delete_year_' . $yearId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var AcademicYearRepository $years */
        $years = self::getContainer()->get(AcademicYearRepository::class);
        self::assertNotNull($years->findById($yearId), 'the active year must never be deletable');
    }

    public function testActivateChangesTheCentresActiveYear(): void
    {
        $centre     = $this->centre();
        $activeYear = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $otherYear  = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($activeYear);
        $admin = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $activeYear, $otherYear, $admin);
        $centreId    = $centre->getId()->toRfc4122();
        $otherYearId = $otherYear->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/cursos");
        $this->client->request('POST', "/centro/{$centreId}/cursos/{$otherYearId}/activar", [
            '_token' => $this->csrfToken('activate_year_' . $otherYearId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/cursos"));

        $this->em->clear();
        /** @var \App\Repository\EducationalCentreRepository $centres */
        $centres  = self::getContainer()->get(\App\Repository\EducationalCentreRepository::class);
        $reloaded = $centres->findByIdWithActiveYear($centreId);
        self::assertNotNull($reloaded);
        $reloadedActive = $reloaded->getActiveAcademicYear();
        self::assertNotNull($reloadedActive);
        self::assertSame($otherYearId, $reloadedActive->getId()->toRfc4122());
    }
}
