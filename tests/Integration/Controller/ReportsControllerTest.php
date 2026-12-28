<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller;

use App\Entity\EducationalCentre;
use App\Entity\PersonName;
use App\Entity\Teacher;
use App\Tests\Integration\ControllerTestCase;

final class ReportsControllerTest extends ControllerTestCase
{
    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    public function testIndexDeniedForANonAdmin(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', "/centro/{$centreId}/informes");

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    public function testIndexRendersForAnAdmin(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->client->request('GET', "/centro/{$centreId}/informes");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    public function testIndexReturns404ForAnUnknownCentre(): void
    {
        $centre = $this->centre();
        $admin  = $this->teacher('director');
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $this->client->request('GET', '/centro/01945c2e-0000-7000-8000-000000000000/informes');

        self::assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    /** @return array{EducationalCentre, string} a centre with one document, and its id */
    private function centreWithADocument(Teacher $viewer, string $role): array
    {
        $centre  = $this->centre();
        match ($role) {
            'quality' => $centre->getQualityManagers()->add($viewer),
            'auditor' => $centre->getInternalAuditors()->add($viewer),
            default   => $centre->getAdmins()->add($viewer),
        };
        $section  = (new \App\Entity\DocumentSection())->setEducationalCentre($centre)->setName('Procedimientos');
        $folder   = (new \App\Entity\Folder())->setDocumentSection($section)->setName('Calidad');
        $document = new \App\Entity\Document($folder, 'Manual de calidad');
        $file     = new \App\Entity\DocumentFile(hash('sha256', 'manual'), 'x', 'application/pdf', 'm.pdf', 1);
        $revision = new \App\Entity\DocumentRevision($document, 1, $file, false, $viewer);
        $document->getRevisions()->add($revision);
        $document->setActiveRevision($revision);
        $this->persist($centre, $viewer, $section, $folder, $file, $document, $revision);

        return [$centre, $centre->getId()->toRfc4122()];
    }

    /** @return iterable<string, array{string, string}> */
    public static function reportReaderProvider(): iterable
    {
        yield 'quality manager'  => ['quality', 'calidad'];
        yield 'internal auditor' => ['auditor', 'auditora'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportReaderProvider')]
    public function testQualityManagersAndInternalAuditorsReachTheReports(string $role, string $username): void
    {
        $teacher = $this->teacher($username);
        [$centre, $centreId] = $this->centreWithADocument($teacher, $role);

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', "/centro/{$centreId}/informes");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Listado maestro de documentos', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('1 documento.', (string) $this->client->getResponse()->getContent());
    }

    /** @return iterable<string, array{string}> */
    public static function reportPathProvider(): iterable
    {
        yield 'master list'      => ['listado-maestro'];
        yield 'document reviews' => ['revisiones-de-documentos'];
        yield 'activity status'  => ['estado-de-actividades'];
        yield 'compliance'       => ['cumplimiento-de-actividades'];
        yield 'profile assignments' => ['perfiles-asignados'];
    }

    public function testTheProfileAssignmentsCardLinksToAssignProfiles(): void
    {
        $admin = $this->teacher('director');
        [$centre, $centreId] = $this->centreWithADocument($admin, 'admin');
        $this->loginAs($admin, $centre);

        $crawler = $this->client->request('GET', "/centro/{$centreId}/informes");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter("a[href='/centro/{$centreId}/responsabilidades/asignar-perfiles']"));
    }

    public function testTheDocumentReviewsCardOffersNoExportWhenNothingIsDue(): void
    {
        $admin  = $this->teacher('director');
        $centre = $this->centre();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);
        $centreId = $centre->getId()->toRfc4122();
        $this->loginAs($admin, $centre);

        $crawler = $this->client->request('GET', "/centro/{$centreId}/informes");

        self::assertCount(0, $crawler->filter("a[href^='/centro/{$centreId}/informes/revisiones-de-documentos']"));
        self::assertStringContainsString('No hay nada que exportar por ahora', (string) $this->client->getResponse()->getContent());
        // The other reports keep their exports.
        self::assertGreaterThan(0, $crawler->filter("a[href^='/centro/{$centreId}/informes/listado-maestro']")->count());
    }

    public function testTheComplianceReportRendersOnScreenWithAYearSelector(): void
    {
        $admin = $this->teacher('director');
        [$centre, $centreId] = $this->centreWithADocument($admin, 'admin');
        $this->loginAs($admin, $centre);

        $crawler = $this->client->request('GET', "/centro/{$centreId}/informes/cumplimiento-de-actividades?comparar=0");

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('Cumplimiento de las actividades', (string) $this->client->getResponse()->getContent());
        // A year selector (at least the current one) and a comparison selector set to "Sin comparar".
        self::assertGreaterThanOrEqual(1, $crawler->filter('select[name=curso] option')->count());
        self::assertSame('Sin comparar', trim($crawler->filter('select[name=comparar] option[selected]')->text()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPathProvider')]
    public function testEachReportDownloadsAsPdfAndExcel(string $path): void
    {
        $admin = $this->teacher('director');
        [$centre, $centreId] = $this->centreWithADocument($admin, 'admin');
        $this->loginAs($admin, $centre);

        $this->client->request('GET', "/centro/{$centreId}/informes/{$path}.pdf");
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', "/centro/{$centreId}/informes/{$path}.xlsx");
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $this->client->getResponse()->headers->get('Content-Type'));
    }

    public function testAPlainTeacherCannotDownloadAReport(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);
        $centreId = $centre->getId()->toRfc4122();

        $this->loginAs($teacher, $centre);
        $this->client->request('GET', "/centro/{$centreId}/informes/listado-maestro.xlsx");

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
    }

    /** @return array{Teacher, EducationalCentre, string, string} a manager, the centre, the address of the report and the key of the profile «Orientación» */
    private function centreWithDuties(): array
    {
        $admin = $this->teacher('director');
        [$centre, $centreId] = $this->centreWithADocument($admin, 'quality');
        $profile  = (new \App\Entity\SpecificProfile())->setEducationalCentre($centre)->setName('Orientación');
        $free     = (new \App\Entity\SpecificProfile())->setEducationalCentre($centre)->setName('Convivencia');
        $category = (new \App\Entity\ActivityCategory())->setEducationalCentre($centre)->setName('Tutoría');
        $activity = (new \App\Entity\Activity())->setCategory($category)->setTitle('Plan <b>tutorial</b>')->setStart(1, 2)->setEnd(28, 2)->setGeneral(false)->addProfileRestriction($profile);
        $holder   = $this->teacher('orientadora');
        $this->persist($profile, $free, $category, $activity, $holder, new \App\Entity\SpecificProfileAssignment($profile, null, $holder));

        return [$admin, $centre, "/centro/{$centreId}/informes/responsabilidades-por-perfil", $profile->getId()->toRfc4122()];
    }

    public function testTheDutiesOfTheProfilesPickedOnScreen(): void
    {
        [$admin, $centre, $url, $key] = $this->centreWithDuties();
        $this->loginAs($admin, $centre);

        $crawler = $this->client->request('GET', $url);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid=duty-section]'));
        self::assertCount(0, $crawler->filter('a[href*=".pdf"]'), 'nothing to download until something is picked');

        $crawler = $this->client->request('GET', $url, ['perfiles' => [$key, 'x']]);
        $sections = $crawler->filter('[data-testid=duty-section]');
        self::assertCount(2, $sections);
        self::assertStringContainsString('Plan <b>tutorial</b>', $sections->eq(0)->text());
        self::assertStringNotContainsString('orientadora', $sections->eq(0)->text());
        self::assertStringContainsString('Para todo el profesorado', $sections->eq(1)->text());

        $crawler = $this->client->request('GET', $url, ['todos' => 1, 'personas' => 1]);
        $text    = $crawler->filter('main')->text();
        self::assertCount(3, $crawler->filter('[data-testid=duty-section]'));
        self::assertStringContainsString('orientadora, Nombre', $text);
        self::assertStringContainsString('Sin asignar', $text);
        self::assertStringContainsString('No tiene nada asignado', $text);
    }

    public function testTheDutiesDownloadAsPdfAndExcel(): void
    {
        [$admin, $centre, $url, $key] = $this->centreWithDuties();
        $this->loginAs($admin, $centre);

        $this->client->request('GET', $url . '.pdf', ['todos' => 1, 'personas' => 1]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringStartsWith('%PDF', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $url . '.xlsx', ['perfiles' => [$key], 'personas' => 1]);
        $response = $this->client->getResponse();
        self::assertInstanceOf(\Symfony\Component\HttpFoundation\BinaryFileResponse::class, $response);

        // Nothing picked, nothing to download.
        foreach ([[], ['perfiles' => ['x']]] as $nothing) {
            $this->client->request('GET', $url . '.pdf', $nothing);
            self::assertTrue($this->client->getResponse()->isRedirect($url));
        }
    }

    /** The month the year starts in is two, and is called the same on screen, in the PDF and in the spreadsheet. */
    public function testTheMonthTheYearStartsInIsToldTheSameEverywhere(): void
    {
        [$admin, $centre, $url, $key] = $this->centreWithDuties();
        $profile  = $this->em->getRepository(\App\Entity\SpecificProfile::class)->findOneBy(['name' => 'Orientación']);
        $category = $this->em->getRepository(\App\Entity\ActivityCategory::class)->findOneBy(['name' => 'Tutoría']);
        self::assertNotNull($profile);
        self::assertNotNull($category);
        foreach (['Última' => [1, 10], 'Primera' => [16, 20]] as $title => [$from, $to]) {
            $this->persist((new \App\Entity\Activity())->setCategory($category)->setTitle($title)->setStart($from, 9)->setEnd($to, 9)->setGeneral(false)->addProfileRestriction($profile));
        }
        $this->loginAs($admin, $centre);
        $active = (new \App\Entity\AcademicYear())->setEducationalCentre($centre)->setName('2026-2027');
        $this->persist($active);
        $centre->setActiveAcademicYear($active);
        $this->em->flush();
        $inOrder = '/Septiembre \d{4}, desde el día 15.*Primera.*Febrero \d{4}.*Septiembre \d{4}, hasta el día 14.*Última/su';

        $screen = $this->client->request('GET', $url, ['perfiles' => [$key]])->filter('main')->text();
        self::assertMatchesRegularExpression($inOrder, $screen);
        self::assertStringContainsString('Curso académico: 2026-2027', $screen);

        $this->client->request('GET', $url . '.pdf', ['perfiles' => [$key]]);
        $path = (string) tempnam(sys_get_temp_dir(), 'duties_');
        file_put_contents($path, (string) $this->client->getResponse()->getContent());
        $pdf = (new \App\Search\Extractor\PdfExtractor())->extract($path, 100000);
        self::assertMatchesRegularExpression($inOrder, $pdf);
        self::assertStringContainsString('Curso académico: 2026-2027', $pdf);

        $this->client->request('GET', $url . '.xlsx', ['perfiles' => [$key]]);
        file_put_contents($path, $this->client->getInternalResponse()->getContent());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml') . $zip->getFromName('xl/sharedStrings.xml');
        self::assertStringContainsString('2026-2027', $sheet);
        self::assertMatchesRegularExpression('/Septiembre \d{4}, desde el día 15/u', $sheet);
        self::assertMatchesRegularExpression('/Septiembre \d{4}, hasta el día 14/u', $sheet);
    }

    public function testTheDutiesAreOnlyForWhoSeesTheReportsOfThatCentre(): void
    {
        [$admin, $centre, $url, $key] = $this->centreWithDuties();
        $other   = (new EducationalCentre())->setCode('87654321')->setName('Otro')->setCity('Ciudad');
        $quality = $this->teacher('otra_calidad');
        $plain   = $this->teacher('docente');
        $other->getQualityManagers()->add($quality);
        $this->persist($other, $quality, $plain);

        foreach ([[$plain, $centre], [$quality, $other]] as [$teacher, $in]) {
            $this->loginAs($teacher, $in);
            foreach (['', '.pdf', '.xlsx'] as $format) {
                $this->client->request('GET', $url . $format, ['todos' => 1]);
                self::assertSame(403, $this->client->getResponse()->getStatusCode());
            }
        }

        // With a profile of the first centre, the report of the second has nothing.
        $crawler = $this->client->request('GET', str_replace($centre->getId()->toRfc4122(), $other->getId()->toRfc4122(), $url), ['perfiles' => [$key]]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(0, $crawler->filter('[data-testid=duty-section]'));
        self::assertStringNotContainsString('Orientación', (string) $this->client->getResponse()->getContent());
    }
}
