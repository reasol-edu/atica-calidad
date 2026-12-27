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
     * The substitutions going on, to mark them on the rows: who replaces each teacher and whom each one replaces. In the active year,
     * all those of the centre: version 2.24 did not end them with their year, and one left open then still has to be ended.
     *
     * `orphans` are those of teachers no longer in the year: they have no row, so they are managed from the substitute's. `unlisted`,
     * those of which neither teacher is in the year (only one of those left open by version 2.24).
     *
     * @return array{replaced: array<string, TeacherSubstitution>, substitutes: array<string, list<TeacherSubstitution>>, orphans: array<string, list<TeacherSubstitution>>, unlisted: list<TeacherSubstitution>} by teacher id
     */
    public function getSubstitutions(): array
    {
        $result = ['replaced' => [], 'substitutes' => [], 'orphans' => [], 'unlisted' => []];
        $year   = $this->tenantContext->getViewYear($this->centre);
        if ($year === null) {
            return $result;
        }

        $open = $year === $this->centre->getActiveAcademicYear()
            ? $this->substitutions->findOpenByCentre($this->centre)
            : array_filter($this->substitutions->findByAcademicYear($year), static fn (TeacherSubstitution $s): bool => $s->isOpen());
        $inYear = $open !== [] ? $this->teachers->findIdsByAcademicYear($year) : [];
        foreach ($open as $substitution) {
            $replaced   = $substitution->getReplaced()->getId()->toRfc4122();
            $substitute = $substitution->getSubstitute()->getId()->toRfc4122();

            $result['replaced'][$replaced]        = $substitution;
            $result['substitutes'][$substitute][] = $substitution;
            if (!isset($inYear[$replaced])) {
                if (isset($inYear[$substitute])) {
                    $result['orphans'][$substitute][] = $substitution;
                } else {
                    $result['unlisted'][] = $substitution;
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
