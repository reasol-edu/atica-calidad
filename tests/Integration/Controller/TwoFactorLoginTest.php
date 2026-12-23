<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\SettingDefinition;
use App\Entity\SettingType;
use App\Entity\Teacher;
use App\Security\TwoFactor\TwoFactorPolicy;
use App\Tests\Integration\ControllerTestCase;
use OTPHP\TOTP;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Two-step verification through the real login form (loginUser() would skip it): optional and off by default; with it on, nothing
 * is reachable between the password and the code; a code works once; a recovery code works once; five wrong codes stop the
 * guessing; and administrators who must have it are taken to set it up.
 */
final class TwoFactorLoginTest extends ControllerTestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        /** @var \Psr\Cache\CacheItemPoolInterface $limiters */
        $limiters = self::getContainer()->get('cache.rate_limiter');
        $limiters->clear();
        // The codes already used (scheb's code_reuse_cache) live in cache.app, on disk: a test that uses the code of the current
        // 30 s must not find it spent by the previous test.
        /** @var \Psr\Cache\CacheItemPoolInterface $app */
        $app = self::getContainer()->get('cache.app');
        $app->clear();
    }

    private function mode(string $mode): void
    {
        $this->persist((new SettingDefinition())->setKey(TwoFactorPolicy::SETTING)->setType(SettingType::Choice)->setChoices('off,optional,required_admins')->setDefaultValue($mode)->setGlobalScope(true));
    }

    private function teacher(string $username, bool $enrolled, bool $admin = false): Teacher
    {
        $teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername($username)->setAdmin($admin);
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $teacher->setPassword($hasher->hashPassword($teacher, 'secreto'));
        if ($enrolled) {
            $teacher->enableTotp(self::SECRET, [Teacher::backupCodeHash('ABCD-EFGH')], new \DateTimeImmutable());
        }
        $centre = (new EducationalCentre())->setCode('29000004')->setName('IES Prueba')->setCity('Málaga');
        $year   = (new \App\Entity\AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $year->addTeacher($teacher);
        $this->persist($teacher, $centre, $year);
        $centre->setActiveAcademicYear($year);
        $this->flush();

        return $teacher;
    }

    private function login(string $username): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form')->first()->form(), ['_username' => $username, '_password' => 'secreto']);
    }

    private function code(string $code): void
    {
        $crawler = $this->client->request('GET', '/2fa');
        $this->client->submit($crawler->filter('form')->first()->form(), ['_auth_code' => $code]);
    }

    private static function now(): string
    {
        return TOTP::createFromSecret(self::SECRET)->now();
    }

    public function testOffTheCodeIsNeverAsked(): void
    {
        $this->teacher('a.ruiz', enrolled: true);
        $this->login('a.ruiz');

        self::assertResponseRedirects('/');
    }

    public function testBetweenThePasswordAndTheCodeNothingElseIsReachable(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $this->teacher('a.ruiz', enrolled: true);
        $this->login('a.ruiz');
        // The login answers as always (to the start page); the session only holds the second step, so it lands on the code.
        $this->client->followRedirect();
        self::assertResponseRedirects('/2fa');

        foreach (['/', '/actividades', '/perfil', '/arbol-documental', '/_components/NotificationBellComponent', '/perfil/verificacion-en-dos-pasos'] as $path) {
            $this->client->request('GET', $path);
            $response = $this->client->getResponse();
            self::assertTrue(str_ends_with((string) $response->headers->get('Location'), '/2fa') || $response->getStatusCode() === 403,\sprintf('%s must not be served before the code (%d %s)', $path, $response->getStatusCode(), (string) $response->headers->get('Location')));
        }

        $this->code('000000');
        $this->client->followRedirect();
        self::assertSelectorExists('[data-testid="two-factor-error"]');

        $this->code(self::now());
        self::assertStringEndsWith('/perfil/verificacion-en-dos-pasos', (string) $this->client->getResponse()->headers->get('Location'), 'back to the last page asked for');
        $this->client->request('GET', '/actividades');
        self::assertResponseIsSuccessful();
    }

    public function testACodeWorksOnlyOnce(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $this->teacher('a.ruiz', enrolled: true);
        $code = self::now();
        $this->login('a.ruiz');
        $this->code($code);
        self::assertResponseRedirects('/');

        $this->postToFirewall('/logout', 'logout');
        $this->login('a.ruiz');
        $this->code($code);
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="two-factor-error"]', 'ya se ha usado');
    }

    public function testARecoveryCodeLetsInOnce(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $teacher = $this->teacher('a.ruiz', enrolled: true);
        $this->login('a.ruiz');
        $this->code('abcd-efgh');
        self::assertResponseRedirects('/');

        $this->em->clear();
        $reloaded = $this->em->find(Teacher::class, $teacher->getId());
        self::assertNotNull($reloaded);
        self::assertSame(0, $reloaded->countBackupCodes(), 'spent');
    }

    public function testFiveWrongCodesStopTheGuessing(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $this->teacher('a.ruiz', enrolled: true);
        $this->login('a.ruiz');
        for ($i = 0; $i < 5; ++$i) {
            $this->code('000000');
        }
        $this->code(self::now());
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-testid="two-factor-error"]', 'Demasiados');
    }

    public function testAnAdministratorWhoMustHaveItIsTakenToSetItUpAndThenGoesOn(): void
    {
        $this->mode(TwoFactorPolicy::REQUIRED_ADMINS);
        $this->teacher('admin', enrolled: false, admin: true);
        $this->login('admin');
        self::assertResponseRedirects('/', null, 'not enrolled: no code yet');

        $this->client->request('GET', '/actividades');
        self::assertResponseRedirects('/perfil/verificacion-en-dos-pasos');
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('[data-testid="two-factor-required"]');
        self::assertSelectorExists('[data-testid="two-factor-qr"] svg');
        $secret = str_replace(' ', '', $crawler->filter('[data-testid="two-factor-secret"]')->text());

        $this->client->submit($crawler->filter('[data-testid="two-factor-enable"]')->closest('form')?->form() ?? throw new \LogicException('no form'), ['code' => TOTP::createFromSecret($secret)->now(), 'password' => 'secreto']);
        self::assertSelectorCount(10, '[data-testid="two-factor-codes"] li');
        self::assertSelectorNotExists('[data-testid="two-factor-disable"]', 'required: it cannot be turned off');

        $this->client->request('GET', '/actividades');
        self::assertResponseIsSuccessful();
    }

    public function testAPlainTeacherSetsItUpAndTurnsItOffWithACode(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $teacher = $this->teacher('a.ruiz', enrolled: false);
        $this->login('a.ruiz');
        $this->client->request('GET', '/actividades');
        self::assertResponseIsSuccessful('optional: nobody is pushed to set it up');

        $crawler = $this->client->request('GET', '/perfil/verificacion-en-dos-pasos');
        $secret  = str_replace(' ', '', $crawler->filter('[data-testid="two-factor-secret"]')->text());
        $enableForm = $crawler->filter('[data-testid="two-factor-enable"]')->closest('form')?->form() ?? throw new \LogicException('no form');
        $this->client->submit($enableForm, ['code' => TOTP::createFromSecret($secret)->now(), 'password' => 'otra']);
        self::assertSelectorTextContains('[data-testid="two-factor-error"]', 'contraseña', 'an open session is not enough: the password too');
        $crawler = $this->client->submit($enableForm, ['code' => TOTP::createFromSecret($secret)->now(), 'password' => 'secreto']);
        $form    = $crawler->filter('[data-testid="two-factor-disable"]')->closest('form')?->form() ?? throw new \LogicException('no form');

        $this->client->submit($form, ['code' => '000000']);
        self::assertResponseStatusCodeSame(422);
        $this->client->submit($form, ['code' => $crawler->filter('[data-testid="two-factor-codes"] li')->first()->text()]);
        self::assertResponseRedirects('/perfil/verificacion-en-dos-pasos');

        $this->em->clear();
        self::assertFalse($this->em->find(Teacher::class, $teacher->getId())?->isTotpAuthenticationEnabled());
    }

    public function testAnOpenSessionCannotGuessTheCodeToTurnItOff(): void
    {
        $this->mode(TwoFactorPolicy::OPTIONAL);
        $this->teacher('a.ruiz', enrolled: true);
        $this->login('a.ruiz');
        $this->code(self::now());

        $crawler = $this->client->request('GET', '/perfil/verificacion-en-dos-pasos');
        $form    = $crawler->filter('[data-testid="two-factor-disable"]')->closest('form')?->form() ?? throw new \LogicException('no form');
        for ($i = 0; $i < 5; ++$i) {
            $this->client->submit($form, ['code' => '000000']);
        }
        $this->client->submit($form, ['code' => 'ABCD-EFGH']);
        self::assertSelectorTextContains('[data-testid="two-factor-error"]', 'Demasiados', 'even a right code waits');
    }
}
