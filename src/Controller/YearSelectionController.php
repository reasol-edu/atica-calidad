<?php

declare(strict_types=1);

namespace App\Controller;

use App\Attribute\CurrentCentre;
use App\Entity\EducationalCentre;
use App\Repository\AcademicYearRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\TenantContext;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_TEACHER')]
class YearSelectionController extends AbstractController
{
    public function __construct(
        private readonly TenantContext $tenantContext,
        private readonly AcademicYearRepository $years,
    ) {}

    #[Route('/curso/año', name: 'app_select_year_page')]
    public function page(Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        $returnTo = $request->query->getString('return_to');
        $returnTo = self::isLocalPath($returnTo) ? $returnTo : '/';

        return $this->render('year_selection/index.html.twig', [
            'centre'      => $centre,
            'years'       => $this->years->findByCentreOrderedByName($centre),
            'active_year' => $centre->getActiveAcademicYear(),
            'view_year'   => $this->tenantContext->getViewYear($centre),
            'return_to'   => $returnTo,
        ]);
    }

    #[Route('/curso/año/{id}', name: 'app_select_year', methods: ['POST'],
        requirements: ['id' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])]
    public function select(string $id, Request $request, #[CurrentCentre] EducationalCentre $centre): Response
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        if (!$this->isCsrfTokenValid('select_year_' . $id, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $year = $this->years->findByCentreAndId($centre, $id);
        if ($year === null) {
            throw $this->createNotFoundException();
        }

        // Switching to the active year is the same as resetting
        $activeYear = $centre->getActiveAcademicYear();
        if ($activeYear !== null && $year->getId()->toRfc4122() === $activeYear->getId()->toRfc4122()) {
            $this->tenantContext->clearYear();
        } else {
            $this->tenantContext->selectYear($year);
        }

        return $this->redirect($this->resolveReturnTo($request));
    }

    #[Route('/curso/año/activo', name: 'app_reset_year', methods: ['POST'])]
    public function reset(Request $request): Response
    {
        $centre = $this->tenantContext->getSelectedCentre();
        if ($centre !== null) {
            $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);
        }

        if (!$this->isCsrfTokenValid('reset_year', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $this->tenantContext->clearYear();

        return $this->redirect($this->resolveReturnTo($request));
    }

    private function resolveReturnTo(Request $request): string
    {
        $returnTo = $request->request->getString('_return_to');

        return self::isLocalPath($returnTo) ? $returnTo : $this->generateUrl('app_dashboard');
    }

    /**
     * Only a same-origin path is followed, or offered in «Volver» (where "javascript:…" would run code). "//host" and "/\host" also
     * start with "/", but browsers resolve them to another host (protocol-relative); and they strip tabs/newlines from a URL before
     * resolving it, so "/\t/host" would collapse into "//host" as well.
     */
    private static function isLocalPath(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])#', $path) === 1 && preg_match('/[\x00-\x1F\x7F]/', $path) !== 1;
    }
}
