<?php

declare(strict_types=1);

/**
 * For the screenshot of «Gestionar sustitución» (scripts/capture-sustituciones-shots.mjs), once Lucía Escudero Ríos (`l.escudero`)
 * replaces Noelia Bravo Escudero: gives her a subject during the substitution, takes one of the inherited ones away and hands over an
 * indicator to her, so that every section of the page (and everything there is to decide when Noelia comes back) has something. On the DISPOSABLE database of the screenshots: DATABASE_URL must be exported (otherwise it refuses to run,
 * because it would use the one in .env.local).
 */

use App\Entity\Indicator;
use App\Entity\ListItem;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Kernel;
use App\Service\TeacherReplacement;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__) . '/vendor/autoload.php';

$database = getenv('DATABASE_URL');
if (!is_string($database) || !str_contains($database, 'capturas')) {
    fwrite(STDERR, "Exporta DATABASE_URL con la base de datos de las capturas (var/capturas*.db).\n");
    exit(1);
}
foreach (['DATABASE_URL', 'APP_ENV', 'MIGRATIONS_PATH'] as $name) {
    if (is_string($value = getenv($name))) {
        $_SERVER[$name] = $_ENV[$name] = $value;
    }
}
(new Dotenv())->bootEnv(dirname(__DIR__) . '/.env');

$kernel = new Kernel('dev', true);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();

$teacher = $em->getRepository(Teacher::class)->findOneBy(['username' => 'l.escudero']) ?? throw new RuntimeException('Falta l.escudero.');
$subject = static fn (string $name): ListItem => $em->getRepository(ListItem::class)->findOneBy(['name' => $name]) ?? throw new RuntimeException('Falta ' . $name . '.');

$subject('Sistemas Informáticos')->addTeacher($teacher);
$subject('Bases de Datos')->removeTeacher($teacher);

// As if Noelia had been answering for it when the substitution started.
$indicator = $em->getRepository(Indicator::class)->findOneBy(['active' => true], ['name' => 'ASC']) ?? throw new RuntimeException('Falta un indicador activo.');
$indicator->assignTo($teacher, null);
$substitution = $em->getRepository(TeacherSubstitution::class)->findOneBy(['substitute' => $teacher, 'endedOn' => null]) ?? throw new RuntimeException('Falta la sustitución.');
$substitution->addInherited([TeacherReplacement::INDICATOR . $indicator->getId()->toRfc4122()]);
$em->flush();
