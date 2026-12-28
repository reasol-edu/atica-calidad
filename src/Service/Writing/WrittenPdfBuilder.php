<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\EducationalCentre;
use App\Service\Form\FormLayoutResolver;
use App\Service\Form\Layout\PageFramer;
use App\Service\PdfRenderer;

/**
 * The PDF of a document written in the application, with the running header and footer, the logos and the margins the centre has for its
 * documents (the same settings as the blank models).
 */
final class WrittenPdfBuilder
{
    public function __construct(
        private readonly PdfRenderer $pdf,
        private readonly FormLayoutResolver $layouts,
        private readonly PageFramer $frames,
        private readonly WrittenContent $content,
    ) {}

    /**
     * @param array<string, array{mime: string, content: string}> $images the images of the text, by id
     * @param array<string, string>                               $values the fields of the header and footer, see FormLayoutResolver::values()
     *
     * @return string the PDF content
     */
    public function build(EducationalCentre $centre, string $title, ?string $code, string $html, array $images, array $values, bool $draft = false): string
    {
        $frame     = $this->frames->frame($this->layouts->resolve([], $centre, $values));
        $inherited = $this->layouts->inherited($centre);

        return (string) $this->pdf->render(
            'pdf/written_document.html.twig',
            [
                'centre'    => $centre,
                'title'     => $title,
                'code'      => $code,
                'content'   => $this->content->forPdf($html, $images, $frame->contentCm),
                // The usual header says the title already.
                'showTitle' => !str_contains($inherited['header'], '{titulo}'),
            ],
            $title,
            // Only the content is used: the response's own Content-Disposition cannot carry a title with accents.
            'document.pdf',
            draftWatermark: $draft,
            header: $frame->header,
            orientation: $frame->orientation,
            footerHtml: $frame->footerHtml,
            margins: $frame->margins,
        )->getContent();
    }
}
