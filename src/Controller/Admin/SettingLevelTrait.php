<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\EducationalCentre;
use App\Repository\EducationalCentreRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\TenantContext;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * The level a setting of type file (a logo, a PDF template) is uploaded to, shown from or deleted at: the platform's (`global`, for
 * its administrators) or a centre's (`centre`). The centre is the one of the settings screen the request comes from — sent as
 * `centre` (a form field or the query) —, not necessarily the one selected in the session: a manager of several centres edits one
 * while another is selected, and the file must go to the one on screen (as SettingsComponent does with its other settings). Without
 * it, the selected one.
 *
 * Needs `$centres` (EducationalCentreRepository) and `$tenant` (TenantContext) on the controller.
 */
trait SettingLevelTrait
{
    /** Null for the platform's level; the centre otherwise, which the person must manage (403 if not, 404 if it does not exist). */
    private function settingCentre(string $scope, Request $request): ?EducationalCentre
    {
        if ($scope === 'global') {
            $this->denyAccessUnlessGranted('ROLE_ADMIN');

            return null;
        }

        $id     = $request->request->getString('centre', $request->query->getString('centre'));
        $centre = match (true) {
            $id === ''          => $this->tenant->getSelectedCentre() ?? throw $this->createAccessDeniedException(),
            Uuid::isValid($id)  => $this->centres->findById($id) ?? throw $this->createNotFoundException(),
            default             => throw $this->createNotFoundException(),
        };
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        return $centre;
    }

    /** Back to the settings screen of that level. */
    private function backToSettings(?EducationalCentre $centre): RedirectResponse
    {
        return $centre === null
            ? $this->redirectToRoute('app_admin_settings')
            : $this->redirectToRoute('app_centre_settings', ['centreId' => $centre->getId()->toRfc4122()]);
    }
}
