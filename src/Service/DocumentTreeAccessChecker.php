<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Activity;
use App\Entity\ActivityProfile;
use App\Entity\ActivitySubmissionScope;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\DocumentSectionProfile;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\FolderResponsibleProfile;
use App\Entity\FolderReviewProfile;
use App\Entity\FolderUploadProfile;
use App\Entity\FolderVisibilityProfile;
use App\Entity\ListItem;
use App\Entity\SchoolEventProfile;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Model\ProfileAssignmentRow;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileAssignmentRepository;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Centralises the profile-based access rules shared by document-section navigation and folder
 * permissions: admin/quality manager can do anything; internal auditor can always read,
 * even what's restricted or obsolete; otherwise access depends on whether the teacher currently
 * holds one of the entity's associated profiles/subprofiles (no restriction at all = open to
 * everyone). Restrictions never cascade from a section to its subsections or folders — each node
 * is evaluated on its own.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class DocumentTreeAccessChecker implements ResetInterface
{
    /** @var array<string, bool> memoizes holdsProfile() per (teacher, profile, list item) for this request — see its own docblock */
    private array $holdsProfileCache = [];

    /** @var array<string, array<string, list<string>>> teacher id => what they hold, see holds() */
    private array $heldByTeacher = [];

    /** @var array<string, bool> isTeacherOfSomeElement() per (teacher, activity) for this request: it walks every leaf of the list */
    private array $teacherOfSomeElement = [];

    public function __construct(
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly ProfileAssignmentRowBuilder $rowBuilder,
        private readonly ListItemRepository $listItems,
        private readonly ActivityLeafResolver $leafResolver,
        private readonly LeafTeachers $leafTeachers,
    ) {}

    public function isAdminOrQualityManager(Teacher $teacher, EducationalCentre $centre): bool
    {
        return $teacher->isAdmin() || $centre->getAdmins()->contains($teacher) || $centre->getQualityManagers()->contains($teacher);
    }

    public function isInternalAuditor(Teacher $teacher, EducationalCentre $centre): bool
    {
        return $centre->getInternalAuditors()->contains($teacher);
    }

    public function canViewSection(Teacher $teacher, DocumentSection $section): bool
    {
        $centre = $section->getEducationalCentre();
        if ($this->isAdminOrQualityManager($teacher, $centre) || $this->isInternalAuditor($teacher, $centre)) {
            return true;
        }

        if ($section->getProfileRestrictions()->isEmpty()) {
            return true;
        }

        return $this->holdsAnyOf($teacher, $section->getProfileRestrictions());
    }

    public function canViewFolder(Teacher $teacher, Folder $folder): bool
    {
        $centre = $folder->getEducationalCentre();
        if ($this->isAdminOrQualityManager($teacher, $centre) || $this->isInternalAuditor($teacher, $centre)) {
            return true;
        }

        if (!$folder->isVisibilityRestricted()) {
            return true;
        }

        return $this->holdsAnyOf($teacher, $folder->getVisibilityProfiles());
    }

    /**
     * Whether the teacher could reach $folder by browsing the tree — its own visibility
     * restriction AND every ancestor section's own restriction (checked independently, since
     * restrictions never cascade: a folder isn't reachable unless each level on the way to it
     * would itself let the teacher through). canViewFolder() alone only answers the first half —
     * it's the narrower check FolderVoter::VIEW uses for direct action on an already-known folder
     * (upload, download…), where the surrounding section's own restriction is irrelevant. Use this
     * one instead whenever a link into the tree — a search result, a related document, an
     * activity's own submissions folder — needs to decide whether it would actually be visible if
     * followed.
     */
    public function canReachFolder(Teacher $teacher, Folder $folder): bool
    {
        if (!$this->canViewFolder($teacher, $folder)) {
            return false;
        }

        for ($section = $folder->getDocumentSection(); $section !== null; $section = $section->getParent()) {
            if (!$this->canViewSection($teacher, $section)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the teacher could reach this document by browsing the tree — see canReachFolder() — or it is the delivery of an
     * element of which they are one of the associated teachers, in an activity that asks for them (see isTeacherOfDocument()).
     */
    public function canViewDocument(Teacher $teacher, Document $document): bool
    {
        return $this->canReachFolder($teacher, $document->getFolder()) || $this->isTeacherOfDocument($teacher, $document);
    }

    /**
     * Whether the teacher may open this document (download its revisions, see its delivered form and annexes): whoever sees its
     * folder, or one of the teachers of its element (see isTeacherOfDocument()). What DocumentVoter::VIEW answers.
     */
    public function canOpenDocument(Teacher $teacher, Document $document): bool
    {
        return $this->canViewFolder($teacher, $document->getFolder()) || $this->isTeacherOfDocument($teacher, $document);
    }

    /**
     * Whether $document is the delivery of an element of an activity with the «teachers deliver» box checked, and $teacher is one of
     * that element's teachers (effective — also those of its ancestors — and in the active course, see LeafTeachers). The document is
     * matched to its element by name (ActivityLeafResolver), which is light enough for the access checks that run per document.
     */
    private function isTeacherOfDocument(Teacher $teacher, Document $document): bool
    {
        $activity = $document->getFolder()->getActivity();
        if ($activity === null || !$activity->isTeachersDeliver()) {
            return false;
        }
        // Individual: each teacher of the element delivers their own, matched to them by who uploaded it first (as the slots do).
        if ($activity->getSubmissionScope() === ActivitySubmissionScope::Individual
            && $document->getFirstRevision()?->getUploadedBy()->getId()->equals($teacher->getId()) !== true) {
            return false;
        }
        $leaf = $this->leafResolver->findLeafForDocument($activity, $document);

        return $leaf !== null && $this->leafTeachers->includes($activity, $leaf, $teacher);
    }

    public function canManageFolder(Teacher $teacher, Folder $folder): bool
    {
        $centre = $folder->getEducationalCentre();
        if ($this->isAdminOrQualityManager($teacher, $centre)) {
            return true;
        }

        return $this->holdsAnyOf($teacher, $folder->getResponsibleProfiles());
    }

    public function canUploadToFolder(Teacher $teacher, Folder $folder): bool
    {
        if ($this->canManageFolder($teacher, $folder)) {
            return true;
        }

        return $this->holdsAnyOf($teacher, $folder->getUploadProfiles());
    }

    /**
     * Whether the teacher may add a new revision to this specific document, or delete it outright
     * (with all its revisions). A folder responsible always can; that alone does not let them
     * view/manage the rest of its revision history, change which revision is active, or delete an
     * individual revision (see canManageFolder(), canEditRevisionMetadata()). Two other, narrower
     * cases also grant it:
     *
     * - The teacher personally uploaded the document's current active revision.
     * - A document tagged with a specific upload profile is treated as belonging to that whole
     *   profile rather than to whoever happened to upload it: any teacher who currently holds the
     *   same profile/subprofile qualifies too, active-revision uploader or not. The one case this
     *   does NOT apply to is an Individual-scope activity's own submissions: there, several
     *   teachers can share the same profile/subprofile while each still owning a separate,
     *   personal slot (ActivitySubmissionSlotBuilder expands one row per teacher), so "shares the
     *   profile" would no longer mean "co-owns this submission".
     */
    public function canManageDocumentAsUploader(Teacher $teacher, Document $document): bool
    {
        $folder = $document->getFolder();
        if ($this->canManageFolder($teacher, $folder)) {
            return true;
        }

        if ($document->getActiveRevision()?->getUploadedBy() === $teacher) {
            return true;
        }

        $profile = $document->getUploadProfile();
        if ($profile === null || $folder->getActivity()?->getSubmissionScope() === ActivitySubmissionScope::Individual) {
            return false;
        }

        return $this->holdsProfile($teacher, $profile, $document->getUploadListItem())
            || $this->isTeacherOfDocument($teacher, $document);
    }

    /**
     * Whether $teacher may upload a new version of a submission that was turned down: they are the
     * one who uploaded the rejected revision and nothing has replaced it since (see
     * Document::getLastRejectedRevision()). Narrower than canManageDocumentAsUploader() — which for
     * an individual submission leaves its own author out, with no active revision to go by — and
     * only for this one case: the author answering the reviewer's rejection.
     */
    public function canResubmitRejected(Teacher $teacher, Document $document): bool
    {
        return $document->getLastRejectedRevision()?->getUploadedBy() === $teacher;
    }

    /**
     * Whether $teacher may withdraw this document entirely — delete it outright, which (for an
     * activity submission slot, whose document is looked up by identity, not stored by reference —
     * see ActivitySubmissionSlotBuilder::resolveSlot()) frees the slot for a new attempt as soon as
     * nothing is left to resolve to. Deliberately narrower than canManageDocumentAsUploader(): it
     * never depends on folder responsibility, a shared upload profile, or an already-approved
     * active revision — none of those apply while nothing has been decided yet, and none should be
     * required. It's a decision that only concerns the one revision this teacher personally
     * created, so it applies only while the document is still entirely their own doing: exactly
     * one revision, uploaded by $teacher, not approved (still pending review, or already
     * rejected — either way nobody has signed off on it). The moment a second revision appears —
     * which only someone with canManageDocumentAsUploader() can add — or one gets approved, this
     * stops applying and the usual, broader permission takes over.
     */
    public function canWithdrawOwnUnreviewedUpload(Teacher $teacher, Document $document): bool
    {
        if ($document->getActiveRevision() !== null) {
            return false;
        }

        $revisions = $document->getRevisions();
        if (count($revisions) !== 1) {
            return false;
        }

        $only = $revisions->first();

        return $only instanceof DocumentRevision && $only->getUploadedBy() === $teacher;
    }

    public function canReviewFolder(Teacher $teacher, Folder $folder): bool
    {
        if ($this->canManageFolder($teacher, $folder)) {
            return true;
        }

        return $this->holdsReviewProfile($teacher, $folder);
    }

    /**
     * Whether the teacher personally holds one of the folder's own review profiles — unlike
     * canReviewFolder(), never broadened by canManageFolder()'s admin/quality-manager bypass. Used
     * to build a teacher's *personal* "pending review" queue (notification bell, dashboard
     * widget): an admin/quality manager who doesn't hold any review profile themselves is entitled
     * to review anything, but that's a different question from what's personally theirs to act on
     * — see PendingReviewFinder::allPendingForCentre() for the admin-facing "everything" view.
     */
    /**
     * Whether the teacher personally holds one of the folder's responsible profiles — narrower than
     * canManageFolder(), which also lets any admin/quality manager in. Used to address reminders to
     * the people actually in charge of the folder rather than to every manager of the centre.
     */
    public function holdsResponsibleProfile(Teacher $teacher, Folder $folder): bool
    {
        return $this->holdsAnyOf($teacher, $folder->getResponsibleProfiles());
    }

    public function holdsReviewProfile(Teacher $teacher, Folder $folder): bool
    {
        return $this->holdsAnyOf($teacher, $folder->getReviewProfiles());
    }

    /**
     * Whether the teacher holds any of the profile/subprofile pairs a restriction lists — none
     * listed, none held. Answered from the teacher's assignments, loaded once (see holds()), not
     * with a query per check: the pages ask it of every folder or section they list.
     *
     * @param iterable<DocumentSectionProfile|FolderVisibilityProfile|FolderResponsibleProfile|FolderUploadProfile|FolderReviewProfile> $restrictions
     */
    private function holdsAnyOf(Teacher $teacher, iterable $restrictions): bool
    {
        foreach ($restrictions as $r) {
            if ($this->holds($teacher, $r->getSpecificProfile(), $r->getListItem())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the teacher personally holds this exact profile/subprofile (used to constrain
     * upload-as picker choices). Memoized per (teacher, profile, list item) for this request — a
     * loop checking the same handful of profiles across many activities/documents (e.g. the
     * "Mis actividades" tab) would otherwise re-run the identical query once per iteration. Safe
     * without invalidation: nothing that changes a SpecificProfileAssignment (see
     * ProfileAssignmentRowBuilder's own docblock for the full list) reads through this checker
     * again in the same request.
     */
    public function holdsProfile(Teacher $teacher, SpecificProfile $profile, ?ListItem $listItem): bool
    {
        $key = $teacher->getId()->toRfc4122() . '|' . $profile->getId()->toRfc4122() . '|' . ($listItem?->getId()->toRfc4122() ?? '');

        return $this->holdsProfileCache[$key] ??= $this->holds($teacher, $profile, $listItem);
    }

    /**
     * The same rule as SpecificProfileAssignmentRepository::isTeacherAssignedToAny() for one pair
     * — an exact subprofile, any leaf under an intermediate node of the profile's list, any
     * subprofile of a list-associated profile, or a plain profile — answered from the teacher's
     * assignments, loaded once. Checking a whole activity's slots for every teacher of the centre
     * (the tracking page) used to be one query per teacher and slot.
     */
    private function holds(Teacher $teacher, SpecificProfile $profile, ?ListItem $listItem): bool
    {
        $teacherId = $teacher->getId()->toRfc4122();
        $held      = ($this->heldByTeacher[$teacherId] ??= $this->assignments->findHeldByTeacher($teacher))[$profile->getId()->toRfc4122()] ?? [];

        return match (true) {
            // Teachers hold leaves: a leaf covers itself, an intermediate node every leaf under it.
            $listItem !== null                => array_intersect($this->listItems->findLeafIdsUnder($listItem), $held) !== [],
            $profile->getListItem() !== null  => $held !== [],
            default                           => \in_array('', $held, true),
        };
    }

    /**
     * Loads, in one query, what every teacher of the centre holds — so holdsProfile() answers for
     * all of $teachers without touching the database (see holds()). A teacher holding nothing
     * is recorded as such, not left to be looked up one by one.
     *
     * @param iterable<Teacher> $teachers
     */
    public function preloadHeld(EducationalCentre $centre, iterable $teachers): void
    {
        $held = $this->assignments->findHeldByCentre($centre);
        foreach ($teachers as $teacher) {
            $id = $teacher->getId()->toRfc4122();
            $this->heldByTeacher[$id] = $held[$id] ?? [];
        }
    }

    /** A flush may have changed the assignments (or the profiles of a folder) the answers were drawn from. */
    public function postFlush(): void
    {
        $this->reset();
    }

    /** Forgets what was memoized — see ResetInterface (a long-lived worker mustn't carry one request's assignments into the next). */
    public function reset(): void
    {
        $this->holdsProfileCache    = [];
        $this->heldByTeacher        = [];
        $this->teacherOfSomeElement = [];
    }

    /**
     * Which of a folder's own upload-profile rows this teacher may tag a document with when
     * uploading: all of them for a folder responsible/quality-manager/admin, only the ones the
     * teacher personally holds otherwise — see the folder's own definition of "responsible" (can
     * pick freely) vs a plain uploader (can only tag with their own subprofile).
     *
     * Uses buildActiveRowsWithWholeProfileOption() (not the plain per-subprofile buildActiveRows())
     * because a folder's upload restriction can itself be the "(todos)" wildcard — a profile
     * picked without pinning it to one subprofile (see Folder settings / ProfileAssignmentRowBuilder).
     * folderAcceptsUploadRow() understands that wildcard: it matches every subprofile of that
     * profile, plus the profile-wide "(todos)" tag itself.
     *
     * @return ProfileAssignmentRow[]
     */
    public function allowedUploadProfileRows(Teacher $teacher, Folder $folder): array
    {
        $canManage = $this->canManageFolder($teacher, $folder);
        $rows      = [];
        foreach ($this->rowBuilder->buildActiveRowsWithWholeProfileOption($folder->getEducationalCentre()) as $row) {
            if (!$this->folderAcceptsUploadRow($folder, $row)) {
                continue;
            }
            if (!$canManage && !$this->holdsProfile($teacher, $row->profile, $row->listItem)) {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * A row is offerable for tagging an upload when the folder restricts uploads to it exactly, or
     * — for a subprofile row — when the folder instead restricts uploads to "any subprofile" of that
     * same profile (the wildcard/"(todos)" pick, stored as (profile, null)) or to an intermediate
     * node of the profile's list that the subprofile hangs from (e.g. "FP" for "FP Informática").
     * An intermediate node itself is never a row to tag with: its leaves are.
     */
    private function folderAcceptsUploadRow(Folder $folder, ProfileAssignmentRow $row): bool
    {
        return $this->coversRow($folder->getUploadProfiles(), $row);
    }

    /**
     * Whether any of the profile/subprofile pairs of a restriction covers $row: the same profile, whole («(todos)») or through the
     * subprofile itself or an element above it. The rule of holds(), asked of a row instead of a teacher — for what is about a
     * profile whoever has it (ProfileDutyReportBuilder), even nobody.
     *
     * @param iterable<ActivityProfile|DocumentSectionProfile|FolderVisibilityProfile|FolderResponsibleProfile|FolderUploadProfile|FolderReviewProfile|SchoolEventProfile> $restrictions
     */
    public function coversRow(iterable $restrictions, ProfileAssignmentRow $row): bool
    {
        foreach ($restrictions as $restriction) {
            if ($this->pairCoversRow($restriction->getSpecificProfile(), $restriction->getListItem(), $row)) {
                return true;
            }
        }

        return false;
    }

    /** coversRow() for one pair. */
    public function pairCoversRow(SpecificProfile $profile, ?ListItem $listItem, ProfileAssignmentRow $row): bool
    {
        return $profile === $row->profile
            && ($listItem === null || ($row->listItem !== null
                && \in_array($listItem->getId()->toRfc4122(), $this->listItems->findSelfAndAncestorIds($row->listItem), true)));
    }

    /** Whether nothing on the way to $folder is restricted: neither the folder nor any section above it. */
    public function isFolderOpenToEveryone(Folder $folder): bool
    {
        for ($section = $folder->getDocumentSection(); $section !== null; $section = $section->getParent()) {
            if (!$section->getProfileRestrictions()->isEmpty()) {
                return false;
            }
        }

        return !$folder->isVisibilityRestricted();
    }

    /** canReachFolder() for whoever has only $row: every restricted level on the way lets it through. */
    public function rowReachesFolder(ProfileAssignmentRow $row, Folder $folder): bool
    {
        for ($section = $folder->getDocumentSection(); $section !== null; $section = $section->getParent()) {
            if (!$section->getProfileRestrictions()->isEmpty() && !$this->coversRow($section->getProfileRestrictions(), $row)) {
                return false;
            }
        }

        return !$folder->isVisibilityRestricted() || $this->coversRow($folder->getVisibilityProfiles(), $row);
    }

    /**
     * Every concrete upload-profile/subprofile row this folder accepts, regardless of any
     * particular teacher — unlike allowedUploadProfileRows(), this never includes the profile-wide
     * "(todos)" wildcard row itself: a wildcard restriction is expanded here into each of its
     * concrete subprofile rows instead (via folderAcceptsUploadRow()'s own understanding of the
     * wildcard), since this is meant for grouping by who could actually hold each row — nobody
     * holds "(todos)" itself. Used by ActivitySubmissionSlotBuilder to enumerate an activity's
     * expected submissions.
     *
     * @return ProfileAssignmentRow[]
     */
    public function getFolderUploadRows(Folder $folder): array
    {
        $rows = [];
        foreach ($this->rowBuilder->buildActiveRows($folder->getEducationalCentre()) as $row) {
            if ($this->folderAcceptsUploadRow($folder, $row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Whether an activity is relevant to this teacher for browsing purposes — they manage, can
     * upload to, or can review its folder. Deliberately narrower than canViewFolder(): visibility
     * restrictions are a real access gate (checked separately, always), this is just "would this
     * teacher normally expect to see this in their list" — the "Mostrar lo de todos los perfiles"
     * toggle bypasses only this relevance check, never the underlying visibility. An activity
     * without a folder (a plain manual reminder, no profiles to consult) is always relevant.
     */
    public function isActivityRelevantToTeacher(Teacher $teacher, Activity $activity): bool
    {
        $folder = $activity->getFolder();
        if ($folder === null) {
            return true;
        }

        return $this->canManageFolder($teacher, $folder)
            || $this->canUploadToFolder($teacher, $folder)
            || $this->canReviewFolder($teacher, $folder)
            || $this->isTeacherOfSomeElement($teacher, $activity);
    }

    /** Whether $teacher is one of the teachers of some element of an activity that asks for them — what makes it theirs to browse. */
    private function isTeacherOfSomeElement(Teacher $teacher, Activity $activity): bool
    {
        $listItem = $activity->getListItem();
        if ($listItem === null || !$activity->isTeachersDeliver()) {
            return false;
        }

        return $this->teacherOfSomeElement[$teacher->getId()->toRfc4122() . '|' . $activity->getId()->toRfc4122()] ??= (function () use ($listItem, $activity, $teacher): bool {
            foreach ($this->listItems->findLeafDescendants($listItem) as $leaf) {
                if ($this->leafTeachers->includes($activity, $leaf, $teacher)) {
                    return true;
                }
            }

            return false;
        })();
    }
}
