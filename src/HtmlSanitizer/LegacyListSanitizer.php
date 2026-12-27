<?php

declare(strict_types=1);

namespace App\HtmlSanitizer;

use Dom\Element;
use Dom\HTMLDocument;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Texts written with Quill, the previous editor, keep their bullet lists as `<ol><li data-list="bullet">`: without that attribute, which
 * the sanitizer drops, they would come out numbered. Here they become real `<ul>`/`<ol>` before being sanitized, so they are right in
 * pages, PDFs and emails without touching what is saved. The same as `legacyHtml()` (assets/utils/rich_text_editor.js) when editing them.
 *
 * The result always goes through the sanitizer: the conversion is never the last thing to touch the HTML.
 */
#[AsDecorator('html_sanitizer.sanitizer.app.rich_text')]
final readonly class LegacyListSanitizer implements HtmlSanitizerInterface
{
    public function __construct(
        #[AutowireDecorated]
        private HtmlSanitizerInterface $inner,
    ) {}

    public function sanitize(string $input): string
    {
        return $this->inner->sanitize($this->convert($input));
    }

    public function sanitizeFor(string $element, string $input): string
    {
        return $this->inner->sanitizeFor($element, $this->convert($input));
    }

    private function convert(string $html): string
    {
        if (!str_contains($html, 'data-list')) {
            return $html;
        }

        $document = HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, \LIBXML_NOERROR, 'UTF-8');
        foreach ($document->querySelectorAll('ol, ul') as $list) {
            $this->convertList($document, $list);
        }

        return $document->body->innerHTML ?? $html;
    }

    /** A Quill list can mix bullets and numbers: it is split into as many lists as runs of the same kind it has. */
    private function convertList(HTMLDocument $document, Element $list): void
    {
        $items = [];
        $isOld = false;
        foreach ($list->childNodes as $item) {
            if ($item instanceof Element) {
                $items[] = $item;
                $isOld   = $isOld || $item->hasAttribute('data-list');
            }
        }
        if (!$isOld) {
            return;
        }

        $runs    = [];
        $current = null;
        $type    = null;
        foreach ($items as $item) {
            $tag = $item->getAttribute('data-list') === 'ordered' ? 'ol' : 'ul';
            if ($current === null || $type !== $tag) {
                $current = $document->createElement($tag);
                $type    = $tag;
                $runs[]  = $current;
            }
            $current->append($item);
        }
        $list->replaceWith(...$runs);
    }
}
