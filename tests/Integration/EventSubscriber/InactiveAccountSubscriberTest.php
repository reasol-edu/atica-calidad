<?php

declare(strict_types=1);

namespace App\Tests\Integration\EventSubscriber;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

/** Deactivating an account closes the sessions it had open. */
final class InactiveAccountSubscriberTest extends ControllerTestCase
{
    private EducationalCentre $centre;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->persist($this->centre);
    }

    private function teacher(string $username, bool $active = true): Teacher
    {
        $teacher = (new Teacher(new PersonName('Nombre', ucfirst($username))))->setUsername($username)->setActive($active);
        $this->persist($teacher);

        return $teacher;
    }

    private function deactivate(Teacher $teacher): void
    {
        $this->em->createQuery('UPDATE ' . Teacher::class . ' t SET t.active = false WHERE t.id = :id')->setParameter('id', $teacher->getId(), 'uuid')->execute();
        $this->em->clear();
    }

    public function testTheOpenSessionOfADeactivatedAccountIsClosed(): void
    {
        $teacher = $this->teacher('docente');
        $this->loginAs($teacher, $this->centre);
        $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();

        $this->deactivate($teacher);
        $this->client->request('GET', '/perfil');

        self::assertResponseRedirects('/login?sesion=desactivada');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="closed-session"]', 'tu cuenta está desactivada');
        $this->client->request('GET', '/perfil');
        self::assertResponseRedirects('/login', null, 'the session is really gone');
    }

    public function testImpersonatingADeactivatedAccountIsAllowedUntilTheImpersonatorIsDeactivated(): void
    {
        $admin = $this->teacher('admin')->setAdmin(true);
        $this->teacher('docente', false);
        $this->em->flush();
        $this->loginAs($admin, $this->centre);
        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'docente']);

        $this->client->request('GET', '/perfil');
        self::assertResponseIsSuccessful();
        self::assertInputValueSame('last_name', 'Docente');

        $this->deactivate($admin);
        $this->client->request('GET', '/perfil');
        self::assertResponseRedirects('/login?sesion=desactivada');
    }
}
