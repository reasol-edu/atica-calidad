<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/** The footer of the PDFs: its words come from the translations, and mPDF's own placeholders reach it untouched. */
final class PdfFooterTemplateTest extends KernelTestCase
{
    public function testTheFooterSaysItsWordsInSpanishAndKeepsMpdfsPlaceholders(): void
    {
        self::bootKernel();
        /** @var Environment $twig */
        $twig = self::getContainer()->get('twig');

        $html = $twig->render('pdf/_footer.html.twig', ['pdfGeneratedAt' => new \DateTimeImmutable('2026-12-01 10:30:00')]);

        self::assertStringContainsString('generado el', $html);
        self::assertStringContainsString('Página {PAGENO} de {nbpg}', $html, 'the page and the total are filled in by mPDF');
    }
}
