<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\Document;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityObligationStatus;
use App\Model\ActivityWindow;
use App\Repository\ActivityRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Every activity obligation a teacher owns, and where each one stands (ActivityObligationStatus)
 * — the one place that decides it, shared by the dashboard, "Mis actividades", the "Todas" cards,
 * the notification bell and the reminder emails, so they can never disagree.
 *
 * An obligation's status combines three things: whether it's completed, the state of its own
 * submissions (for an activity with a folder: missing, rejected, waiting for approval, accepted)
 * and the activity's window for this teacher (not open yet, open, late, closed — see
 * ActivityWindowChecker). A submission waiting for approval is someone else's move, so it's never
 * shown (or reminded about) as overdue.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class ActivityObligationFinder implements ResetInterface
{
    /**
     * A page asks for the same teacher's obligations several times (the dashboard's progress, its
     * list, the bell): kept for the request, dropped by any flush (a completion or an upload changes
     * them) and by reset().
     *
     * @var array<string, list<ActivityDashboardItem>>
     */
    private array $forTeacherMemo = [];

    /**
     * The slots of each activity grouped by who owes them (ownerSlots()), with what they were built from.
     *
     * @var array<string, array{stamp: string, groups: array<string, list<\App\Model\ActivitySubmissionSlot>>}>
     */
    private array $slotsByOwner = [];

    public function postFlush(): void
    {
        $this->reset();
    }

    public function reset(): void
    {
        $this->forTeacherMemo = [];
        $this->slotsByOwner   = [];
    }

    private const string SUBMISSION_MISSING   = 'missing';
    private const string SUBMISSION_REJECTED  = 'rejected';
    private const string SUBMISSION_IN_REVIEW = 'in_review';
    private const string SUBMISSION_ACCEPTED  = 'accepted';

    public function __construct(
        private readonly ActivityRepository $activities,
        private readonly ActivityCompletionChecker $completion,
        private readonly ActivityWindowChecker $windows,
        private readonly ClockInterface $clock,
    ) {}

    /** @return list<ActivityDashboardItem> every obligation $teacher owns in $centre, in no particular order */
    public function forTeacher(Teacher $teacher, EducationalCentre $centre): array
    {
        return $this->forTeacherMemo[$teacher->getId()->toRfc4122() . '|' . $centre->getId()->toRfc4122()] ??= $this->computeForTeacher($teacher, $centre);
    }

    /** @return list<ActivityDashboardItem> */
    private function computeForTeacher(Teacher $teacher, EducationalCentre $centre): array
    {
        $activities = $this->activities->findAllByCentre($centre);
        $this->completion->preloadCompletions($activities);

        $items = [];
        foreach ($activities as $activity) {
            foreach ($this->forActivity($teacher, $activity) as $item) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * One item per owner row $teacher holds for $activity; empty if it isn't theirs. A list-backed
     * activity's owners already come split one per (profile, listItem, leaf) — see
     * ActivityCompletionChecker::getMyOwnedObligations() — so each leaf gets its own window here
     * too, resolving its own deadline override (Activity::getDeadlineOverride()) independently of
     * its siblings under the same upload row.
     *
     * @return list<ActivityDashboardItem>
     */
    public function forActivity(Teacher $teacher, Activity $activity): array
    {
        $owners = $this->completion->getMyOwnedObligations($teacher, $activity);
        if ($owners === []) {
            return [];
        }

        $categoryPath = $this->categoryPath($activity->getCategory());

        $items = [];
        foreach ($owners as $owner) {
            $window = $this->windows->for($activity, $teacher, $owner['deadlineItem'] ?? $owner['leaf']);
            $status  = $this->statusOf($activity, $owner, $window);
            $upload  = $status->isActionable() && !$window->blocked ? $this->uploadTarget($activity, $owner) : ['mode' => '', 'slotKey' => '', 'documentId' => ''];
            $items[] = new ActivityDashboardItem(
                $activity,
                $status,
                $categoryPath,
                $owner['label'],
                $window->endDate,
                $window->startDate,
                $window->graceUntil,
                $this->daysUntil($window->endDate),
                $owner['profile']?->getId()->toRfc4122() ?? '',
                $owner['listItem']?->getId()->toRfc4122() ?? '',
                $owner['leaf']?->getId()->toRfc4122() ?? '',
                !$activity->requiresSubmissions() && !$activity->isAutoComplete() && $status->isActionable() && !$window->blocked,
                self::slotKeyFor($activity, $owner, $status->isActionable()),
                $upload['mode'],
                $upload['slotKey'],
                $upload['documentId'],
                $owner['combination'] ?? '',
            );
        }

        return $items;
    }

    /**
     * The most urgent status among $teacher's own obligations for $activity (see
     * ActivityObligationStatus::urgency()) — so it only reads "completed" once all of them are.
     * Null when the activity isn't theirs at all.
     */
    public function worstStatusFor(Teacher $teacher, Activity $activity): ?ActivityObligationStatus
    {
        return $this->worstItemFor($teacher, $activity)?->status;
    }

    /**
     * The obligation behind worstStatusFor(): the most urgent of $teacher's own for $activity
     * (the first of equals), with its dates — for saying in words where it stands. Null when the
     * activity isn't theirs at all.
     */
    public function worstItemFor(Teacher $teacher, Activity $activity): ?ActivityDashboardItem
    {
        $worst = null;
        foreach ($this->forActivity($teacher, $activity) as $item) {
            if ($worst === null || $item->status->urgency() < $worst->status->urgency()) {
                $worst = $item;
            }
        }

        return $worst;
    }

    /**
     * The submission row to land on for an obligation still to do with files: its own slot key for
     * a by-profile owner (profile : subprofile : element : nobody [: combination]), "next" for an individual one,
     * who may have several rows (its own when it is of one element). '' for anything that needs no file from them.
     *
     * @param array{profile: ?\App\Entity\SpecificProfile, listItem: ?\App\Entity\ListItem, leaf: ?\App\Entity\ListItem, teacher: ?Teacher, label: ?string, key: string, combination?: ?string, deadlineItem?: ?\App\Entity\ListItem, slotKey?: string} $owner
     * @param bool $toDo whether the obligation still needs something from the teacher (the calendar passes "not completed")
     */
    public static function slotKeyFor(Activity $activity, array $owner, bool $toDo): string
    {
        if (!$activity->requiresSubmissions() || !$toDo) {
            return '';
        }
        if ($owner['profile'] === null) {
            return $owner['slotKey'] ?? 'next';
        }

        $parts = [
            $owner['profile']->getId()->toRfc4122(),
            $owner['listItem']?->getId()->toRfc4122() ?? '',
            $owner['leaf']?->getId()->toRfc4122() ?? '',
            '',
        ];
        if (($owner['combination'] ?? null) !== null) {
            $parts[] = $owner['combination'];
        }

        return implode(':', $parts);
    }

    /** @param array{profile: ?\App\Entity\SpecificProfile, listItem: ?\App\Entity\ListItem, leaf: ?\App\Entity\ListItem, teacher: ?Teacher, label: ?string, key: string, combination: ?string, deadlineItem: ?\App\Entity\ListItem} $owner */
    private function statusOf(Activity $activity, array $owner, ActivityWindow $window): ActivityObligationStatus
    {
        if ($this->completion->isCompletedFor($activity, $owner['profile'], $owner['listItem'], $owner['teacher'], $owner['leaf'], null, $owner['combination'])) {
            return ActivityObligationStatus::Completed;
        }

        $submission = $this->submissionState($activity, $owner);
        if ($submission === self::SUBMISSION_IN_REVIEW) {
            return ActivityObligationStatus::InReview;
        }
        if ($window->notStarted) {
            return ActivityObligationStatus::Upcoming;
        }
        if ($window->blocked) {
            return ActivityObligationStatus::Closed;
        }
        if ($submission === self::SUBMISSION_REJECTED) {
            return ActivityObligationStatus::Rejected;
        }
        if ($this->clock->now() > $window->endDate) {
            return $window->late ? ActivityObligationStatus::Late : ActivityObligationStatus::Overdue;
        }

        return ActivityObligationStatus::Open;
    }

    /**
     * The combined state of the owner's own submissions, worst first: any rejected one has to be
     * resubmitted; else any missing one is still to do; else any waiting for approval means it's
     * the reviewer's move. An activity without a folder has no submissions: always "missing".
     *
     * @param array{profile: ?\App\Entity\SpecificProfile, listItem: ?\App\Entity\ListItem, leaf: ?\App\Entity\ListItem, teacher: ?Teacher, label: ?string, key: string, combination: ?string, deadlineItem: ?\App\Entity\ListItem} $owner
     */
    private function submissionState(Activity $activity, array $owner): string
    {
        if ($activity->getFolder() === null) {
            return self::SUBMISSION_MISSING;
        }

        $states = [];
        foreach ($this->ownerSlots($activity, $owner) as $slot) {
            $states[] = $this->documentState($this->completion->resolveSlot($activity, $slot));
        }

        foreach ([self::SUBMISSION_REJECTED, self::SUBMISSION_MISSING, self::SUBMISSION_IN_REVIEW] as $state) {
            if (in_array($state, $states, true)) {
                return $state;
            }
        }

        return $states === [] ? self::SUBMISSION_MISSING : self::SUBMISSION_ACCEPTED;
    }

    /**
     * What a single file can fix right now, without opening the activity: the new version of a
     * rejected submission, or the one empty row. Nothing when it's ambiguous (several empty rows).
     *
     * @param array{profile: ?\App\Entity\SpecificProfile, listItem: ?\App\Entity\ListItem, leaf: ?\App\Entity\ListItem, teacher: ?Teacher, label: ?string, key: string, combination: ?string, deadlineItem: ?\App\Entity\ListItem} $owner
     * @return array{mode: string, slotKey: string, documentId: string}
     */
    private function uploadTarget(Activity $activity, array $owner): array
    {
        $none = ['mode' => '', 'slotKey' => '', 'documentId' => ''];
        if ($activity->getFolder() === null || !$activity->requiresSubmissions()) {
            return $none;
        }

        $empty = [];
        foreach ($this->ownerSlots($activity, $owner) as $slot) {
            $document = $this->completion->resolveSlot($activity, $slot);
            if ($document === null) {
                $empty[] = $slot->key();
            } elseif ($this->documentState($document) === self::SUBMISSION_REJECTED) {
                return ['mode' => 'revision', 'slotKey' => '', 'documentId' => $document->getId()->toRfc4122()];
            }
        }

        return count($empty) === 1 ? ['mode' => 'new', 'slotKey' => $empty[0], 'documentId' => ''] : $none;
    }

    /**
     * The activity's slots that are the owner's obligation (ActivityCompletionChecker::slotBelongsTo()), without going through all of
     * them for every owner: they are grouped once per activity by who owes them (the teacher, or the profile and subprofile), and only
     * that group is filtered by element and combination — a screen listing every teacher's obligations would otherwise check each of
     * its hundreds of slots against each of its hundreds of owners.
     *
     * @param array{profile: ?\App\Entity\SpecificProfile, listItem: ?\App\Entity\ListItem, leaf: ?\App\Entity\ListItem, teacher: ?Teacher, label: ?string, key: string, combination: ?string, deadlineItem: ?\App\Entity\ListItem} $owner
     *
     * @return list<\App\Model\ActivitySubmissionSlot>
     */
    private function ownerSlots(Activity $activity, array $owner): array
    {
        $slots = $this->completion->getAllSlots($activity);
        $id    = $activity->getId()->toRfc4122();
        // Built again when the slots are not the ones it was built from (worked out anew after a change).
        $stamp = count($slots) . '|' . ($slots === [] ? 0 : spl_object_id($slots[0]));
        if (($this->slotsByOwner[$id]['stamp'] ?? null) !== $stamp) {
            $groups = [];
            foreach ($slots as $slot) {
                $groups[self::ownerKey($slot->profile, $slot->listItem, $slot->teacher)][] = $slot;
                if ($slot->teacher !== null) {
                    $groups['t:' . spl_object_id($slot->teacher)][] = $slot;
                }
            }
            $this->slotsByOwner[$id] = ['stamp' => $stamp, 'groups' => $groups];
        }
        $key = $owner['teacher'] !== null ? 't:' . spl_object_id($owner['teacher']) : self::ownerKey($owner['profile'], $owner['listItem'], null);

        return array_values(array_filter(
            $this->slotsByOwner[$id]['groups'][$key] ?? [],
            static fn (\App\Model\ActivitySubmissionSlot $slot): bool => ActivityCompletionChecker::slotBelongsTo($slot, $owner['profile'], $owner['listItem'], $owner['teacher'], $owner['leaf'], $owner['combination']),
        ));
    }

    /** The group of a profile-owned slot: its row (profile and subprofile) — never mixed with a teacher's own (see slotBelongsTo()). */
    private static function ownerKey(?\App\Entity\SpecificProfile $profile, ?\App\Entity\ListItem $listItem, ?Teacher $teacher): string
    {
        return $teacher !== null ? 'teacher-slot' : 'p:' . ($profile === null ? '' : spl_object_id($profile)) . ':' . ($listItem === null ? '' : spl_object_id($listItem));
    }

    private function documentState(?Document $document): string
    {
        return match (true) {
            $document === null                    => self::SUBMISSION_MISSING,
            $document->isPendingApproval()        => self::SUBMISSION_IN_REVIEW,
            $document->getActiveRevision() !== null => self::SUBMISSION_ACCEPTED,
            default                               => self::SUBMISSION_REJECTED,
        };
    }

    /** Whole days from today to $date's day: 0 today, 1 tomorrow, negative once past. */
    private function daysUntil(\DateTimeImmutable $date): int
    {
        $today = $this->clock->now()->setTime(0, 0);

        return (int) $today->diff($date->setTime(0, 0))->format('%r%a');
    }

    private function categoryPath(ActivityCategory $category): string
    {
        $trail = [];
        for ($c = $category; $c !== null; $c = $c->getParent()) {
            array_unshift($trail, $c->getName());
        }

        return implode(' › ', $trail);
    }
}
