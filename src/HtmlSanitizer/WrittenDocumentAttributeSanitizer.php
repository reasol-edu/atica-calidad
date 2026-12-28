<?php

declare(strict_types=1);

namespace App\HtmlSanitizer;

use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The attributes the "app.written_document" sanitizer keeps: a paragraph's or a title's alignment and nothing else of its style, the merged
 * cells and column widths of a table, and the id and width (a percentage of the page) of an image.
 */
final class WrittenDocumentAttributeSanitizer implements AttributeSanitizerInterface
{
    /** @return list<string> */
    public function getSupportedElements(): array
    {
        return ['p', 'h2', 'h3', 'td', 'th', 'img'];
    }

    /** @return list<string> */
    public function getSupportedAttributes(): array
    {
        return ['style', 'colspan', 'rowspan', 'colwidth', 'data-image', 'data-width'];
    }

    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        return match ($attribute) {
            'style'              => preg_match('/text-align\s*:\s*(left|center|right|justify)\b/i', $value, $m) === 1 ? 'text-align: ' . strtolower($m[1]) . ';' : null,
            'colspan', 'rowspan' => preg_match('/^[1-9]\d?$/', $value) === 1 ? $value : null,
            'colwidth'      => preg_match('/^\d{1,4}(?:,\d{1,4})*$/', $value) === 1 ? $value : null,
            'data-image'         => Uuid::isValid($value) ? $value : null,
            'data-width'         => preg_match('/^\d{2,3}$/', $value) === 1 && (int) $value >= 10 && (int) $value <= 100 ? $value : null,
            default              => null,
        };
    }
}
