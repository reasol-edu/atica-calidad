<?php

declare(strict_types=1);

namespace App\Service\Approval;

use App\Entity\ApprovalStep;
use App\Entity\ApprovalStepProfile;
use App\Entity\ApprovalStepType;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Model\ApprovalStepPlan;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileAssignmentRepository;
use App\Repository\SpecificProfileRepository;
use App\Service\DocumentTreeAccessChecker;
use App\Service\Form\FormDefinition;
use App\Service\LeafTeachers;
use App\Service\ListItemOwners;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Who decides each step of the approval circuit of a revision, whatever the document is: a file, a text written here, a model or a
 * delivery. The circuit is the one of the folder (Folder::getApprovalPlan()) or, for the deliveries filled in with a model that has its
 * own, the model's (planOf()); whoever sends a document may put a review before it («Revisado por», ApprovalStepPlan::priorReview()).
 *
 * This only answers; what is decided goes through DocumentRevisionReviewer, the one way in.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class ApprovalCircuit implements ResetInterface
{
    /** What a step that waits needs: somebody to answer, somebody else because nobody holds what it asks for, or because that is gone. */
    public const string WAITING = 'waiting';
    public const string NOBODY  = 'nobody';
    public const string LOST    = 'lost';

    /** @var array<string, array<string, non-empty-list<ListItem>>|null> elementSubprofiles() per step id for this request */
    private array $subprofilesMemo = [];

    public function __construct(
        private readonly SpecificProfileRepository $profiles,
        private readonly ListItemRepository $listItems,
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly DocumentTreeAccessChecker $access,
        private readonly LeafTeachers $membership,
    ) {}

    /**
     * The circuit a model gives its deliveries, instead of the folder's; empty when it has none.
     *
     * @param array<string, mixed> $definition
     * @param EducationalCentre    $centre     where the profiles are looked up
     *
     * @return list<ApprovalStepPlan>
     */
    public function planOf(array $definition, EducationalCentre $centre): array
    {
        $plan = [];
        foreach (FormDefinition::approvalSteps($definition) as $step) {
            $people = [];
            foreach ($step['profiles'] as ['profile' => $profileId, 'item' => $itemId]) {
                $profile = $this->profiles->findByIdAndCentre($profileId, $centre);
                $item    = $itemId === '' ? null : $this->listItems->findByIdAndCentre($itemId, $centre);
                // A node that is gone does not become the whole profile.
                if ($profile !== null && ($itemId === '' || $item !== null)) {
                    $people[] = [$profile, $item];
                }
            }
            $plan[] = new ApprovalStepPlan(
                ApprovalStepType::from($step['type']),
                $step['name'],
                $people,
                // Only a profile of a list can be limited to the element (its subprofiles are what elements are associated with).
                $step['scope'] === 'element' && array_any($people, static fn (array $p): bool => $p[0]->getListItem() !== null),
                $step['preparer'],
            );
        }

        return $plan;
    }

    /** Whether $teacher may decide $step now: one of its people, or — to unblock a circuit — whoever manages the folder, except for «Revisado por». */
    public function canDecide(Teacher $teacher, ?ApprovalStep $step): bool
    {
        if ($step === null || !$step->isPending() || !$step->getRevision()->isPendingReview() || $this->isKeptFrom($teacher, $step)) {
            return false;
        }

        return $this->holdsStep($teacher, $step)
            || (!$step->isAdded() && $this->access->canManageFolder($teacher, $step->getRevision()->getDocument()->getFolder()));
    }

    /**
     * Whether $teacher is one of the people of $step by what they hold — never by managing the folder —, decided or not. For «Revisado
     * por» they also have to be in the course and be able to get to the folder.
     */
    public function holdsStep(Teacher $teacher, ApprovalStep $step): bool
    {
        if ($this->isKeptFrom($teacher, $step)
            || !array_any($this->peopleOf($step), fn (array $pair): bool => $this->access->holdsProfile($teacher, $pair[0], $pair[1]))
        ) {
            return false;
        }
        $folder = $step->getRevision()->getDocument()->getFolder();

        return !$step->isAdded() || ($this->membership->isInCourse($teacher, $folder->getEducationalCentre()) && $this->access->canReachFolder($teacher, $folder));
    }

    /** Whoever prepared the document does not decide the steps that say so. */
    private function isKeptFrom(Teacher $teacher, ApprovalStep $step): bool
    {
        return !$step->isPreparerDecides() && $step->getRevision()->getUploadedBy()->getId()->equals($teacher->getId());
    }

    /** @return list<Teacher> everybody who holds $step (holdsStep()) */
    public function teachersOf(ApprovalStep $step): array
    {
        $teachers = [];
        foreach ($this->peopleOf($step) as [$profile, $listItem]) {
            foreach ($this->assignments->findTeachersHoldingProfileAndListItem($profile, $listItem) as $teacher) {
                $teachers[$teacher->getId()->toRfc4122()] ??= $teacher;
            }
        }

        return array_values(array_filter($teachers, fn (Teacher $t): bool => $this->holdsStep($t, $step)));
    }

    /** @return self::WAITING|self::NOBODY|self::LOST */
    public function stateOf(ApprovalStep $step): string
    {
        return match (true) {
            $step->isLost()                  => self::LOST,
            $this->teachersOf($step) === []  => self::NOBODY,
            default                          => self::WAITING,
        };
    }

    /**
     * What has to be held to decide $step. Limited to the element, a whole profile of a list becomes its subprofiles that are the
     * element's; when none of the step's profiles has any, the step works as if it were not limited (isLimitedWithoutElement()), so that
     * it is never left without anybody.
     *
     * @return list<array{SpecificProfile, ?ListItem}>
     */
    private function peopleOf(ApprovalStep $step): array
    {
        $people = [];
        foreach ($step->getLiveProfiles() as $asked) {
            $profile = $asked->getSpecificProfile();
            if ($profile !== null) {
                $people[] = [$profile, $asked->getListItem()];
            }
        }

        return $step->isElementScoped() ? $this->limited($step, $people) ?? $people : $people;
    }

    /** A step limited to the element whose element has no subprofile of its profiles: anyone who holds them decides it (the screens say so). */
    public function isLimitedWithoutElement(ApprovalStep $step): bool
    {
        if (!$step->isElementScoped()) {
            return false;
        }
        $wide = array_filter($step->getLiveProfiles(), static fn (ApprovalStepProfile $p): bool => $p->getSpecificProfile()?->getListItem() !== null && $p->getListItem() === null);

        return $wide !== [] && $this->elementSubprofiles($step) === null;
    }

    /**
     * $people with each whole profile of a list narrowed to the subprofiles of the element; null when there are none.
     *
     * @param list<array{SpecificProfile, ?ListItem}> $people
     *
     * @return ?list<array{SpecificProfile, ?ListItem}>
     */
    private function limited(ApprovalStep $step, array $people): ?array
    {
        $subprofiles = $this->elementSubprofiles($step);
        if ($subprofiles === null) {
            return null;
        }
        $limited = [];
        foreach ($people as [$profile, $listItem]) {
            if ($listItem !== null || $profile->getListItem() === null) {
                $limited[] = [$profile, $listItem];

                continue;
            }
            foreach ($subprofiles[$profile->getId()->toRfc4122()] ?? [] as $subprofile) {
                $limited[] = [$profile, $subprofile];
            }
        }

        return $limited;
    }

    /**
     * For a step limited to the element: the subprofiles of each of its profiles that the document belongs to (subprofilesFor()). They
     * are read as they stand now: if a subject is moved to another department, its pending step moves with it (whether the step is
     * limited is what stays as it was when it was sent). Null when none is found. Worked out once per step and request.
     *
     * @return array<string, non-empty-list<ListItem>>|null by profile id
     */
    private function elementSubprofiles(ApprovalStep $step): ?array
    {
        $memoKey = $step->getId()->toRfc4122();
        if (\array_key_exists($memoKey, $this->subprofilesMemo)) {
            return $this->subprofilesMemo[$memoKey];
        }
        [$leaf, $by, $own] = self::elementOf($step->getRevision()->getDocument());

        $found = [];
        foreach ($step->getLiveProfiles() as $asked) {
            $profile = $asked->getSpecificProfile();
            if ($profile === null || $profile->getListItem() === null || $asked->getListItem() !== null) {
                continue;
            }
            $subprofiles = self::subprofilesFor($profile, $leaf, $by === $profile ? $own : null);
            if ($subprofiles !== []) {
                $found[$profile->getId()->toRfc4122()] = $subprofiles;
            }
        }

        return $this->subprofilesMemo[$memoKey] = $found === [] ? null : $found;
    }

    /**
     * What $document is of: its element, and the profile and subprofile it is delivered by. Of an activity, its delivery's; anywhere else,
     * the subprofile it was uploaded as is both.
     *
     * @return array{?ListItem, ?SpecificProfile, ?ListItem}
     */
    private static function elementOf(Document $document): array
    {
        $slot = $document->getActivitySlot();

        return $slot !== null
            ? [$slot->getElement(), $slot->getProfile(), $slot->getListItem()]
            : [$document->getUploadListItem(), $document->getUploadProfile(), $document->getUploadListItem()];
    }

    /**
     * The subprofiles of a step's profile that decide what is of $leaf: those the element is associated with and $own, the one that
     * delivers it when it is of that same profile. Empty for none: then anyone with the profile decides.
     *
     * @return list<ListItem>
     */
    public static function subprofilesFor(SpecificProfile $profile, ?ListItem $leaf, ?ListItem $own): array
    {
        $list        = $profile->getListItem();
        $subprofiles = [];
        foreach ([...($leaf === null || $list === null ? [] : ListItemOwners::linkedUnder($leaf, $list)), ...($own === null ? [] : [$own])] as $subprofile) {
            $subprofiles[$subprofile->getId()->toRfc4122()] = $subprofile;
        }

        return array_values($subprofiles);
    }

    /** Any flush may change an element's associations or a step's state: the subprofiles are worked out again. */
    public function postFlush(): void
    {
        $this->subprofilesMemo = [];
    }

    public function reset(): void
    {
        $this->subprofilesMemo = [];
    }

    /**
     * Whether $teacher may ask somebody else, or nobody, to review what waits in $step («Revisado por»): whoever may manage the document,
     * or who sent it while they may still upload. One of the people asked does not take it away just for sharing the document's
     * profile: they confirm it or send it back.
     */
    public function canChange(Teacher $teacher, ?ApprovalStep $step): bool
    {
        if ($step === null || !$step->isAdded() || !$step->isPending() || !$step->getRevision()->isPendingReview()) {
            return false;
        }
        $revision = $step->getRevision();
        $document = $revision->getDocument();
        if ($this->holdsStep($teacher, $step)) {
            return $this->access->canManageFolder($teacher, $document->getFolder());
        }

        return $this->access->canManageDocumentAsUploader($teacher, $document)
            || ($revision->getUploadedBy()->getId()->equals($teacher->getId()) && $this->access->canUploadToFolder($teacher, $document->getFolder()));
    }

    /** Whether a revision of $document could only be approved by one step that $teacher decides: then they may send it and approve it at once. */
    public function decidesAlone(Teacher $teacher, Document $document): bool
    {
        $plan = $document->getFolder()->getApprovalPlan();

        return \count($plan) === 1 && $plan[0]->preparerDecides && $this->access->canReviewFolder($teacher, $document->getFolder());
    }
}
