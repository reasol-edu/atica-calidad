<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Tests\Support\SpanishTranslator;
use PHPUnit\Framework\TestCase;

/**
 * The reasons that travel as a key (TranslatableException: backups, OCR, the reading of files for the search): every key the code
 * uses has its Spanish text, and nothing is left written in the code where a key goes.
 */
final class TranslatableReasonsTest extends TestCase
{
    private const array FAMILIES = ['backup.reason.', 'system.ocr.reason.', 'system.search_index.reason.'];

    public function testEveryReasonKeyUsedInTheCodeHasItsSpanishText(): void
    {
        $catalogue = SpanishTranslator::create()->getCatalogue('es');
        $found     = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $source = (string) file_get_contents((string) $file);
            foreach (self::FAMILIES as $family) {
                if (preg_match_all("/'(" . preg_quote($family, '/') . "[a-z_]+)'/", $source, $m) > 0) {
                    array_push($found, ...$m[1]);
                }
            }
        }

        self::assertGreaterThan(40, \count(array_unique($found)), 'the families are used in the code');
        foreach (array_unique($found) as $key) {
            self::assertTrue($catalogue->has($key, 'admin'), "«$key» has no Spanish text");
        }
    }

    public function testEveryTranslatedReasonIsUsedSomewhere(): void
    {
        $messages = SpanishTranslator::create()->getCatalogue('es')->all('admin');
        $code     = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= file_get_contents((string) $file);
        }

        $unused = [];
        foreach (array_keys($messages) as $key) {
            foreach (self::FAMILIES as $family) {
                if (str_starts_with((string) $key, $family) && !str_contains($code, "'$key'")) {
                    $unused[] = $key;
                }
            }
        }
        self::assertSame([], $unused, 'a text nobody uses any more: remove it');
    }
}
