<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\ActivityCategory;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A centre with nothing in it: each screen says what to do to whoever can create its content, with the way to do it, and what to expect
 * to whoever only receives it, without offering them anything they cannot open.
 */
final class EmptyScreensTest extends ControllerTestCase
{
    private EducationalCentre $centre;
    private AcademicYear $year;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        $this->persist($this->centre, $this->year);
    }

    private function loginWithRole(string $role): void
    {
        $teacher = (new Teacher(new PersonName('Nombre', $role)))->setUsername($role);
        $this->year->addTeacher($teacher);
        match ($role) {
            'management' => $this->centre->getAdmins()->add($teacher),
            'quality'    => $this->centre->getQualityManagers()->add($teacher),
            'auditor'    => $this->centre->getInternalAuditors()->add($teacher),
            default      => null,
        };
        $this->persist($teacher);
        $this->loginAs($teacher, $this->centre);
    }

    /** @return iterable<string, array{string, string, string, string|null}> who, screen, what it says, the link or live action it offers */
    public static function screens(): iterable
    {
        yield 'inicio, docente'            => ['teacher', '/', 'aparecerá aquí con su fecha', null];
        yield 'inicio, calidad'            => ['quality', '/', 'crea una actividad', '/actividades?tab=view&new=1'];
        yield 'mis actividades, docente'   => ['teacher', '/actividades', 'aparecerá aquí con su fecha', null];
        yield 'mis actividades, calidad'   => ['quality', '/actividades', 'crea una actividad', '/actividades?tab=view&new=1'];
        yield 'categorías, docente'        => ['teacher', '/actividades?tab=view', 'cuando el centro las programe', null];
        yield 'categorías, calidad'        => ['quality', '/actividades?tab=view', 'Crea la primera', 'startAddCategory'];
        yield 'seguimiento, auditoría'     => ['auditor', '/actividades/seguimiento', 'Cuando el centro programe alguna', null];
        yield 'seguimiento, calidad'       => ['quality', '/actividades/seguimiento', 'Crea la primera', null];
        yield 'documentos, docente'        => ['teacher', '/arbol-documental', 'Cuando el centro publique documentos', null];
        yield 'documentos, calidad'        => ['quality', '/arbol-documental', 'Empieza por crear una sección', '/arbol-documental?tab=edit'];
        yield 'calendario, docente'        => ['teacher', '/calendario', 'los plazos de tus actividades', null];
        yield 'calendario, dirección'      => ['management', '/calendario', 'los plazos de tus actividades', '/eventos/nuevo'];
        yield 'fichas, auditoría'          => ['auditor', '/mejora/fichas', 'No hay fichas abiertas', '/mejora/comunicar'];
        yield 'auditorías, auditoría'      => ['auditor', '/mejora/auditorias', 'Las programa el responsable de calidad', null];
        yield 'auditorías, calidad'        => ['quality', '/mejora/auditorias', 'Programa la primera', '/mejora/auditorias/nueva'];
        yield 'indicadores, auditoría'     => ['auditor', '/mejora/indicadores', 'Los define el responsable de calidad', null];
        yield 'indicadores, calidad'       => ['quality', '/mejora/indicadores', 'se compara con una meta', null];
        yield 'revisiones, auditoría'      => ['auditor', '/mejora/revisiones', 'La prepara el responsable de calidad', null];
        yield 'revisiones, calidad'        => ['quality', '/mejora/revisiones', 'Crea la primera', '/mejora/revisiones/nueva'];
    }

    #[DataProvider('screens')]
    public function testSaysWhatToDoOrWhatToExpect(string $role, string $url, string $text, ?string $offer): void
    {
        $this->loginWithRole($role);

        $state = $this->client->request('GET', $url)->filter('[data-testid="empty-state"]');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $state->count(), 'The screen has no empty state.');
        $state = $state->first();
        self::assertStringContainsString($text, $state->text());

        $offers = [
            ...$state->filter('a')->each(static fn ($a): string => (string) $a->attr('href')),
            ...$state->filter('button')->each(static fn ($b): string => (string) $b->attr('data-live-action-param')),
        ];
        self::assertSame($offer === null ? [] : [$offer], $offers);

        if ($offer !== null && str_starts_with($offer, '/')) {
            $this->client->request('GET', $offer);
            self::assertResponseIsSuccessful(\sprintf('%s offers a %s a page they cannot open.', $url, $role));
        }
    }

    public function testTheReviewQueueSaysWhatWillArrive(): void
    {
        $this->loginWithRole('quality');
        $this->client->request('GET', '/revisiones');

        self::assertStringContainsString('Cuando alguien entregue un documento', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function insideContainers(): iterable
    {
        yield 'docente' => ['teacher', 'Cuando el centro programe alguna, la verás aquí.', 'Cuando alguien suba uno, lo verás aquí.'];
        yield 'calidad' => ['quality', 'Añade la primera con «Nueva actividad»', 'Añade el primero aquí debajo.'];
    }

    #[DataProvider('insideContainers')]
    public function testAnEmptyCategoryAndAnEmptyFolderDoTheSame(string $role, string $inCategory, string $inFolder): void
    {
        $category = (new ActivityCategory())->setName('Categoría')->setEducationalCentre($this->centre);
        $section  = (new DocumentSection())->setName('Sección')->setEducationalCentre($this->centre);
        $folder   = (new Folder())->setName('Carpeta')->setDocumentSection($section);
        $this->persist($category, $section, $folder);
        $this->loginWithRole($role);

        $this->client->request('GET', '/actividades?tab=view&category=' . $category->getId()->toRfc4122());
        self::assertStringContainsString($inCategory, (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/arbol-documental?section=' . $section->getId()->toRfc4122() . '&folder=' . $folder->getId()->toRfc4122());
        self::assertStringContainsString($inFolder, (string) $this->client->getResponse()->getContent());
    }
}
