<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\DocumentRevision;
use App\Entity\DocumentRevisionCheck;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\PendingReviewGroup;
use App\Repository\DocumentRevisionCheckRepository;
use App\Repository\DocumentRevisionRepository;
use App\Repository\FolderRepository;
use App\Repository\FormModelRepository;
use App\Service\Writing\RevisionCheckers;

/**
 * Document revisions awaiting review that are *personally* a given teacher's own responsibility —
 * mirrors ActivityDashboardSummaryBuilder's role for activity deadlines, so the notification bell
 * can combine both into one queue. Deliberately narrower than
 * DocumentTreeAccessChecker::canReviewFolder(): an admin/quality manager who doesn't hold any
 * review profile themselves is entitled to review anything, but forTeacher()/hasReviewAccess() only
 * count what a review profile actually assigns them — the bell and the dashboard's personal widget
 * would otherwise flood an admin with every pending revision in the centre regardless of whether
 * it's theirs to act on. A revision that has to be checked first («Revisado por», DocumentRevisionCheck) is
 * only of the people of that profile until one of them does. See allPendingForCentre() for the separate, admin-only "everything" view.
 */
final class PendingReviewFinder
{
    public function __construct(
        private readonly DocumentRevisionRepository $revisions,
        private readonly DocumentTreeAccessChecker $access,
        private readonly FolderRepository $folders,
        private readonly FormModelRepository $models,
        private readonly DocumentRevisionCheckRepository $checks,
        private readonly RevisionCheckers $checkers,
    ) {}

    /** @return list<DocumentRevision> oldest pending first, personally the teacher's own to review */
    public function forTeacher(Teacher $teacher, EducationalCentre $centre): array
    {
        $reviewable = [];
        $checks     = $this->openChecks($centre);
        foreach ($this->allPendingForCentre($centre) as $revision) {
            $check = $checks[$revision->getId()->toRfc4122()] ?? null;
            $mine  = $check === null
                ? $this->access->holdsReviewProfile($teacher, $revision->getDocument()->getFolder())
                : $this->isTheirs($teacher, $check);
            if ($mine) {
                $reviewable[] = $revision;
            }
        }

        return $reviewable;
    }

    /**
     * The checks somebody still has to make in the centre.
     *
     * @return array<string, DocumentRevisionCheck> by the revision's id (RFC 4122)
     */
    public function openChecks(EducationalCentre $centre): array
    {
        return $this->checks->findOpenByCentre($centre);
    }

    private function isTheirs(Teacher $teacher, DocumentRevisionCheck $check): bool
    {
        return $check->isOpen() && $this->checkers->includes($check, $teacher);
    }

    /**
     * Whether the teacher personally holds a review profile on at least one folder in the centre
     * — or has been asked to check something —, regardless of whether anything is currently pending — distinguishes "nothing applies to me"
     * from "I'm done" for the dashboard widget, since forTeacher() alone returning an empty list
     * can mean either.
     */
    public function hasReviewAccess(Teacher $teacher, EducationalCentre $centre): bool
    {
        foreach ($this->folders->findAllByCentreWithReviewProfiles($centre) as $folder) {
            if ($this->access->holdsReviewProfile($teacher, $folder)) {
                return true;
            }
        }

        return array_any($this->openChecks($centre), fn (DocumentRevisionCheck $check): bool => $this->isTheirs($teacher, $check));
    }

    /**
     * Every revision pending review in the centre, regardless of who personally holds the review
     * profile — feeds the admin/quality-manager-only "Todas las revisiones pendientes" dashboard
     * section, never the notification bell.
     *
     * Submissions of a hidden activity (see Activity::isHidden()) don't count anywhere here.
     *
     * @return list<DocumentRevision> oldest pending first
     */
    public function allPendingForCentre(EducationalCentre $centre): array
    {
        return array_values(array_filter(
            $this->revisions->findPendingReviewByCentre($centre),
            static fn (DocumentRevision $revision): bool => $revision->getDocument()->getFolder()->getActivity()?->isHidden() !== true,
        ));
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
        $checks = $revisions === [] ? [] : $this->openChecks($revisions[0]->getDocument()->getFolder()->getEducationalCentre());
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
                $group['activity'] === null ? $checks[$group['revisions'][0]->getId()->toRfc4122()] ?? null : null,
            ),
            $groups,
        ));
    }
}
