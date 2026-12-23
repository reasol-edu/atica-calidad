<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

/**
 * Logout and «Acceder como» (impersonation) are POST forms with a stateless CSRF token (security.yaml: `enable_csrf`, and `path` for
 * switch_user): a link or an image on another site cannot sign an administrator out or make them act as someone else.
 */
final class PostFirewallActionsTest extends ControllerTestCase
{
    private EducationalCentre $centre;

    private Teacher $admin;

    private Teacher $ana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->admin  = (new Teacher(new PersonName('Ada', 'Admin')))->setUsername('admin')->setAdmin(true);
        $this->ana    = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('ana.ruiz');
        $this->persist($this->centre, $this->admin, $this->ana);
        $this->loginAs($this->ana, $this->centre);   // makes her a member of the centre, so the administrator can land in it as her
    }

    private function signedIn(): bool
    {
        $this->client->request('GET', '/perfil');

        return $this->client->getResponse()->getStatusCode() === 200;
    }

    public function testLogoutSignsOutWithItsTokenAndOnlyWithIt(): void
    {
        $this->loginAs($this->admin, $this->centre);

        $this->postToFirewall('/logout', 'logout', withToken: false);
        self::assertTrue($this->signedIn(), 'a POST without the token is refused and the session stays');

        $this->client->request('GET', '/logout');
        self::assertTrue($this->signedIn(), 'a plain link (an image on another site) does not sign out');

        $this->postToFirewall('/logout', 'logout');
        self::assertResponseRedirects('/login');
        self::assertFalse($this->signedIn());
    }

    public function testTheLogoutButtonIsAFormWithTheToken(): void
    {
        $this->loginAs($this->admin, $this->centre);
        $this->client->request('GET', '/');

        self::assertSelectorExists('form[action="/logout"][method="post"] input[name="_csrf_token"]');
        self::assertSelectorNotExists('a[href^="/logout"]');
    }

    public function testImpersonationIsPostOnlyAndNeedsTheToken(): void
    {
        $this->loginAs($this->admin, $this->centre);

        $this->client->request('GET', '/acceder-como?_switch_user=ana.ruiz');
        self::assertResponseStatusCodeSame(405);

        $this->client->request('GET', '/?_switch_user=ana.ruiz');
        self::assertSelectorNotExists('form[action="/acceder-como"]', 'the old query parameter no longer switches the user');

        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'ana.ruiz'], withToken: false);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('form[action="/acceder-como"]');
    }

    public function testAnAdministratorActsAsATeacherAndComesBack(): void
    {
        $this->loginAs($this->admin, $this->centre);

        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'ana.ruiz', '_target_path' => '/']);
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/');
        self::assertSelectorExists('form[action="/acceder-como"] input[name="_switch_user"][value="_exit"]', 'the banner offers the way back');
        self::assertStringContainsString('@ana.ruiz', (string) $this->client->getResponse()->getContent());

        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => '_exit', '_target_path' => '/']);
        $this->client->request('GET', '/');
        self::assertSelectorNotExists('form[action="/acceder-como"]');
        self::assertStringContainsString('@admin', (string) $this->client->getResponse()->getContent());
    }

    public function testATeacherCannotImpersonateAnybody(): void
    {
        $other = (new Teacher(new PersonName('Bea', 'Gil')))->setUsername('bea.gil');
        $this->persist($other);
        $this->loginAs($other, $this->centre);

        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'ana.ruiz']);

        self::assertResponseStatusCodeSame(403);
    }

    public function testTheTeacherListOffersTheImpersonationAsAForm(): void
    {
        $this->loginAs($this->admin, $this->centre);
        $this->client->request('GET', '/admin/docentes');

        self::assertSelectorExists('form[action="/acceder-como"] input[name="_switch_user"][value="ana.ruiz"]');
        self::assertSelectorExists('form[action="/acceder-como"] input[name="_csrf_token"]');
        self::assertSelectorNotExists('a[href*="_switch_user"]');
    }
}
