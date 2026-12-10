<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Admin;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Repository\TeacherRepository;
use App\Tests\Integration\ControllerTestCase;

final class TeacherControllerTest extends ControllerTestCase
{
    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    private function admin(string $username = 'admin'): Teacher
    {
        $teacher = $this->teacher($username);
        $teacher->setAdmin(true);

        return $teacher;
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

    public function testIndexDeniedToANonAdmin(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', '/admin/docentes');

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testNewCreatesALocalTeacher(): void
    {
        $admin = $this->admin();
        $this->persist($admin);

        $this->loginAs($admin);
        $this->client->request('GET', '/admin/docentes/nuevo');
        $this->client->request('POST', '/admin/docentes/nuevo', [
            '_token'      => $this->csrfToken('new_teacher'),
            'first_name'  => 'Nuevo',
            'last_name'   => 'Docente',
            'username'    => 'nuevo_docente',
            'email'       => '',
            'password'    => 'contraseña-larga-123',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect('/admin/docentes'));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        $created  = $teachers->findByUsername('nuevo_docente');
        self::assertNotNull($created);
        self::assertTrue($created->isActive());
        self::assertFalse($created->isAdmin());
    }

    public function testNewRejectsADuplicateUsername(): void
    {
        $existing = $this->teacher('ya_existe');
        $admin    = $this->admin();
        $this->persist($existing, $admin);

        $this->loginAs($admin);
        $this->client->request('GET', '/admin/docentes/nuevo');
        $this->client->request('POST', '/admin/docentes/nuevo', [
            '_token'      => $this->csrfToken('new_teacher'),
            'first_name'  => 'Nombre',
            'last_name'   => 'Apellido',
            'username'    => 'ya_existe',
            'email'       => '',
            'password'    => 'contraseña-larga-123',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    /** The same rule as the profile editor and the CSV import: an e-mail another account uses (whatever the case) is refused. */
    public function testNewRejectsAnEmailAnotherAccountUses(): void
    {
        $existing = $this->teacher('ya_existe')->setEmail('compartido@example.org');
        $admin    = $this->admin();
        $this->persist($existing, $admin);

        $this->loginAs($admin);
        $this->client->request('GET', '/admin/docentes/nuevo');
        $this->client->request('POST', '/admin/docentes/nuevo', [
            '_token'      => $this->csrfToken('new_teacher'),
            'first_name'  => 'Nombre',
            'last_name'   => 'Apellido',
            'username'    => 'nuevo',
            'email'       => 'Compartido@Example.org',
            'password'    => 'contraseña-larga-123',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Ese correo ya lo usa otra cuenta', (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertNull($teachers->findByUsername('nuevo'));
    }

    /** Two accounts that already share an e-mail (from before the check) can still be edited without changing it. */
    public function testEditKeepsAnUnchangedEmailEvenIfAnotherAccountSharesIt(): void
    {
        $other   = $this->teacher('otro')->setEmail('compartido@example.org');
        $teacher = $this->teacher('docente')->setEmail('compartido@example.org');
        $admin   = $this->admin()->setEmail('admin@example.org');
        $this->persist($other, $teacher, $admin);
        $teacherId = $teacher->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('GET', "/admin/docentes/{$teacherId}");
        $this->client->request('POST', "/admin/docentes/{$teacherId}", [
            '_token'      => $this->csrfToken('edit_teacher_' . $teacherId),
            'first_name'  => 'Actualizado',
            'last_name'   => 'Docente',
            'username'    => 'docente',
            'email'       => 'compartido@example.org',
            'password'    => '',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);
        self::assertTrue($this->client->getResponse()->isRedirect("/admin/docentes/{$teacherId}"));

        // Changing it to the address of another account is refused.
        $this->client->request('GET', "/admin/docentes/{$teacherId}");
        $this->client->request('POST', "/admin/docentes/{$teacherId}", [
            '_token'      => $this->csrfToken('edit_teacher_' . $teacherId),
            'first_name'  => 'Actualizado',
            'last_name'   => 'Docente',
            'username'    => 'docente',
            'email'       => 'admin@example.org',
            'password'    => '',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testNewRejectsAMissingPasswordForALocalAccount(): void
    {
        $admin = $this->admin();
        $this->persist($admin);

        $this->loginAs($admin);
        $this->client->request('GET', '/admin/docentes/nuevo');
        $this->client->request('POST', '/admin/docentes/nuevo', [
            '_token'      => $this->csrfToken('new_teacher'),
            'first_name'  => 'Nombre',
            'last_name'   => 'Apellido',
            'username'    => 'sin_contrasena',
            'email'       => '',
            'password'    => '',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertNull($teachers->findByUsername('sin_contrasena'));
    }

    public function testEditUpdatesFields(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $admin   = $this->admin();
        $this->persist($centre, $teacher, $admin);
        $teacherId = $teacher->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('GET', "/admin/docentes/{$teacherId}");
        $this->client->request('POST', "/admin/docentes/{$teacherId}", [
            '_token'      => $this->csrfToken('edit_teacher_' . $teacherId),
            'first_name'  => 'Actualizado',
            'last_name'   => 'Docente',
            'username'    => 'docente',
            'email'       => '',
            'password'    => '',
            'active'      => 'yes',
            'auth_method' => 'local',
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/admin/docentes/{$teacherId}"));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        $reloaded = $teachers->findById($teacherId);
        self::assertNotNull($reloaded);
        self::assertSame('Actualizado', $reloaded->getName()->getFirstName());
    }

    /** An admin editing their own account can never demote themselves — self-lockout protection. */
    public function testEditPreventsAnAdminFromDemotingThemselves(): void
    {
        $admin = $this->admin();
        $this->persist($admin);
        $adminId = $admin->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('GET', "/admin/docentes/{$adminId}");
        $this->client->request('POST', "/admin/docentes/{$adminId}", [
            '_token'      => $this->csrfToken('edit_teacher_' . $adminId),
            'first_name'  => 'Admin',
            'last_name'   => 'Uno',
            'username'    => 'admin',
            'email'       => '',
            'password'    => '',
            'active'      => 'yes',
            'auth_method' => 'local',
            // 'admin' field deliberately omitted ⇒ interpreted as "no" ⇒ self-demotion attempt.
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/admin/docentes/{$adminId}"));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        $reloaded = $teachers->findById($adminId);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isAdmin(), 'an admin must never be able to remove their own admin role');
    }

    public function testEditPreventsAnAdminFromDeactivatingThemselves(): void
    {
        $admin = $this->admin();
        $this->persist($admin);
        $adminId = $admin->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('GET', "/admin/docentes/{$adminId}");
        $this->client->request('POST', "/admin/docentes/{$adminId}", [
            '_token'      => $this->csrfToken('edit_teacher_' . $adminId),
            'first_name'  => 'Admin',
            'last_name'   => 'Uno',
            'username'    => 'admin',
            'email'       => '',
            'password'    => '',
            'admin'       => 'yes',
            'auth_method' => 'local',
            // 'active' field deliberately omitted ⇒ deactivation attempt.
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect("/admin/docentes/{$adminId}"));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        $reloaded = $teachers->findById($adminId);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->isActive(), 'an admin must never be able to deactivate their own account');
    }

    public function testDeleteRemovesATeacher(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $admin   = $this->admin();
        $this->persist($centre, $teacher, $admin);
        $teacherId = $teacher->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('POST', "/admin/docentes/{$teacherId}/eliminar", [
            '_token' => $this->csrfToken('delete_teacher_' . $teacherId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect('/admin/docentes'));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertNull($teachers->findById($teacherId));
    }

    public function testATeacherWithAFormOfTheirOwnIsNotDeletedAndTheScreenSaysWhere(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $admin   = $this->admin();
        $profile = (new \App\Entity\SpecificProfile())->setEducationalCentre($centre)->setName('Tutoría');
        $section = (new \App\Entity\DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder  = (new \App\Entity\Folder())->setDocumentSection($section)->setName('Informes');
        $category = (new \App\Entity\ActivityCategory())->setEducationalCentre($centre)->setName('Tutoría');
        $activity = (new \App\Entity\Activity())->setCategory($category)->setTitle('Informe de tutoría')->setStart(1, 9)->setEnd(30, 6)->setFolder($folder);
        $modelDocument = new \App\Entity\Document($folder, 'Modelo');
        $file     = new \App\Entity\DocumentFile(hash('sha256', 'modelo'), 'modelo', 'application/pdf', 'modelo.pdf', 6);
        $revision = new \App\Entity\DocumentRevision($modelDocument, 1, $file, false, $admin);
        $model    = new \App\Entity\FormModel($modelDocument, []);
        $force    = new \App\Entity\FormModelRevision($model, $revision, []);
        $slot     = new \App\Entity\ActivitySlot($activity, 2026, $profile, null, null, $teacher, [], 'clave-docente');
        $this->persist($centre, $teacher, $admin, $profile, $section, $folder, $category, $activity, $modelDocument, $file, $revision, $model, $force, $slot, new \App\Entity\FormSubmission($activity, $slot, $force, []));
        $teacherId = $teacher->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('POST', "/admin/docentes/{$teacherId}/eliminar", [
            '_token' => $this->csrfToken('delete_teacher_' . $teacherId),
        ]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('body', 'Informe de tutoría');
        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertNotNull($teachers->findById($teacherId));
    }

    public function testAnAdministratorResetsTheTwoStepVerificationOfSomeoneWhoLostThePhone(): void
    {
        $teacher = $this->teacher('docente');
        $teacher->enableTotp('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP', [], new \DateTimeImmutable());
        $admin = $this->admin();
        $this->persist($teacher, $admin);
        $teacherId = $teacher->getId()->toRfc4122();

        $this->loginAs($admin);
        $crawler = $this->client->request('GET', "/admin/docentes/{$teacherId}");
        self::assertSelectorExists('[data-testid="teacher-two-factor"]');
        $this->client->submit($crawler->filter('[data-testid="teacher-two-factor"] form')->form());
        self::assertResponseRedirects("/admin/docentes/{$teacherId}");

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertFalse($teachers->findById($teacherId)?->isTotpAuthenticationEnabled());
    }

    public function testDeletePreventsAnAdminFromDeletingThemselves(): void
    {
        $admin = $this->admin();
        $this->persist($admin);
        $adminId = $admin->getId()->toRfc4122();

        $this->loginAs($admin);
        $this->client->request('POST', "/admin/docentes/{$adminId}/eliminar", [
            '_token' => $this->csrfToken('delete_teacher_' . $adminId),
        ]);

        self::assertTrue($this->client->getResponse()->isRedirect('/admin/docentes'));

        $this->em->clear();
        /** @var TeacherRepository $teachers */
        $teachers = self::getContainer()->get(TeacherRepository::class);
        self::assertNotNull($teachers->findById($adminId), 'self-deletion must be blocked');
    }
}
