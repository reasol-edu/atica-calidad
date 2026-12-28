<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\CentreSettingValue;
use App\Entity\EducationalCentre;
use App\Entity\SettingDefinition;
use App\Entity\SettingFile;
use App\Entity\SettingType;
use App\Service\PdfHeader;
use App\Service\PdfRenderer;
use App\Service\PdfTemplateResolver;
use App\Service\PdfTemplateValidator;
use App\Tests\Integration\RepositoryTestCase;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class PdfRendererTest extends RepositoryTestCase
{
    private PdfRenderer $renderer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->renderer = new PdfRenderer(
            self::getContainer()->get(Environment::class),
            self::getContainer()->get(TranslatorInterface::class),
            self::getContainer()->get('clock'),
            new PdfTemplateResolver(self::getContainer()->get(\App\Service\AppSettingsInterface::class)),
            self::getContainer()->getParameter('kernel.project_dir') . '/config/pdf/fonts',
        );
    }

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Sevilla');
    }

    /** What somebody types may end up in a PDF: whatever it says, the library reads no file of the server and asks no address for anything. */
    public function testNothingInTheHtmlMakesItReadAFileOrAnAddress(): void
    {
        $css = sys_get_temp_dir() . '/pdf_probe_' . bin2hex(random_bytes(4)) . '.css';
        $png = substr($css, 0, -4) . '.png';
        file_put_contents($css, 'p { padding-top: 90mm; }');
        $picture = imagecreatetruecolor(400, 400);
        self::assertNotFalse($picture);
        imagepng($picture, $png);
        try {
            foreach (["<p>@import url({$css})</p>", "<link rel='stylesheet' href='{$css}'><p>x</p>", "<img src='{$png}' style='width: 90mm'>", "<img src='file://{$png}' style='width: 90mm'>"] as $html) {
                self::assertLessThan(40, $this->renderer->heightMm($html, 'P', 15, 15), $html);
            }
            $inline = 'data:image/png;base64,' . base64_encode((string) file_get_contents($png));
            self::assertGreaterThan(80, $this->renderer->heightMm("<img src='{$inline}' style='width: 90mm'>", 'P', 15, 15), 'the pictures inside the HTML are drawn');
        } finally {
            unlink($css);
            unlink($png);
        }
    }

    public function testRendersAValidPdfWithTheExpectedContentTypeAndFilename(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe de prueba',
            'informe.pdf',
        );

        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $response->getContent());
        self::assertNull((new PdfTemplateValidator())->validate((string) $response->getContent(), 'P'));
    }

    public function testInlineFalseProducesAnAttachmentDisposition(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe',
            'descarga.pdf',
            inline: false,
        );

        $disposition = (string) $response->headers->get('Content-Disposition');
        self::assertStringStartsWith(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $disposition);
        self::assertStringContainsString('descarga.pdf', $disposition);
    }

    public function testInlineTrueProducesAnInlineDisposition(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe',
            'linea.pdf',
        );

        $disposition = (string) $response->headers->get('Content-Disposition');
        self::assertStringStartsWith(ResponseHeaderBag::DISPOSITION_INLINE, $disposition);
    }

    public function testLandscapeOrientationProducesALandscapePage(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe apaisado',
            'informe.pdf',
            orientation: 'L',
        );

        self::assertNull((new PdfTemplateValidator())->validate((string) $response->getContent(), 'L'));
    }

    public function testACustomHeaderIsUsedInsteadOfTheDefaultTitleAndCentreName(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe',
            'informe.pdf',
            header: PdfHeader::twoColumns('<p>Izquierda</p>', '<p>Derecha</p>', 30),
        );

        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
    }

    public function testDraftWatermarkDoesNotBreakGeneration(): void
    {
        $centre = $this->centre();
        $this->persist($centre);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Borrador',
            'borrador.pdf',
            draftWatermark: true,
        );

        self::assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    public function testAppliesTheConfiguredBackgroundTemplateWhenReportTypeAndCentreAreGiven(): void
    {
        $centre = $this->centre();
        $def    = (new SettingDefinition())->setKey('reports.pdf_template_portrait')->setType(SettingType::Pdf)->setDefaultValue('')->setCentreScope(true);

        $bgMpdf = new Mpdf(['format' => 'A4', 'orientation' => 'P', 'tempDir' => sys_get_temp_dir()]);
        $bgMpdf->WriteHTML('<p>Fondo</p>');
        $backgroundPdf = $bgMpdf->Output('', Destination::STRING_RETURN);
        self::assertIsString($backgroundPdf);

        $file  = new SettingFile(hash('sha256', $backgroundPdf), $backgroundPdf, 'application/pdf', strlen($backgroundPdf));
        $value = (new CentreSettingValue())->setDefinition($def)->setCentre($centre)->setValue('fondo.pdf')->setFile($file);
        $this->persist($centre, $def, $file, $value);

        $response = $this->renderer->render(
            'pdf/_header.html.twig',
            ['centre' => $centre],
            'Informe con fondo',
            'informe.pdf',
            centre: $centre,
            reportType: 'incident',
        );

        self::assertStringStartsWith('%PDF', (string) $response->getContent());
    }

    /** A report with every profile of a big centre: longer than what the library goes through with the default limit. */
    public function testALongReportIsRendered(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $long  = str_repeat('<p>' . str_repeat('palabra ', 100) . '</p>', 1300);
        self::assertGreaterThan((int) $limit, \strlen($long));

        self::assertGreaterThan(0, $this->renderer->heightMm($long, 'P', 15, 15));
        self::assertSame($limit, ini_get('pcre.backtrack_limit'));
    }
}
