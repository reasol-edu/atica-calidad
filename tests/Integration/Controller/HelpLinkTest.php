<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

/** «Ayuda», in the header of every screen, opens the chapter of the manual that explains it. */
final class HelpLinkTest extends ControllerTestCase
{
    public function testEachScreenOpensItsOwnChapterInAnotherTab(): void
    {
        $centre  = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $year    = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($centre);
        $teacher = (new Teacher(new PersonName('Nombre', 'Docente')))->setUsername('docente');
        $centre->setActiveAcademicYear($year);
        $year->addTeacher($teacher);
        $this->persist($centre, $year, $teacher);
        $this->loginAs($teacher, $centre);

        foreach ([
            '/'                         => '08-actividades.html#panel-principal',
            '/actividades'              => '08-actividades.html#mis-actividades',
            '/actividades?tab=view'     => '08-actividades.html#ver-categorias',
            '/calendario'               => '03-calendario.html',
            '/arbol-documental'         => '07-arbol-documental.html',
            '/mejora/comunicar?tab[]=x' => '09-mejora-continua.html#comunicar-una-incidencia',
        ] as $url => $chapter) {
            $link = $this->client->request('GET', $url)->filter('[data-testid="help-link"]');

            self::assertCount(1, $link, $url);
            self::assertStringEndsWith('/' . $chapter, (string) $link->attr('href'), $url);
            self::assertSame('_blank', $link->attr('target'));
            self::assertStringContainsString('Ayuda', (string) $link->attr('aria-label'));
        }
    }
}
