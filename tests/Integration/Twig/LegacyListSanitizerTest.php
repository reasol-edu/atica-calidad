<?php

declare(strict_types=1);

namespace App\Tests\Integration\Twig;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

/** The rich text as the templates show it: the lists written with the previous editor (Quill) keep their bullets. */
final class LegacyListSanitizerTest extends KernelTestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'bullets' => ['<ol><li data-list="bullet"><span class="ql-ui"></span>Uno</li><li data-list="bullet">Dos</li></ol>', '<ul><li>Uno</li><li>Dos</li></ul>'];
        yield 'numbers' => ['<ol><li data-list="ordered">Uno</li></ol>', '<ol><li>Uno</li></ol>'];
        yield 'both in one list' => ['<ol><li data-list="ordered">Uno</li><li data-list="bullet">Año</li></ol>', '<ol><li>Uno</li></ol><ul><li>Año</li></ul>'];
        yield 'a list of the current editor' => ['<ol><li><p>Uno</p></li></ol>', '<ol><li><p>Uno</p></li></ol>'];
        yield 'still sanitized' => ['<ol><li data-list="bullet" onclick="x()">Uno<script>alert(1)</script></li></ol>', '<ul><li>Uno</li></ul>'];
    }

    #[DataProvider('texts')]
    public function testLists(string $saved, string $shown): void
    {
        $twig = self::getContainer()->get(Environment::class);
        self::assertInstanceOf(Environment::class, $twig);

        self::assertSame($shown, $twig->createTemplate("{{ text|sanitize_html('app.rich_text') }}")->render(['text' => $saved]));
    }
}
