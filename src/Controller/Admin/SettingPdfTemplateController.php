<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Entity\CentreSettingValue;
use App\Entity\EducationalCentre;
use App\Entity\GlobalSettingValue;
use App\Entity\SettingDefinition;
use App\Entity\SettingFile;
use App\Entity\SettingType;
use App\Repository\CentreSettingValueRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\GlobalSettingValueRepository;
use App\Repository\SettingDefinitionRepository;
use App\Repository\SettingFileRepository;
use App\Service\AppSettings;
use App\Service\AttachmentDownloadResponder;
use App\Service\PdfTemplateValidationError;
use App\Service\PdfTemplateValidator;
use App\Service\SettingFileGarbageCollector;
use App\Service\SettingsManager;
use App\Service\TenantContext;
use App\Service\UploadLimits;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The PDF templates of the reports (settings of type pdf): upload, download and delete the one of a level — the platform's
 * (`global`, for its administrators: the default of every centre) or a centre's (`centre`: the one on the settings screen, see
 * SettingLevelTrait). Before, every action worked on the centre selected in the session: the platform's own template could not be
 * set from the global settings (it went to that centre), nor seen there.
 */
#[Route('/ajustes/plantillas-pdf/{scope}/{key}', requirements: ['scope' => 'global|centre'])]
class SettingPdfTemplateController extends AbstractController
{
    use TranslatorTrait;
    use SettingLevelTrait;

    /** Settings whose expected orientation is landscape; the rest are validated as portrait. */
    private const LANDSCAPE_KEYS = ['reports.pdf_template_landscape'];

    public function __construct(
        protected readonly TranslatorInterface $translator,
        private readonly SettingDefinitionRepository $definitions,
        private readonly GlobalSettingValueRepository $globalValues,
        private readonly CentreSettingValueRepository $centreValues,
        private readonly SettingFileRepository $files,
        private readonly SettingFileGarbageCollector $garbageCollector,
        private readonly PdfTemplateValidator $validator,
        private readonly AttachmentDownloadResponder $downloadResponder,
        private readonly AppSettings $appSettings,
        private readonly SettingsManager $settings,
        private readonly EntityManagerInterface $em,
        private readonly UploadLimits $uploadLimits,
        private readonly TenantContext $tenant,
        private readonly EducationalCentreRepository $centres,
    ) {}

    #[Route('/subir', name: 'app_settings_pdf_template_upload', methods: ['POST'])]
    public function upload(string $scope, string $key, Request $request): Response
    {
        $centre     = $this->settingCentre($scope, $request);
        $definition = $this->requireDefinition($key);

        if (!$this->isCsrfTokenValid('settings_pdf_template_' . $key, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($this->settings->isLockedByParent($scope, $key, $centre)) {
            throw $this->createAccessDeniedException();
        }

        $file    = $request->files->get('file');
        $problem = $this->uploadLimits->fileProblem($file);
        if ($problem !== null) {
            $this->addFlash('error', $problem);

            return $this->backToSettings($centre);
        }

        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', $this->t('settings.pdf_template.error.no_file'));

            return $this->backToSettings($centre);
        }

        if (($file->getMimeType() ?? 'application/octet-stream') !== 'application/pdf') {
            $this->addFlash('error', $this->t('settings.pdf_template.error.invalid_type'));

            return $this->backToSettings($centre);
        }

        $content = (string) file_get_contents($file->getPathname());

        $validationError = $this->validator->validate($content, $this->expectedOrientationFor($key));
        if ($validationError !== null) {
            $this->addFlash('error', $this->t($this->validationErrorTranslationKey($validationError)));

            return $this->backToSettings($centre);
        }

        $this->storeTemplate($definition, $centre, $content, $file->getClientOriginalName());

        $this->addFlash('success', $this->t('settings.pdf_template.flash.uploaded'));

        return $this->backToSettings($centre);
    }

    #[Route('/eliminar', name: 'app_settings_pdf_template_delete', methods: ['POST'])]
    public function delete(string $scope, string $key, Request $request): Response
    {
        $centre     = $this->settingCentre($scope, $request);
        $definition = $this->requireDefinition($key);

        if (!$this->isCsrfTokenValid('settings_pdf_template_delete_' . $key, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($this->settings->isLockedByParent($scope, $key, $centre)) {
            throw $this->createAccessDeniedException();
        }

        $value = $this->valueAt($definition, $centre);
        if ($value !== null) {
            $file = $value->getFile();
            $this->em->remove($value);
            $this->em->flush();

            if ($file !== null) {
                $this->garbageCollector->deleteIfOrphaned($file);
            }

            $this->appSettings->invalidate();
            $this->addFlash('success', $this->t('settings.pdf_template.flash.deleted'));
        }

        return $this->backToSettings($centre);
    }

    #[Route('/descargar', name: 'app_settings_pdf_template_download', methods: ['GET'])]
    public function download(string $scope, string $key, Request $request): Response
    {
        $centre     = $this->settingCentre($scope, $request);
        $definition = $this->requireDefinition($key);

        $value = $this->valueAt($definition, $centre);
        $file  = $value?->getFile();
        if ($value === null || $file === null) {
            throw $this->createNotFoundException();
        }

        return $this->downloadResponder->respond($file->getContent(), $file->getMimeType(), $value->getValue());
    }

    /** The template stored at that level: the platform's (no centre) or the centre's. */
    private function valueAt(SettingDefinition $definition, ?EducationalCentre $centre): GlobalSettingValue|CentreSettingValue|null
    {
        return $centre === null ? $this->globalValues->findByDefinition($definition) : $this->centreValues->findByDefinitionAndCentre($definition, $centre);
    }

    private function storeTemplate(SettingDefinition $definition, ?EducationalCentre $centre, string $content, string $filename): void
    {
        $hash        = hash('sha256', $content);
        $settingFile = $this->files->findByHash($hash);
        if ($settingFile === null) {
            $settingFile = new SettingFile($hash, $content, 'application/pdf', strlen($content));
            $this->em->persist($settingFile);
        }

        $value   = $this->valueAt($definition, $centre);
        $oldFile = $value?->getFile();

        if ($value === null) {
            $value = $centre === null
                ? (new GlobalSettingValue())->setDefinition($definition)
                : (new CentreSettingValue())->setDefinition($definition)->setCentre($centre);
        }
        $value->setValue($filename)->setFile($settingFile);
        $this->em->persist($value);
        $this->em->flush();

        if ($oldFile !== null && $oldFile !== $settingFile) {
            $this->garbageCollector->deleteIfOrphaned($oldFile);
        }

        $this->appSettings->invalidate();
    }

    private function requireDefinition(string $key): SettingDefinition
    {
        $definition = $this->definitions->findOneBy(['key' => $key]);
        if ($definition === null || $definition->getType() !== SettingType::Pdf) {
            throw $this->createNotFoundException();
        }

        return $definition;
    }

    /** @return 'P'|'L' */
    private function expectedOrientationFor(string $key): string
    {
        return in_array($key, self::LANDSCAPE_KEYS, true) ? 'L' : 'P';
    }

    private function validationErrorTranslationKey(PdfTemplateValidationError $error): string
    {
        return match ($error) {
            PdfTemplateValidationError::InvalidPdf => 'settings.pdf_template.error.invalid_pdf',
            PdfTemplateValidationError::MultiPage => 'settings.pdf_template.error.multi_page',
            PdfTemplateValidationError::WrongOrientation => 'settings.pdf_template.error.wrong_orientation',
        };
    }

    private function translationDomain(): string
    {
        return 'settings';
    }
}
