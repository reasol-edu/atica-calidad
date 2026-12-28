<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\ApprovalStep;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Service\AppSettingsInterface;
use App\Service\Form\Layout\Image;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns the layout of a model into what a file needs (DocumentLayout): the header, footer and margins of the model, or the centre's (or
 * the platform's) when the model has none of its own, with the fields filled in and the centre's logos.
 */
final class FormLayoutResolver
{
    public const string HEADER_SETTING = 'forms.document_header';
    public const string FOOTER_SETTING = 'forms.document_footer';

    /** The settings of the margins, by side. */
    public const array MARGIN_SETTINGS = ['top' => 'forms.margin_top', 'bottom' => 'forms.margin_bottom', 'left' => 'forms.margin_left', 'right' => 'forms.margin_right'];

    /** The settings that hold the logos, by the token that draws them. */
    public const array LOGO_SETTINGS = ['logo' => 'centre.logo', 'logo2' => 'centre.education_authority_logo'];

    public function __construct(
        private readonly AppSettingsInterface $settings,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.doc_layout')]
        private readonly HtmlSanitizerInterface $sanitizer,
        private readonly TranslatorInterface $translator,
    ) {}

    /**
     * The header, footer and margins the centre has by default (its own setting, else the platform's, else the built-in ones).
     *
     * @return array{header: string, footer: string, margins: array{top: int, right: int, bottom: int, left: int}}
     */
    public function inherited(EducationalCentre $centre): array
    {
        return [
            'header'  => FormLayout::html($this->settings->getForCentre(self::HEADER_SETTING, $centre), $this->sanitizer) ?? FormLayout::defaultHeader($this->translator),
            'footer'  => FormLayout::html($this->settings->getForCentre(self::FOOTER_SETTING, $centre), $this->sanitizer) ?? FormLayout::defaultFooter($this->translator),
            'margins' => [
                'top'    => $this->margin('top', $centre),
                'right'  => $this->margin('right', $centre),
                'bottom' => $this->margin('bottom', $centre),
                'left'   => $this->margin('left', $centre),
            ],
        ];
    }

    /**
     * @param array<string, mixed>  $definition a model's (or a revision's) definition
     * @param array<string, string> $values     the fields of the header and footer, see values()
     */
    public function resolve(array $definition, EducationalCentre $centre, array $values): DocumentLayout
    {
        $layout    = FormLayout::clean($definition['layout'] ?? null, $this->sanitizer);
        $inherited = $this->inherited($centre);
        $header    = FormLayout::fill($layout['header'] ?? $inherited['header'], $values);

        return new DocumentLayout(
            $header,
            FormLayout::fill($layout['footer'] ?? $inherited['footer'], $values),
            $layout['firstHeader'] !== null ? FormLayout::fill($layout['firstHeader'], $values) : '',
            $layout['orientation'],
            $layout['fontScale'],
            $layout['margins'] ?? $inherited['margins'],
            $this->logos($centre),
        );
    }

    /**
     * @param int|string            $revision the number of the revision (or a word for a draft)
     * @param array<string, string> $people   who made and approved the revision, see people(); empty fields without it
     *
     * @return array<string, string>
     */
    public function values(EducationalCentre $centre, string $title, ?string $code, int|string $revision, \DateTimeImmutable $revisedAt, ?\DateTimeImmutable $approvedAt = null, bool $pendingApproval = false, array $people = []): array
    {
        return [
            'centro'           => $centre->getName(),
            'localidad'        => $centre->getCity(),
            'codigo'           => (string) $code,
            'titulo'           => $title,
            'revision'         => (string) $revision,
            'fecha_revision'   => $revisedAt->format('d/m/Y'),
            // A revision that needed no review is approved when it is made: the same date. One still pending has no date yet.
            'fecha_aprobacion' => $pendingApproval ? '' : ($approvedAt ?? $revisedAt)->format('d/m/Y'),
        ] + $people + self::people(null);
    }

    /**
     * The people of a revision, for values(): who uploaded it (or sent it); who has reviewed it, and when the last one did — the steps of
     * its circuit that review —; and who approved it: nobody while it is pending, if it was rejected, or when its folder asks for no
     * approval.
     *
     * @return array{preparado_por: string, revisado_por: string, fecha_revisado: string, aprobado_por: string, fecha_aprobacion_entrega: string}
     */
    public static function people(?Teacher $preparedBy, ?DocumentRevision $revision = null): array
    {
        $reviews    = $revision?->getReviewsDone() ?? [];
        $last       = $reviews === [] ? null : $reviews[\count($reviews) - 1]->getDecidedAt();
        $approvedBy = $revision?->isApproved() === true ? $revision->getReviewedBy() : null;

        return [
            'preparado_por'  => $preparedBy?->getName()->full() ?? '',
            'revisado_por'   => implode(', ', array_unique(array_filter(array_map(static fn (ApprovalStep $s): string => $s->getDecidedBy()?->getName()->full() ?? '', $reviews)))),
            'fecha_revisado' => $last?->format('d/m/Y') ?? '',
            'aprobado_por'   => $approvedBy?->getName()->full() ?? '',
            // When that person did: of the delivery in a delivery, where {fecha_aprobacion} is still the date of the model.
            'fecha_aprobacion_entrega' => $approvedBy === null ? '' : ($revision->getApprovedAt()?->format('d/m/Y') ?? ''),
        ];
    }

    /** @return array{preparado_por: string, revisado_por: string, fecha_revisado: string, aprobado_por: string, fecha_aprobacion_entrega: string} */
    public static function peopleOf(DocumentRevision $revision): array
    {
        return self::people($revision->getUploadedBy(), $revision);
    }

    /**
     * Whether the header or footer of a model's documents says who has reviewed or approved them: then they are made again as it is decided.
     *
     * @param array<string, mixed> $definition
     */
    public function namesDeciders(array $definition, EducationalCentre $centre): bool
    {
        $layout    = FormLayout::clean($definition['layout'] ?? null, $this->sanitizer);
        $inherited = $this->inherited($centre);

        return preg_match('/\{(revisado_por|fecha_revisado|aprobado_por|fecha_aprobacion_entrega)\}/', ($layout['header'] ?? $inherited['header']) . ($layout['footer'] ?? $inherited['footer']) . $layout['firstHeader']) === 1;
    }

    /** @return array<string, Image> */
    public function logos(EducationalCentre $centre): array
    {
        $images = [];
        foreach (self::LOGO_SETTINGS as $token => $key) {
            $file  = $this->settings->getFileForCentre($key, $centre);
            $image = $file !== null ? Image::fromBytes($file->file->getContent()) : null;
            if ($image !== null) {
                $images[$token] = $image;
            }
        }

        return $images;
    }

    private function margin(string $side, EducationalCentre $centre): int
    {
        $value = $this->settings->getForCentre(self::MARGIN_SETTINGS[$side], $centre);

        // The setting always has a value; if its definition is missing, the usual margins of the documents.
        $fallback = ($side === 'left' || $side === 'right') ? 15 : 10;

        return max(FormLayout::MARGIN_MIN, min(FormLayout::MARGIN_MAX, \is_int($value) ? $value : $fallback));
    }
}
