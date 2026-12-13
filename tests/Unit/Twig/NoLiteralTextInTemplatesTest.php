<?php

declare(strict_types=1);

namespace App\Tests\Unit\Twig;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * No text a person sees may be written by hand in a template: it goes to a translation file (translations/*.yaml, see skills/i18n.md).
 * It checks statically the text between tags and the attributes that are read out (title, placeholder, aria-label, alt) of every
 * template, and the strings with several words inside `{{ }}`/`{% %}` that do not go through `|trans`.
 *
 * It complements HardcodedTextTest, which looks for Spanish by its letters and function words: this one also catches the short
 * word with no accent («Error», «Volver») that the heuristic lets through. The exceptions are values that are not translated (a format's
 * name, a unit, a code) and are in the lists below; if a new template needs another one, let it be because it really is not translatable text.
 */
final class NoLiteralTextInTemplatesTest extends TestCase
{
    /** Text that stays as it is: formats and units, an example code or URL, an anchor, the abbreviation of «revisión», and the copyright holder. */
    private const array ALLOWED = [
        'PDF', 'Excel', 'KB', '.tsr', 'Esc', 'https://…',
        '· REV',
        'MD850703',
        '#periodo-',
        'REASOL, Luis Ramón López López',
    ];

    /** Static pages on purpose: they must not depend on the translator, which may be what is failing (also in HardcodedTextTest). */
    private const array STATIC_PAGES = [
        'bundles/TwigBundle/Exception/error500.html.twig' => 'the server error page',
        'bundles/TwigBundle/Exception/error.html.twig'    => 'the generic error page, which also serves the other 5xx statuses',
    ];

    /** A tag: `<`, a letter (or a Twig expression already replaced by \x00, as in `<{{ tag }} class=…>`), and up to its closing `>`. */
    private const string TAG = '<[a-zA-Z\/!\x00][^>"\']*(?:"[^"]*"[^>"\']*|\'[^\']*\'[^>"\']*)*>';

    public function testNoTemplateHardcodesVisibleText(): void
    {
        $root     = \dirname(__DIR__, 3) . '/templates';
        $problems = [];
        $count    = 0;

        foreach ((new Finder())->files()->in($root)->name('*.twig') as $file) {
            ++$count;
            $name = str_replace('\\', '/', $file->getRelativePathname());
            if (isset(self::STATIC_PAGES[$name])) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            // Comments, scripts and style sheets (inline or as a Twig `style` block, as in layouts/standalone.html.twig) are not text.
            $source = (string) preg_replace(
                ['/\{#.*?#\}/s', '/<script\b.*?<\/script>/is', '/<style\b.*?<\/style>/is', '/\{%\s*block style\s*%\}.*?\{%\s*endblock\s*%\}/s'],
                '',
                $source,
            );

            preg_match_all('/\{\{.*?\}\}|\{%.*?%\}/s', $source, $blocks);
            $withoutTwig = (string) preg_replace('/\{\{.*?\}\}|\{%.*?%\}/s', "\x00", $source);

            // Attributes that are read out or announced.
            preg_match_all('/<[^<>]*?\s(?:title|placeholder|aria-label|alt)\s*=\s*"([^"]*)"/s', $withoutTwig, $attributes);
            foreach ($attributes[1] as $value) {
                $this->collect($problems, $name, 'attribute', $value);
            }

            // Text between tags.
            $text = (string) preg_replace('/' . self::TAG . '/s', "\x01", $withoutTwig);
            foreach (preg_split('/[\x00\x01]+/', $text) ?: [] as $chunk) {
                $this->collect($problems, $name, 'text', $chunk);
            }

            // Strings with several words inside Twig that are not translated (CSS class names are left out).
            foreach ($blocks[0] as $block) {
                preg_match_all('/\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)"/s', $block, $strings, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
                foreach ($strings as $match) {
                    $literal = $match[1][0] !== '' ? $match[1][0] : ($match[2][0] ?? '');
                    $after   = substr($block, $match[0][1] + \strlen($match[0][0]), 12);
                    if (str_contains($after, '|trans') || preg_match('/(?:^|[\s(])(?:rounded|px-|py-|text-|bg-|border-|flex|grid|hover:|focus:|ring-|w-|h-|sm:|md:|lg:)/', $literal) === 1) {
                        continue;
                    }
                    if (preg_match('/\p{L}{3,}\s+\p{L}{2,}/u', $literal) === 1 && !str_contains($literal, ':') && !str_contains($literal, '-')) {
                        $this->collect($problems, $name, 'Twig string', $literal);
                    }
                }
            }
        }

        self::assertGreaterThan(100, $count, 'No templates were found to check.');
        self::assertSame([], $problems, "Literal text in templates (move it to translations/*.yaml, or to ALLOWED if it is not text):\n" . implode("\n", $problems));
    }

    /** The static pages are on the list for a reason: if one disappears from the project, the entry has to go too. */
    public function testEveryStaticPageStillExists(): void
    {
        foreach (self::STATIC_PAGES as $name => $why) {
            self::assertFileExists(\dirname(__DIR__, 3) . '/templates/' . $name, $why);
        }
    }

    /** @param list<string> $problems */
    private function collect(array &$problems, string $template, string $kind, string $value): void
    {
        $clean = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($clean === '' || \in_array($clean, self::ALLOWED, true) || preg_match('/\p{L}{2,}/u', $clean) !== 1) {
            return;
        }

        $problems[] = \sprintf('%s (%s): «%s»', $template, $kind, $clean);
    }
}
