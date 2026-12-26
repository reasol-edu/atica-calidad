<?php

declare(strict_types=1);

namespace App\Twig\Components\Admin;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Pagination\Paginator;
use App\Repository\TeacherRepository;
use App\Repository\TeacherSubstitutionRepository;
use App\Security\Voter\EducationalCentreVoter;
use App\Service\AppSettingsInterface;
use App\Service\TenantContext;
use App\Twig\Components\PaginatedListTrait;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent]
class TeacherCentreListComponent extends AbstractController
{
    use AuthorizedOnEveryRequest;
    use DefaultActionTrait;
    use PaginatedListTrait;

    #[LiveProp]
    public EducationalCentre $centre;

    #[LiveProp(writable: true, url: true)]
    public string $search = '';

    public function __construct(
        private readonly TeacherRepository $teachers,
        private readonly TeacherSubstitutionRepository $substitutions,
        private readonly TenantContext $tenantContext,
        private readonly AppSettingsInterface $appSettings,
    ) {}

    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $this->centre);
    }

    public function mount(EducationalCentre $centre): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::SECTION, $centre);
        $this->centre = $centre;
    }

    /**
     * The substitutions going on, to mark them on the rows: who replaces each teacher and whom each one replaces.
     *
     * `orphans` are those of teachers no longer in the year: they have no row, so they are ended from the substitute's.
     *
     * @return array{replaced: array<string, TeacherSubstitution>, substitutes: array<string, list<TeacherSubstitution>>, orphans: array<string, list<TeacherSubstitution>>} by teacher id
     */
    public function getSubstitutions(): array
    {
        $result = ['replaced' => [], 'substitutes' => [], 'orphans' => []];
        $year   = $this->tenantContext->getViewYear($this->centre);
        foreach ($year !== null ? $this->substitutions->findByAcademicYear($year) : [] as $substitution) {
            if ($substitution->isOpen()) {
                $result['replaced'][$substitution->getReplaced()->getId()->toRfc4122()]        = $substitution;
                $result['substitutes'][$substitution->getSubstitute()->getId()->toRfc4122()][] = $substitution;
                if (!$substitution->getAcademicYear()->getTeachers()->contains($substitution->getReplaced())) {
                    $result['orphans'][$substitution->getSubstitute()->getId()->toRfc4122()][] = $substitution;
                }
            }
        }

        return $result;
    }

    /** @return Paginator<Teacher> */
    public function getPagination(): Paginator
    {
        $year = $this->tenantContext->getViewYear($this->centre);
        if ($year === null) {
            return Paginator::fromQuery($this->teachers->findNoneQuery(), 1, $this->pageSize());
        }

        return $this->paginate(
            $this->teachers->createByAcademicYearFilteredQuery(
                $year,
                trim($this->search),
            ),
        );
    }
}
