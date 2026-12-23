<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Service\HomeNotes;
use App\Tests\Integration\ControllerTestCase;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** The personal note on the home page: in place of «¡Hola, nombre!» for its user only, and never while being impersonated. */
#[RequiresPhpExtension('sodium')]
final class HomeNoteTest extends ControllerTestCase
{
    private mixed $previous;

    protected function setUp(): void
    {
        // The service reads APP_HOME_NOTES when it is created: set before the kernel boots, encrypted with the test APP_SECRET.
        $secret         = \is_string($_SERVER['APP_SECRET'] ?? null) ? $_SERVER['APP_SECRET'] : '';
        $encoder        = new HomeNotes($secret, null);
        $notes          = $encoder->encode('ana.ruiz', '¡Bienvenida a casa, %name%! <b>sin html</b>') . ',' . $encoder->encode('otra', 'Para otra persona');
        $this->previous = $_SERVER['APP_HOME_NOTES'] ?? null;
        $_SERVER['APP_HOME_NOTES'] = $_ENV['APP_HOME_NOTES'] = $notes;
        putenv('APP_HOME_NOTES=' . $notes);

        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if ($this->previous === null) {
            unset($_SERVER['APP_HOME_NOTES'], $_ENV['APP_HOME_NOTES']);
            putenv('APP_HOME_NOTES');
        } else {
            $_SERVER['APP_HOME_NOTES'] = $_ENV['APP_HOME_NOTES'] = $this->previous;
            putenv('APP_HOME_NOTES=' . (string) $this->previous);
        }
    }

    public function testItsUserSeesTheNoteInPlaceOfTheGreetingAndNobodyElseDoes(): void
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $ana    = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('ana.ruiz');
        $bea    = (new Teacher(new PersonName('Bea', 'Gil')))->setUsername('bea.gil');
        $admin  = (new Teacher(new PersonName('Ada', 'Admin')))->setUsername('admin')->setAdmin(true);
        $this->persist($centre, $ana, $bea, $admin);

        $this->loginAs($ana, $centre);
        $this->client->request('GET', '/');
        self::assertSelectorTextSame('h1', '¡Bienvenida a casa, Ana! <b>sin html</b>', 'her note, with her first name, as text');
        self::assertSelectorNotExists('h1 b');

        $this->loginAs($bea, $centre);
        $this->client->request('GET', '/');
        self::assertSelectorTextSame('h1', '¡Hola, Bea!');

        // Somebody acting as her does not see it: it could be found out that way.
        $this->loginAs($admin, $centre);
        $this->postToFirewall('/acceder-como', 'switch_user', ['_switch_user' => 'ana.ruiz']);
        $this->client->request('GET', '/');
        self::assertSelectorTextSame('h1', '¡Hola, Ana!');
    }
}
