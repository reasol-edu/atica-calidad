<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\EventSubscriber\InvalidRouteIdSubscriber;
use App\Tests\Integration\ControllerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Routing\RouterInterface;

/** An identifier in the URL that is not a UUID is a page that does not exist (404), not a server error. */
class InvalidRouteIdTest extends ControllerTestCase
{
    /** @return iterable<string, array{string, string}> `{centre}` stands for the id of a real centre. */
    public static function urls(): iterable
    {
        yield 'school event' => ['GET', '/eventos/no-es-uuid/editar'];
        yield 'deleting a school event' => ['POST', '/eventos/no-es-uuid/eliminar'];
        yield 'centre in the administration' => ['GET', '/admin/centros/no-es-uuid'];
        yield 'teacher in the administration' => ['GET', '/admin/docentes/no-es-uuid'];
        yield 'centre of the URL' => ['GET', '/centro/no-es-uuid/cursos'];
        yield 'centre of the URL, a form' => ['POST', '/centro/no-es-uuid/cursos/nuevo'];
        yield 'non-working day of a centre' => ['GET', '/centro/{centre}/dias-no-lectivos/no-es-uuid/editar'];
        yield 'teacher of the course' => ['POST', '/centro/{centre}/docentes-curso/no-es-uuid/quitar'];
    }

    #[DataProvider('urls')]
    public function testAnIdThatIsNotAUuidIsNotFound(string $method, string $url): void
    {
        $centre = $this->centreWithAdmin($admin);
        $this->loginAs($admin, $centre);

        $this->client->request($method, str_replace('{centre}', $centre->getId()->toRfc4122(), $url));

        self::assertResponseStatusCodeSame(404);
    }

    public function testWithoutSessionTheLoginComesFirst(): void
    {
        $this->client->request('GET', '/eventos/no-es-uuid/editar');

        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /** A real UUID is still resolved: the filter cuts nothing that exists. */
    public function testARealIdIsNotCut(): void
    {
        $centre = $this->centreWithAdmin($admin);
        $this->loginAs($admin, $centre);

        $this->client->request('GET', '/centro/' . $centre->getId()->toRfc4122() . '/cursos');

        self::assertResponseIsSuccessful();
    }

    /**
     * If a route restricts an `{id}`/`{…Id}`, the restriction has to admit a UUID: otherwise the parameter must be called something
     * else (the queue's failed messages carry a number in `{messageNumber}`).
     */
    public function testEveryRestrictedIdParameterAcceptsAUuid(): void
    {
        $router = self::getContainer()->get('router');
        \assert($router instanceof RouterInterface);
        $uuid    = '0193a5b2-7c1e-7d4f-9a6b-3c2d1e0f4a5b';
        $checked = 0;

        foreach ($router->getRouteCollection() as $name => $route) {
            foreach ($route->getRequirements() as $param => $pattern) {
                if (InvalidRouteIdSubscriber::isIdParameter($param)) {
                    self::assertMatchesRegularExpression('#^(?:' . $pattern . ')$#', $uuid, \sprintf('%s: {%s}', $name, $param));
                    ++$checked;
                }
            }
        }

        self::assertGreaterThan(20, $checked);
    }

    private function centreWithAdmin(?Teacher &$admin): EducationalCentre
    {
        $centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $year   = (new AcademicYear())->setName('2025-2026')->setEducationalCentre($centre);
        $centre->setActiveAcademicYear($year);
        $admin = (new Teacher(new PersonName('Ana', 'Admin')))->setUsername('ana')->setAdmin(true);
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $year, $admin);

        return $centre;
    }
}
