<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityDashboardSummary;
use App\Model\AgendaEntry;
use App\Model\AgendaLine;
use App\Repository\ActivityRepository;
use App\Service\ActivityDashboardSummaryBuilder;
use App\Service\OwnCompletionManager;
use App\Service\TeacherAgendaBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use App\Security\Voter\EducationalCentreVoter;
use App\Twig\Components\Concerns\AuthorizedOnEveryRequest;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Home dashboard widget, "Tus próximos pasos": everything the current teacher can act on right now
 * (the most urgent lines first, the rest on request), plus one line of overall progress (see
 * ActivityDashboardSummaryBuilder; statuses from ActivityObligationFinder, like every other
 * screen). The full list and the totals by status live in "Mis actividades". Each line links out to
 * where it's done; a manual activity can also be ticked off right here (markDone()).
 */
#[AsLiveComponent]
class DashboardActivitySummaryComponent extends AbstractController
{
    use ComponentToolsTrait;
    use DefaultActionTrait;
    use AuthorizedOnEveryRequest;
    use MarksActivitiesDoneTrait;

    #[LiveProp]
    public EducationalCentre $centre;

    /** Lines of the agenda listed until the teacher asks for all of them (showAll()). */
    public const int MAX_AGENDA = 8;

    #[LiveProp]
    public bool $allShown = false;

    public function __construct(
        private readonly ActivityDashboardSummaryBuilder $builder,
        private readonly TeacherAgendaBuilder $agenda,
        private readonly OwnCompletionManager $ownCompletions,
        private readonly ActivityRepository $activities,
        private readonly TranslatorInterface $translator,
    ) {}

    protected function authorize(): void
    {
        $this->denyAccessUnlessGranted(EducationalCentreVoter::MEMBER, $this->centre);
    }

    public function mount(EducationalCentre $centre): void
    {
        $this->centre = $centre;
        $this->authorize();
    }

    #[LiveAction]
    public function showAll(): void
    {
        $this->allShown = true;
    }

    public function getSummary(): ActivityDashboardSummary
    {
        return $this->builder->build($this->teacher(), $this->centre);
    }

    /**
     * What to do now, activities, "Mejora continua" tasks and documents to read in one list
     * (TeacherAgendaBuilder): the first MAX_AGENDA lines, or all of them once asked for (an activity owed several times is one line), how many more things to do there are, how many of all are overdue, and
     * whether any is a task (to link to the quality hub).
     *
     * @return array{lines: list<AgendaLine>, hidden: int, overdue: int, hasTasks: bool}
     */
    public function getAgenda(): array
    {
        $all = $this->agenda->build($this->teacher(), $this->centre);

        $lines = \array_slice(AgendaLine::fold($all), 0, $this->allShown ? null : self::MAX_AGENDA);

        return [
            'lines'    => $lines,
            'hidden'   => \count($all) - array_sum(array_map(static fn (AgendaLine $l): int => $l->count(), $lines)),
            'overdue'  => \count(array_filter($all, static fn (AgendaEntry $e): bool => $e->bucket === AgendaEntry::OVERDUE)),
            'hasTasks' => array_filter($all, static fn (AgendaEntry $e): bool => $e->task !== null) !== [],
        ];
    }

    private function teacher(): Teacher
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
