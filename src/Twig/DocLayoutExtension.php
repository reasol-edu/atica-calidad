<?php

declare(strict_types=1);

namespace App\Twig;

use App\Controller\Admin\SettingImageController;
use App\Entity\EducationalCentre;
use App\Service\AppSettingsInterface;
use App\Service\Form\FormLayout;
use App\Service\TenantContext;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

/** The sample data the header and footer editors show their preview with. */
final class DocLayoutExtension
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
        private readonly AppSettingsInterface $settings,
        private readonly TranslatorInterface $translator,
    ) {}

    /** The built-in header or footer (`header` or `footer`), in the language of the application: what the editors show when nothing is stored. */
    #[AsTwigFunction('doc_layout_default')]
    public function builtIn(string $part): string
    {
        return $part === 'footer' ? FormLayout::defaultFooter($this->translator) : FormLayout::defaultHeader($this->translator);
    }

    /**
     * What each field of a header or footer says in the preview, for whose documents it is being edited:
     *
     * - the platform's settings ($scope `global`): an example centre, with the platform's own logos (an empty field without one);
     * - a centre's settings ($scope `centre`, with $centre): that centre's name, town and logos — its own, else the platform's —,
     *   whichever centre the session has selected;
     * - anywhere else (a model's editor): the centre selected in the session, or an example without one.
     *
     * @return array<string, string> token => text; `logo` and `logo2` are the addresses of the images (empty when there are none to show)
     */
    #[AsTwigFunction('doc_layout_sample')]
    public function sample(?string $code = null, ?string $title = null, ?string $scope = null, ?EducationalCentre $centre = null): array
    {
        $centre = match ($scope) {
            'global' => null,
            'centre' => $centre ?? $this->tenant->getSelectedCentre(),
            default  => $this->tenant->getSelectedCentre(),
        };
        $today = $this->clock->now()->format('d/m/Y');

        $sample = [
            'centro'           => $centre?->getName() ?? $this->translator->trans('layout.sample.centre', [], 'forms'),
            'localidad'        => $centre?->getCity() ?? $this->translator->trans('layout.sample.city', [], 'forms'),
            'codigo'           => $code !== null && $code !== '' ? $code : 'MD850211',
            'titulo'           => $title !== null && $title !== '' ? $title : $this->translator->trans('layout.sample.title', [], 'forms'),
            'revision'         => '2',
            'fecha_revision'   => $today,
            'fecha_aprobacion' => $today,
            'preparado_por'    => $this->translator->trans('layout.sample.prepared_by', [], 'forms'),
            'revisado_por'     => $this->translator->trans('layout.sample.checked_by', [], 'forms'),
            'fecha_revisado'   => $today,
            'aprobado_por'     => $this->translator->trans('layout.sample.approved_by', [], 'forms'),
            'fecha_aprobacion_entrega'   => $today,
            'pagina'           => '1',
            'paginas'          => '3',
            'logo'             => '',
            'logo2'            => '',
        ];
        foreach (['1' => 'logo', '2' => 'logo2'] as $slot => $token) {
            $sample[$token] = $this->logoUrl((string) $slot, $centre, $scope === 'global');
        }

        // Every token has an entry (the preview replaces what it knows and leaves the rest).
        return array_intersect_key($sample, array_flip(FormLayout::TOKENS));
    }

    /** The address of a logo as the documents would show it, '' when there is none (rather than a broken image). */
    private function logoUrl(string $slot, ?EducationalCentre $centre, bool $platform): string
    {
        $key = SettingImageController::LOGOS[$slot];
        if ($platform) {
            $value = $this->settings->getGlobal($key);

            return is_string($value) && $value !== '' ? $this->urls->generate('app_settings_image_view', ['scope' => 'global', 'key' => $key]) : '';
        }
        if ($centre === null || $this->settings->getFileForCentre($key, $centre) === null) {
            return '';
        }

        return $this->urls->generate('app_centre_logo', ['slot' => $slot, 'centre' => $centre->getId()->toRfc4122()]);
    }
}
