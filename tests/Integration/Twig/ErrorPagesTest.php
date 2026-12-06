<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/** The error pages for the user (403, 404) say their words through the translations; the 500 one stays static on purpose. */
final class ErrorPagesTest extends KernelTestCase
{
    public function testThe403And404PagesAreTranslated(): void
    {
        self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $denied = $twig->render('@Twig/Exception/error403.html.twig');
        self::assertStringContainsString('<title>Acceso denegado · ÁTICA Calidad</title>', $denied);
        self::assertStringContainsString('Error 403', $denied);
        self::assertStringContainsString('No tienes permiso para acceder a esta sección.', $denied);
        self::assertStringContainsString('Volver atrás', $denied);
        self::assertStringContainsString('Ir al inicio', $denied);

        $missing = $twig->render('@Twig/Exception/error404.html.twig');
        self::assertStringContainsString('<title>Página no encontrada · ÁTICA Calidad</title>', $missing);
        self::assertStringContainsString('aria-label="Error 404"', $missing);
        self::assertStringContainsString('La dirección que buscas no existe', $missing);
        self::assertStringContainsString('Volver al inicio', $missing);
    }
}
