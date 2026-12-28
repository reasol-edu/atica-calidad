<?php

declare(strict_types=1);

namespace App\Service\Writing;

use Dom\Element;
use Dom\HTMLDocument;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * The text of a document written in the application, as HTML: cleaning what a browser sends before it is stored, and turning what is
 * stored into the HTML its PDF is drawn from.
 *
 * The titles are stored without their number: the editor shows it with CSS counters and the PDF gets it here (forPdf()), by the same rule.
 */
final class WrittenContent
{
    /** The longest text, in bytes of HTML: the same as max_input_length of the sanitizer, which would cut a longer one silently. */
    public const int MAX_BYTES = 1000000;

    public function __construct(
        #[Autowire(service: 'html_sanitizer.sanitizer.app.written_document')]
        private readonly HtmlSanitizerInterface $sanitizer,
    ) {}

    /**
     * What can be stored of $html: the allowed elements, and of its images only those in $images (a text cannot point at another
     * document's). A cell holds text and lists, not images nor other tables.
     *
     * @param list<string> $images ids (RFC 4122) of the images of the document
     *
     * @throws WritingException `too_long`
     */
    public function clean(string $html, array $images = []): string
    {
        if (\strlen($html) > self::MAX_BYTES) {
            throw new WritingException('too_long');
        }
        $clean = trim($this->sanitizer->sanitize($html));
        if (!str_contains($clean, '<img') && !str_contains($clean, '<table')) {
            return $clean;
        }

        $body = self::body($clean);
        foreach ($body->querySelectorAll('img') as $image) {
            if (!\in_array($image->getAttribute('data-image'), $images, true) || $image->closest('table') !== null) {
                $image->remove();
            }
        }
        foreach ($body->querySelectorAll('td table, th table') as $nested) {
            $nested->remove();
        }

        return trim($body->innerHTML);
    }

    /** Whether there is nothing to read in it: no text and no image (a table with its cells empty says nothing). */
    public static function isEmpty(string $html): bool
    {
        return !str_contains($html, '<img') && trim(str_replace("\u{a0}", ' ', html_entity_decode(strip_tags($html), \ENT_QUOTES | \ENT_HTML5))) === '';
    }

    /** @return list<string> the ids of the images in the text */
    public static function imageIds(string $html): array
    {
        return preg_match_all('/data-image="([0-9a-f-]{36})"/i', $html, $m) > 0 ? array_values(array_unique(array_map(strtolower(...), $m[1]))) : [];
    }

    /**
     * The HTML the PDF library draws: the titles numbered (1., 1.1), the images inside the file and at their size, and the tables with what
     * mPDF needs said (a heading repeated on each page, the widths and the alignment on every cell).
     *
     * @param array<string, array{mime: string, content: string}> $images by id; one that is missing is left out
     */
    public function forPdf(string $html, array $images, float $contentCm): string
    {
        $body = self::body($html);
        self::number($body);

        foreach ($body->querySelectorAll('img') as $image) {
            $file = $images[$image->getAttribute('data-image') ?? ''] ?? null;
            if ($file === null) {
                $image->remove();
                continue;
            }
            $size = @getimagesizefromstring($file['content']);
            // Never wider than its share of the page, nor taller than most of a page; and never enlarged past 96 dots per inch.
            $width = $contentCm * (int) ($image->getAttribute('data-width') ?? '100') / 100;
            if ($size !== false && $size[0] > 0 && $size[1] > 0) {
                $width = min($width, $size[0] * 2.54 / 96, 18 * $size[0] / $size[1]);
            }
            $image->removeAttribute('alt');
            $image->setAttribute('src', 'data:' . $file['mime'] . ';base64,' . base64_encode($file['content']));
            $image->setAttribute('style', 'width: ' . round($width * 10, 1) . 'mm;');
            $wrapper = $body->ownerDocument?->createElement('div');
            if ($wrapper !== null) {
                $wrapper->setAttribute('class', 'written-image');
                $image->replaceWith($wrapper);
                $wrapper->append($image);
            }
        }

        foreach ($body->querySelectorAll('table') as $table) {
            self::prepareTable($table);
        }
        // An empty paragraph is a blank line somebody left on purpose.
        foreach ($body->querySelectorAll('p') as $paragraph) {
            if (trim($paragraph->textContent ?? '') === '' && $paragraph->querySelector('br') === null) {
                $paragraph->textContent = "\u{a0}";
            }
        }

        // The library splits the HTML at every «<…>», also inside an attribute, where innerHTML leaves them as they are: what a person
        // wrote in one (a description, an address) must not become a tag.
        foreach ($body->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $attribute->value = str_replace(['<', '>'], ['%3C', '%3E'], $attribute->value);
            }
        }

