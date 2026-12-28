<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Service\Writing\WrittenContent;
use App\Service\Writing\WritingException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** What a document written in the application may contain, and what its PDF is drawn from. */
final class WrittenContentTest extends KernelTestCase
{
    private const string IMAGE = '019b6000-0000-7000-8000-000000000001';

    private WrittenContent $content;

    protected function setUp(): void
    {
        $this->content = self::getContainer()->get(WrittenContent::class);
    }

    public function testKeepsTextTablesAndOwnImagesAndNothingElse(): void
    {
        $clean = $this->content->clean(
            '<h2 style="text-align: center; position: fixed" onclick="x()">Objeto</h2><script>alert(1)</script>'
            . '<p style="background: url(http://x)">Hola <a href="javascript:alert(1)">mal</a> <a href="https://a.es">bien</a></p>'
            . '<table style="min-width: 50px"><colgroup><col></colgroup><tbody><tr><th colspan="2" rowspan="1" colwidth="100,50"><p>N.</p></th></tr></tbody></table>'
            . '<img data-image="' . self::IMAGE . '" data-width="50" alt="Plano" src="http://espia.example/x.png" onerror="x()">'
            . '<img src="http://espia.example/y.png"><iframe src="http://x"></iframe>',
            [self::IMAGE],
        );

        self::assertStringContainsString('<h2 style="text-align: center;">Objeto</h2>', $clean);
        self::assertStringContainsString('href="https://a.es"', $clean);
        self::assertStringContainsString('colspan="2"', $clean);
        self::assertStringContainsString('colwidth="100,50"', $clean);
        self::assertStringContainsString('data-image="' . self::IMAGE . '"', $clean);
        self::assertStringContainsString('data-width="50"', $clean);
        self::assertSame(1, substr_count($clean, '<img'));
        foreach (['script', 'alert', 'javascript', 'position', 'url(', 'espia', 'onclick', 'onerror', 'iframe', 'min-width'] as $bad) {
            self::assertStringNotContainsString($bad, $clean);
        }
        self::assertSame($clean, $this->content->clean($clean, [self::IMAGE]), 'cleaning twice changes nothing');
    }

    public function testDropsAnImageOfAnotherDocumentAndWhatACellCannotHold(): void
    {
        self::assertStringNotContainsString('<img', $this->content->clean('<p>a</p><img data-image="' . self::IMAGE . '">'));

        $clean = $this->content->clean('<table><tbody><tr><td><p>x</p><img data-image="' . self::IMAGE . '"><table><tbody><tr><td>dentro</td></tr></tbody></table></td></tr></tbody></table>', [self::IMAGE]);
        self::assertStringNotContainsString('<img', $clean);
        self::assertSame(1, substr_count($clean, '<table'));
    }

    public function testRefusesATextTheSanitizerWouldCut(): void
    {
        $this->expectException(WritingException::class);
        $this->content->clean(str_repeat('a', WrittenContent::MAX_BYTES + 1));
    }

    public function testALongTextIsNotCut(): void
    {
        $html = '<p>' . str_repeat('palabra ', 90000) . 'fin</p>';
        self::assertStringEndsWith('fin</p>', $this->content->clean($html));
    }

    public function testKnowsWhenThereIsNothingWritten(): void
    {
        self::assertTrue(WrittenContent::isEmpty(''));
        self::assertTrue(WrittenContent::isEmpty('<p>&nbsp;</p><p> </p>'));
        self::assertTrue(WrittenContent::isEmpty('<table><tbody><tr><td><p></p></td></tr></tbody></table>'));
        self::assertFalse(WrittenContent::isEmpty('<p>a</p>'));
        self::assertFalse(WrittenContent::isEmpty('<img data-image="' . self::IMAGE . '">'));
    }

    public function testThePdfNumbersTheTitlesAndPreparesTheTables(): void
    {
        $html = $this->content->forPdf(
            '<h2>Objeto</h2><h2>Desarrollo</h2><h3>Pasos</h3><h3>Plazos</h3><h2>Fin</h2><h3>Uno</h3><p></p>'
            . '<table><tbody><tr><th colwidth="100"><p style="text-align: center;">N.</p></th><th colwidth="300"><p>Qué</p></th></tr><tr><td colwidth="100"><p></p></td><td colwidth="300"><p>x</p></td></tr></tbody></table>',
            [],
            18.0,
        );

        foreach (['1. Objeto', '2. Desarrollo', '2.1 Pasos', '2.2 Plazos', '3. Fin', '3.1 Uno'] as $title) {
            self::assertStringContainsString('>' . $title . '<', $html);
        }
        self::assertStringContainsString('<thead><tr><th style="text-align: center; width: 25%">', $html);
        self::assertStringContainsString('width: 75%', $html);
        self::assertStringContainsString('<p>&nbsp;</p>', $html);
    }

    public function testThePdfHasTheImagesInsideAtTheirSize(): void
    {
        $picture = imagecreatetruecolor(2000, 1000);
        self::assertNotFalse($picture);
        ob_start();
        imagepng($picture);
        $png = (string) ob_get_clean();

        $html = $this->content->forPdf('<img data-image="' . self::IMAGE . '" data-width="50" alt="">', [self::IMAGE => ['mime' => 'image/png', 'content' => $png]], 18.0);
        self::assertStringContainsString('src="data:image/png;base64,', $html);
        self::assertStringContainsString('width: 90mm', $html);
        $html = $this->content->forPdf('<img data-image="' . self::IMAGE . '" alt="x&gt;&lt;img src=\'http://10.0.0.1/x.png\'&gt;"><p><a href="https://example.test/?a=&lt;b&gt;">x</a></p>', [self::IMAGE => ['mime' => 'image/png', 'content' => $png]], 18.0);
        self::assertStringNotContainsString('10.0.0.1', $html, 'the library reads tags inside an attribute as tags');
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<img', $this->content->forPdf('<img data-image="' . self::IMAGE . '">', [], 18.0));
    }
}
