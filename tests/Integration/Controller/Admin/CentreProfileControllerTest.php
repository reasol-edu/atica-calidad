<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Tests\Integration\ControllerTestCase;

final class CentreProfileControllerTest extends ControllerTestCase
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
        $this->client->request('GET', "/centro/{$centreId}/perfiles");

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    /** «Quién hace qué»: the management team names the positions; the quality manager only sees who holds them. */
    public function testThePositionsAreOnTopOfWhoDoesWhatAndOnlyTheManagementTeamChangesThem(): void
    {
        $centre  = $this->centre();
        $year    = (new \App\Entity\AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $head    = $this->teacher('direccion');
        $quality = $this->teacher('calidad');
        $centre->addAdmin($head)->addQualityManager($quality);
        $this->persist($centre, $year, $head, $quality);
        $centreId = $centre->getId()->toRfc4122();
        $url      = "/centro/{$centreId}/responsabilidades/asignar-perfiles";

        $this->loginAs($head, $centre);
        $this->client->request('GET', "/centro/{$centreId}/perfiles");
        self::assertTrue($this->client->getResponse()->isRedirect($url), 'the old page, in saved links');
        $positions = $this->client->request('GET', $url)->filter('[data-testid="positions"]');
        self::assertCount(2, $positions->filter('select'));
        self::assertCount(1, $positions->filter('#centre-profile-quality-managers option[selected]'));

        $this->loginAs($quality, $centre);
        $positions = $this->client->request('GET', $url)->filter('[data-testid="positions"]');
        self::assertCount(0, $positions->filter('form'));
        self::assertStringContainsString('Solo el equipo directivo puede cambiar estos cargos.', $positions->text());
        self::assertStringContainsString('calidad, Nombre', $positions->text());
        $this->client->request('POST', "/centro/{$centreId}/perfiles", ['quality_managers' => []]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testSavingReplacesQualityManagersAndInternalAuditors(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $qmCandidate  = $this->teacher('futuro_calidad');
        $auditorCandidate = $this->teacher('futuro_auditor');
        $year = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $year->addTeacher($qmCandidate)->addTeacher($auditorCandidate);
        $this->persist($centre, $admin, $qmCandidate, $auditorCandidate, $year);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/responsabilidades/asignar-perfiles");
        $this->client->request('POST', "/centro/{$centreId}/perfiles", [
            '_token'            => $this->csrfToken('edit_centre_profiles_' . $centreId),
            'quality_managers'  => [$qmCandidate->getId()->toRfc4122()],
            'internal_auditors' => [$auditorCandidate->getId()->toRfc4122()],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/responsabilidades/asignar-perfiles"));

        $this->em->clear();
        /** @var EducationalCentreRepository $centres */
        $centres  = self::getContainer()->get(EducationalCentreRepository::class);
        $reloaded = $centres->findById($centreId);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->getQualityManagers());
        self::assertCount(1, $reloaded->getInternalAuditors());
    }

    /** The picker only offers the centre's teachers, but the ids come from the browser: one of another centre is ignored. */
    public function testTeacherOfAnotherCentreIsIgnored(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $other     = $this->centre()->setCode('87654321');
        $otherYear = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($other);
        $outsider  = $this->teacher('de_otro_centro');
        $otherYear->addTeacher($outsider);
        // Someone who already held the role keeps it, even if they no longer appear in any year of the centre.
        $formerQm = $this->teacher('ya_calidad');
        $centre->getQualityManagers()->add($formerQm);
        $this->persist($centre, $admin, $other, $otherYear, $outsider, $formerQm);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/responsabilidades/asignar-perfiles");
        $this->client->request('POST', "/centro/{$centreId}/perfiles", [
            '_token'            => $this->csrfToken('edit_centre_profiles_' . $centreId),
            'quality_managers'  => [$outsider->getId()->toRfc4122(), $formerQm->getId()->toRfc4122(), 'no-es-un-uuid'],
            'internal_auditors' => [$outsider->getId()->toRfc4122()],
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/responsabilidades/asignar-perfiles"));

        $this->em->clear();
        /** @var EducationalCentreRepository $centres */
        $centres  = self::getContainer()->get(EducationalCentreRepository::class);
        $reloaded = $centres->findById($centreId);
        self::assertNotNull($reloaded);
        self::assertSame(['ya_calidad'], array_map(static fn (Teacher $t): string => $t->getUsername(), $reloaded->getQualityManagers()->toArray()));
        self::assertCount(0, $reloaded->getInternalAuditors());
    }

    public function testSavingWithNoSelectionsClearsBothLists(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $existingQm = $this->teacher('ya_calidad');
        $centre->getQualityManagers()->add($existingQm);
        $this->persist($centre, $admin, $existingQm);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/responsabilidades/asignar-perfiles");
        $this->client->request('POST', "/centro/{$centreId}/perfiles", [
            '_token' => $this->csrfToken('edit_centre_profiles_' . $centreId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/centro/{$centreId}/responsabilidades/asignar-perfiles"));

        $this->em->clear();
        /** @var EducationalCentreRepository $centres */
        $centres  = self::getContainer()->get(EducationalCentreRepository::class);
        $reloaded = $centres->findById($centreId);
        self::assertNotNull($reloaded);
        self::assertCount(0, $reloaded->getQualityManagers());
    }

    public function testSaveRejectedWithInvalidCsrfToken(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('POST', "/centro/{$centreId}/perfiles", [
            '_token' => 'invalido',
        ]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }
}
