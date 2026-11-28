<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\DownloadFilename;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderUtils;

/** Any name a download can carry — accents, slashes, nothing usable — gives a valid Content-Disposition. */
final class DownloadFilenameTest extends TestCase
{
    public function testAnAccentedNameKeepsItsAccentsAndGetsAnAsciiFallback(): void
    {
        $header = DownloadFilename::disposition(HeaderUtils::DISPOSITION_ATTACHMENT, 'Programación didáctica.pdf');

        self::assertStringContainsString('filename="Programacion didactica.pdf"', $header);
        self::assertStringContainsString("filename*=utf-8''Programaci%C3%B3n%20did%C3%A1ctica.pdf", $header);
    }

    public function testSlashesNeverReachTheHeader(): void
    {
        self::assertSame('Tutor_a 1º ESO.pdf', DownloadFilename::safe('Tutor/a 1º ESO.pdf'));
        self::assertStringContainsString('Tutor_a', DownloadFilename::disposition(HeaderUtils::DISPOSITION_INLINE, 'Tutor/a.pdf'));
    }

    public function testANameWithNothingAsciiFallsBackToTheDefault(): void
    {
        self::assertSame('adjunto', DownloadFilename::asciiFallback('ΑΒΓ', 'adjunto'));
        self::assertSame('attachment; filename=descarga', DownloadFilename::disposition(HeaderUtils::DISPOSITION_ATTACHMENT, ''));
    }
}
