<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ApprovalStep;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\PendingReviewGroup;
use App\Repository\ApprovalStepRepository;
use App\Repository\DocumentRevisionRepository;
use App\Repository\FolderRepository;
use App\Repository\FormModelRepository;
use App\Service\Approval\ApprovalCircuit;

/**
 * Document revisions awaiting a decision that is *personally* a given teacher's to make — the step of their circuit whose turn it is
 * asks for something they hold — for the notification bell, the dashboard and the review queue. Deliberately narrower than
 * ApprovalCircuit::canDecide(): whoever manages a folder may decide anything in it, but would otherwise be flooded with every pending
 * revision of the centre. See allPendingForCentre() for the separate, admin-only "everything" view.
 */
final class PendingReviewFinder
{
    public function __construct(
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentTreeAccessChecker $access,
        private readonly FolderRepository $folders,
        private readonly FormModelRepository $models,
        private readonly ApprovalStepRepository $steps,
        private readonly ApprovalCircuit $circuit,
    ) {}

    /** @return list<DocumentRevision> oldest pending first, personally the teacher's own to decide */
    public function forTeacher(Teacher $teacher, EducationalCentre $centre): array
    {
        return array_values(array_filter($this->allPendingForCentre($centre), function (DocumentRevision $revision) use ($teacher): bool {
            $step = $revision->getCurrentStep();

            return $step !== null && $this->circuit->holdsStep($teacher, $step);
        }));
    }

    /**
     * Whether the teacher holds a step of the circuit of at least one folder in the centre — or of something already under way (the
     * circuit of a model, «Revisado por») —, regardless of whether it is their turn: distinguishes "nothing applies to me" from "I'm
     * done" for the dashboard widget, since forTeacher() alone returning an empty list can mean either.
     */
    public function hasReviewAccess(Teacher $teacher, EducationalCentre $centre): bool
    {
        foreach ($this->folders->findAllByCentreWithApprovers($centre) as $folder) {
            if ($this->access->isInCircuit($teacher, $folder)) {
                return true;
            }
        }

        return array_any($this->steps->findOpenByCentre($centre), fn (ApprovalStep $step): bool => $this->circuit->holdsStep($teacher, $step));
    }

    /**
     * Every revision pending review in the centre, regardless of who personally holds the review
     * profile — feeds the admin/quality-manager-only «Pendiente de aprobar en el centro» dashboard
     * section, never the notification bell.
     *
     * Submissions of a hidden activity (see Activity::isHidden()) don't count anywhere here.
     *
     * @return list<DocumentRevision> oldest pending first
     */
    public function allPendingForCentre(EducationalCentre $centre): array
    {
        $revisions = array_values(array_filter(
            $this->revisions->findPendingReviewByCentre($centre),
            static fn (DocumentRevision $revision): bool => $revision->getDocument()->getFolder()->getActivity()?->isHidden() !== true,
        ));
        $this->steps->preload($revisions);

        return $revisions;
    }

    /**
     * $revisions (oldest pending first) as lines to show: every submission of the same activity
     * in one group, in the place of its oldest one; any other document on its own line.
     *
     * @param list<DocumentRevision> $revisions
     *
     * @return list<PendingReviewGroup>
     */
    public function group(array $revisions): array
    {
        // A model's new revision is not a delivery: it is said apart (a model lives in a folder of its own, never an activity's).
        $models = $this->models->documentIdsWithModel(array_map(static fn (DocumentRevision $r) => $r->getDocument(), $revisions));

        /** @var array<string, array{activity: ?Activity, revisions: non-empty-list<DocumentRevision>}> $groups */
        $groups = [];
        foreach ($revisions as $index => $revision) {
            $activity = $revision->getDocument()->getFolder()->getActivity();
            $key      = $activity === null ? 'document-' . $index : 'activity-' . $activity->getId()->toRfc4122();
            if (isset($groups[$key])) {
                $groups[$key]['revisions'][] = $revision;
            } else {
                $groups[$key] = ['activity' => $activity, 'revisions' => [$revision]];
            }
        }

        return array_values(array_map(
            static fn (array $group): PendingReviewGroup => new PendingReviewGroup(
                $group['activity'],
                $group['revisions'],
                $group['activity'] === null && isset($models[$group['revisions'][0]->getDocument()->getId()->toRfc4122()]),
            ),
            $groups,
        ));
    }
}
