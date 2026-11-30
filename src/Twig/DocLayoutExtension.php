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
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** The sample data the header and footer editors show their preview with. */
final class DocLayoutExtension extends AbstractExtension
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly UrlGeneratorInterface $urls,
        private readonly ClockInterface $clock,
        private readonly AppSettingsInterface $settings,
    ) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('doc_layout_sample', $this->sample(...))];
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
    public function sample(?string $code = null, ?string $title = null, ?string $scope = null, ?EducationalCentre $centre = null): array
    {
        $centre = match ($scope) {
            'global' => null,
            'centre' => $centre ?? $this->tenant->getSelectedCentre(),
            default  => $this->tenant->getSelectedCentre(),
        };
        $today = $this->clock->now()->format('d/m/Y');

        $sample = [
            'centro'           => $centre?->getName() ?? 'IES Nombre del centro',
            'localidad'        => $centre?->getCity() ?? 'Localidad',
            'codigo'           => $code !== null && $code !== '' ? $code : 'MD850211',
            'titulo'           => $title !== null && $title !== '' ? $title : 'Título del modelo',
            'revision'         => '2',
            'fecha_revision'   => $today,
            'fecha_aprobacion' => $today,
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
