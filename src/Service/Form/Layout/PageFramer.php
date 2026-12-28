<?php

declare(strict_types=1);

namespace App\Service\Form\Layout;

use App\Service\Form\DocumentLayout;
use App\Service\PdfHeader;
use App\Service\PdfMargins;
use App\Service\PdfRenderer;

/**
 * Draws the running header and footer of a layout for a PDF and works out the margins that leave room for them. Shared by the documents
 * of the models (FormPdfBuilder) and those written in the application (WrittenPdfBuilder), so both look alike.
 */
final class PageFramer
{
    public function __construct(
        private readonly PdfRenderer $pdf,
        private readonly LayoutHtml $html,
    ) {}

    public function frame(DocumentLayout $layout): PageFrame
    {
        // The header, the footer and the first page's header are as tall as the tables drawn in them: they are measured, and the body
        // starts below the header and stops above the footer, with the margins of the layout from the edge of the paper.
        $m           = $layout->margins;
        $orientation = $layout->isLandscape() ? 'L' : 'P';
        // The width of the text: the logos are fitted to the cells of the tables, which share it.
        $contentCm   = (($layout->isLandscape() ? 297 : 210) - $m['left'] - $m['right']) / 10;
        $headerHtml  = $this->html->toPdfHtml($this->html->parse($layout->headerHtml), 9, $layout->images, $contentCm);
        $footer      = $this->html->toPdfHtml($this->html->parse($layout->footerHtml), 8, $layout->images, $contentCm);
        $headerMm    = $this->pdf->heightMm($headerHtml, $orientation, $m['left'], $m['right']);
        $footerMm    = $this->pdf->heightMm($footer, $orientation, $m['left'], $m['right']);
        $firstHtml   = null;
        $firstExtra  = 0.0;
        if ($layout->hasFirstHeader()) {
            $firstHtml  = $this->html->toPdfHtml($this->html->parse($layout->firstHeaderHtml), 9, $layout->images, $contentCm);
            $firstExtra = max(0.0, $this->pdf->heightMm($firstHtml, $orientation, $m['left'], $m['right']) - $headerMm);
        }

        return new PageFrame(
            new PdfHeader($headerHtml, $m['top'] + $headerMm + 4, false, $firstHtml, $firstExtra),
            $footer,
            new PdfMargins($m['left'], $m['right'], $m['bottom'] + $footerMm + 3, $m['top'], $m['bottom']),
            $orientation,
            $contentCm,
        );
    }
}
