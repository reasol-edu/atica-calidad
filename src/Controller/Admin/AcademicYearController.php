<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Repository\AcademicYearRepository;
use App\Repository\EducationalCentreRepository;
use App\Repository\TeacherSubstitutionRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\AcademicYearActivator;
use App\Service\TeacherReplacement;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/centro/{centreId}/cursos')]
class AcademicYearController extends AbstractController
{
    use TranslatorTrait;
    use YearActivationFlashTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly AcademicYearRepository $years,
        private readonly TranslatorInterface $translator,
        private readonly TeacherSubstitutionRepository $substitutions,
        private readonly TeacherReplacement $replacement,
        private readonly AcademicYearActivator $activator,
    ) {}

    #[Route('', name: 'app_centre_years_index')]
    public function index(string $centreId): Response
    {
        $centre   = $this->requireCentre($centreId);
        $years    = $this->years->findByCentreOrderedByName($centre);
        $contents = $this->years->countContentsByCentre($centre);

        // Not for the active one, which cannot be deleted: it is not asked about, it is told why.
        $deletions = [];
        foreach ($years as $year) {
            if ($centre->getActiveAcademicYear() !== $year) {
                $id             = $year->getId()->toRfc4122();
                $held           = $contents[$id] ?? [];
                $deletions[$id] = ['losses' => $this->describeLosses($held), 'seen' => $this->fingerprint($held)];
            }
        }

        return $this->render('admin/academic_year/index.html.twig', [
            'centre'    => $centre,
            'years'     => $years,
            'deletions' => $deletions,
            // They will end when another year is activated: it is said before.
            'openSubstitutions' => \count($this->substitutions->findOpenByCentre($centre)),
        ]);
    }

    #[Route('/nuevo', name: 'app_centre_years_add', methods: ['POST'])]
    public function add(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);

        if (!$this->isCsrfTokenValid('add_year_' . $centreId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $name = trim($request->request->getString('name'));

        if ($name === '') {
            $this->addFlash('error', $this->t('year.flash.name_required'));
        } else {
            $year = (new AcademicYear())
                ->setName($name)
                ->setEducationalCentre($centre);

            $this->em->persist($year);
            $this->em->flush();

            $this->addFlash('success', $this->t('year.flash.added'));
        }

        return $this->redirectToRoute('app_centre_years_index', ['centreId' => $centreId]);
    }

    #[Route('/{yearId}/editar', name: 'app_centre_years_edit')]
    public function edit(string $centreId, string $yearId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);

        $year = $this->years->findByCentreAndId($centre, $yearId);
        if ($year === null) {
            throw $this->createNotFoundException();
        }

        $errors = [];

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('edit_year_' . $yearId, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }

            $name = trim($request->request->getString('name'));

            if ($name === '') {
                $errors['name'] = $this->t('year.error.name_required');
            } else {
                $year->setName($name);
                $this->em->flush();

                $this->addFlash('success', $this->t('year.flash.saved'));

                return $this->redirectToRoute('app_centre_years_index', ['centreId' => $centreId]);
            }
        }

        return $this->render('admin/academic_year/edit.html.twig', [
            'centre' => $centre,
            'year'   => $year,
            'errors' => $errors,
        ]);
    }

    #[Route('/{yearId}/eliminar', name: 'app_centre_years_delete', methods: ['POST'])]
    public function delete(string $centreId, string $yearId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);

        if (!$this->isCsrfTokenValid('delete_year_' . $yearId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $year = $this->years->findByCentreAndId($centre, $yearId);
        if ($year === null) {
            throw $this->createNotFoundException();
        }

        $held = $this->years->countContentsByCentre($centre)[$year->getId()->toRfc4122()] ?? [];
        if ($centre->getActiveAcademicYear() === $year) {
            $this->addFlash('error', $this->t('year.flash.delete_active_error'));
        } elseif ($request->request->getString('seen') !== $this->fingerprint($held)) {
            // What was accepted in the dialog is no longer what would be deleted: ask again with what there is now.
            $this->addFlash('error', $this->translator->trans('year.flash.delete_changed', ['%name%' => $year->getName()], 'admin'));
        } else {
            $user = $this->getUser();
            $this->em->wrapInTransaction(function () use ($centre, $year, $user): void {
                // One left open by an earlier version, which did not end them with the year: the record of what has to be taken away
                // from the substitute would be deleted with it.
                foreach ($this->substitutions->findOpenByCentre($centre) as $substitution) {
                    if ($substitution->getAcademicYear() === $year) {
                        $this->replacement->end($substitution->getReplaced(), $year, $user instanceof Teacher ? $user : null);
                        $this->em->flush();
                    }
                }
                $this->years->deleteCalendarOf($year);
                $this->em->remove($year);
            });
            $this->addFlash('success', $this->t('year.flash.deleted'));
        }

        return $this->redirectToRoute('app_centre_years_index', ['centreId' => $centreId]);
    }

    #[Route('/{yearId}/activar', name: 'app_centre_years_activate', methods: ['POST'])]
    public function activate(string $centreId, string $yearId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);

        if (!$this->isCsrfTokenValid('activate_year_' . $yearId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $year = $this->years->findByCentreAndId($centre, $yearId);
        if ($year === null) {
            throw $this->createNotFoundException();
        }

        $user = $this->getUser();
        $this->flashActivation($this->activator->activate($centre, $year, $user instanceof Teacher ? $user : null));

        return $this->redirectToRoute('app_centre_years_index', ['centreId' => $centreId]);
    }

    /**
     * What deleting a year takes with it, one text per kind.
     *
     * @param array<string, int> $held a year of {@see AcademicYearRepository::countContentsByCentre()}
     *
     * @return list<string>
     */
    private function describeLosses(array $held): array
    {
        $losses = [];
        foreach ($held as $kind => $count) {
            $losses[] = $this->translator->trans('years.losses.' . $kind, ['%count%' => $count], 'admin');
        }

        return $losses;
    }

    /** @param array<string, int> $held */
    private function fingerprint(array $held): string
    {
        return json_encode($held, \JSON_THROW_ON_ERROR);
    }

    private function requireCentre(string $centreId): EducationalCentre
    {
        $centre = $this->centres->findByIdWithActiveYear($centreId);
        if ($centre === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        return $centre;
    }
}
