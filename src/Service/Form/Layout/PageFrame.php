<?php

declare(strict_types=1);

namespace App\Service\Form\Layout;

use App\Service\PdfHeader;
use App\Service\PdfMargins;

/** What surrounds the text of a document in its PDF, already drawn and measured: see PageFramer. */
final readonly class PageFrame
{
    /** @param 'P'|'L' $orientation */
    public function __construct(
        public PdfHeader $header,
        public string $footerHtml,
        public PdfMargins $margins,
        public string $orientation,
        /** The width of the text, in centimetres. */
        public float $contentCm,
    ) {}
}
