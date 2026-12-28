<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Controller\TranslatorTrait;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Repository\TeacherRepository;
use App\Security\Voter\EducationalCentreVoter;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Who holds the positions that give access to the whole quality system: quality manager and internal auditor. Named by the
 * management team only (EducationalCentreVoter::SECTION); the form is on top of «Quién hace qué» (SpecificProfileAssignmentController).
 */
#[Route('/centro/{centreId}/perfiles')]
class CentreProfileController extends AbstractController
{
    use TranslatorTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly TeacherRepository $teachers,
        private readonly TranslatorInterface $translator,
    ) {}

    /** The old page of these positions, in saved links: they are now on top of «Quién hace qué». */
    #[Route('', name: 'app_centre_profiles_index', methods: ['GET'])]
    public function index(string $centreId): Response
    {
        return $this->redirectToPeople($this->requireCentre($centreId));
    }

    #[Route('', name: 'app_centre_profiles_save', methods: ['POST'])]
    public function save(string $centreId, Request $request): Response
    {
        $centre = $this->requireCentre($centreId);

        if (!$this->isCsrfTokenValid('edit_centre_profiles_' . $centreId, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $qualityManagers  = $this->eligibleTeachers($centre, $this->submittedIds($request, 'quality_managers'), $centre->getQualityManagers()->toArray());
        $internalAuditors = $this->eligibleTeachers($centre, $this->submittedIds($request, 'internal_auditors'), $centre->getInternalAuditors()->toArray());

        foreach ($centre->getQualityManagers()->toArray() as $teacher) {
            $centre->removeQualityManager($teacher);
        }
        foreach ($qualityManagers as $teacher) {
            $centre->addQualityManager($teacher);
        }

        foreach ($centre->getInternalAuditors()->toArray() as $teacher) {
            $centre->removeInternalAuditor($teacher);
        }
        foreach ($internalAuditors as $teacher) {
            $centre->addInternalAuditor($teacher);
        }

        $this->em->flush();

        $this->addFlash('success', $this->t('centre_profiles.flash.saved'));

        return $this->redirectToPeople($centre);
    }

    private function redirectToPeople(EducationalCentre $centre): Response
    {
        return $this->redirectToRoute('app_responsibilities_assignments', ['centreId' => $centre->getId()]);
    }

    /**
     * The teachers of $ids who may hold a role in $centre: those who belong to it (the same rule as entering it,
     * EducationalCentreRepository::isAccessibleByTeacher()), or who already held the role. The picker only offers the centre's
     * teachers, but the ids come from the browser: one from another centre is ignored.
     *
     * @param list<string> $ids
     * @param Teacher[]    $current
     *
     * @return list<Teacher>
     */
    private function eligibleTeachers(EducationalCentre $centre, array $ids, array $current): array
    {
        $currentIds = array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $current);
        $eligible   = [];
        foreach ($ids as $id) {
            $teacher = Uuid::isValid($id) ? $this->teachers->findById($id) : null;
            if ($teacher !== null && (in_array($id, $currentIds, true) || $this->centres->isAccessibleByTeacher($centre, $teacher))) {
                $eligible[] = $teacher;
            }
        }

        return $eligible;
    }

    /**
     * @return list<string>
     */
    private function submittedIds(Request $request, string $field): array
    {
        return array_values(array_filter(
            array_map(
                static fn (mixed $v): string => \is_string($v) ? $v : '',
                $request->request->all($field)
            ),
            static fn (string $v): bool => $v !== ''
        ));
    }

    private function requireCentre(string $centreId): EducationalCentre
    {
        $centre = $this->centres->findById($centreId);
        if ($centre === null) {
            throw $this->createNotFoundException();
        }

        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);

        return $centre;
    }
}