        return $body->innerHTML;
    }

    /** Titles of the first level 1., 2.…; of the second 1.1, 1.2… (the same as the counters of `.written-content` in app.css). */
    private static function number(Element $body): void
    {
        $first = $second = 0;
        foreach ($body->querySelectorAll('h2, h3') as $title) {
            if (strtolower($title->tagName) === 'h2') {
                $number = ++$first . '. ';
                $second = 0;
            } else {
                $number = $first . '.' . ++$second . ' ';
            }
            $title->prepend($number);
        }
    }

    private static function prepareTable(Element $table): void
    {
        $rows  = iterator_to_array($table->querySelectorAll('tr'), false);
        $first = $rows[0] ?? null;
        if ($first === null) {
            $table->remove();

            return;
        }

        $widths = self::columnWidths($rows);
        foreach ($rows as $row) {
            foreach (self::cellsOf($row) as $cell) {
                $style = [];
                // mPDF aligns the text of a cell by the cell, not by the paragraph in it.
                if (preg_match('/text-align: \w+/', $cell->querySelector('p')?->getAttribute('style') ?? '', $m) === 1) {
                    $style[] = $m[0];
                }
                $own = self::widthsOf($cell);
                if ($widths > 0 && $own !== null) {
                    $style[] = 'width: ' . round(array_sum($own) * 100 / $widths, 2) . '%';
                }
                if ($style !== []) {
                    $cell->setAttribute('style', implode('; ', $style));
                }
                $cell->removeAttribute('colwidth');
            }
        }

        // The first row, when it is all headings and none goes on into the next, is repeated on every page.
        $isHeading = true;
        foreach (self::cellsOf($first) as $cell) {
            $isHeading = $isHeading && strtolower($cell->tagName) === 'th' && (int) ($cell->getAttribute('rowspan') ?? '1') <= 1;
        }
        if ($isHeading && \count($rows) > 1 && $table->querySelector('thead') === null) {
            $head = $table->ownerDocument?->createElement('thead');
            if ($head !== null) {
                $table->prepend($head);
                $head->append($first);
            }
        }
        $table->setAttribute('class', 'written-table');
    }

    /**
     * The sum of the widths of the columns, when a row says all of them; 0 otherwise (then the library shares the page out).
     *
     * @param array<Element> $rows
     */
    private static function columnWidths(array $rows): int
    {
        foreach ($rows as $row) {
            $total = 0;
            $cells = self::cellsOf($row);
            $known = $cells !== [];
            foreach ($cells as $cell) {
                $own    = self::widthsOf($cell);
                $known  = $known && $own !== null && (int) ($cell->getAttribute('rowspan') ?? '1') <= 1;
                $total += array_sum($own ?? []);
            }
            if ($known) {
                return $total;
            }
        }

        return 0;
    }

    /** @return list<Element> */
    private static function cellsOf(Element $row): array
    {
        $cells = [];
        foreach ($row->childNodes as $node) {
            if ($node instanceof Element) {
                $cells[] = $node;
            }
        }

        return $cells;
    }

    /** @return ?list<int> the widths of the columns a cell covers, or null when one is not set */
    private static function widthsOf(Element $cell): ?array
    {
        $widths = array_map(intval(...), explode(',', $cell->getAttribute('colwidth') ?? '0'));

        return \in_array(0, $widths, true) ? null : $widths;
    }

    private static function body(string $html): Element
    {
        $body = HTMLDocument::createFromString('<!DOCTYPE html><html><body>' . $html . '</body></html>', \LIBXML_NOERROR, 'UTF-8')->body;

        return $body ?? throw new \LogicException('An HTML document always has a body.');
    }
}
