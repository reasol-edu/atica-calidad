<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\Activity;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Service\DocumentTreeAccessChecker;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * Revision panel of a submission's document: the document is found within the centre (findDocument()), then RevisionEditing does
 * the rest — the same as in the document tree. Also withdrawing a submission.
 */
trait ActivityRevisions
{
    use RevisionEditing;

    /**
     * The submission row a link (dashboard, bell, "Mis actividades") asked to land on: a slot key,
     * or 'next' for the first of the teacher's own that still has nothing accepted or waiting.
     */
    #[LiveProp]
    public string $highlightedSlotKey = '';

    #[LiveProp(writable: true)]
    public string $confirmingDeleteDocumentId = '';

    public function canManageFolder(Folder $folder): bool
    {
        return $this->access->canManageFolder($this->teacher(), $folder);
    }

    public function canReviewFolder(Folder $folder): bool
    {
        return $this->access->canReviewFolder($this->teacher(), $folder);
    }

    /** Whether the step $revision is at is this teacher's to decide. */
    public function canDecide(DocumentRevision $revision): bool
    {
        return $this->circuitRules->canDecide($this->teacher(), $revision->getCurrentStep());
    }

    /** The author of a rejected revision may answer it with a new version — see DocumentTreeAccessChecker::canResubmitRejected(). */
    public function canResubmitRejected(Document $document): bool
    {
        return $this->access->canResubmitRejected($this->teacher(), $document);
    }

    public function canManageDocumentAsUploader(Document $document): bool
    {
        return $this->access->canManageDocumentAsUploader($this->teacher(), $document);
    }

    /**
     * Whether the current teacher may withdraw (delete) this document because it's still entirely
     * their own doing — see DocumentTreeAccessChecker::canWithdrawOwnUnreviewedUpload(). Drives the
     * delete button on a submission row for a teacher who is neither the folder's manager/reviewer
     * nor otherwise covered by canManageDocumentAsUploader(): deleting frees the slot, and the row
     * then shows a fresh dropzone in its place if — and only if — the activity's window still
     * allows submitting (the row already renders read-only otherwise, see
     * _activity_submissions.html.twig), so "replace" needs no separate action or permission.
     */
    public function canWithdrawOwnSubmission(Document $document): bool
    {
        return $this->access->canWithdrawOwnUnreviewedUpload($this->teacher(), $document);
    }

    /** Either reason a document can be deleted from here: full uploader management, or withdrawing one's own not-yet-reviewed submission. */
    private function canDeleteDocument(Document $document): bool
    {
        $teacher = $this->teacher();

        return $this->access->canManageDocumentAsUploader($teacher, $document)
            || $this->access->canWithdrawOwnUnreviewedUpload($teacher, $document);
    }

    /** Narrower than canManageFolder(): only admin/responsable de calidad may rewrite who uploaded a revision and when, or delete one outright. */
    public function canEditRevisionMetadata(): bool
    {
        return $this->access->isAdminOrQualityManager($this->teacher(), $this->centre);
    }

    /** @return Teacher[] ordered by name, for the "edit teacher" picker on a revision. */
    public function getCentreTeachers(): array
    {
        $year = $this->centre->getActiveAcademicYear();

        return $year === null ? [] : $this->teachers->findByAcademicYearOrderedByName($year);
    }

    /** @return DocumentRevision[] most recent first */
    public function getDocumentRevisions(Document $document): array
    {
        return $this->revisions->findByDocument($document);
    }

    #[LiveAction]
    public function toggleRevisionPanel(#[LiveArg] string $id): void
    {
        $this->revisionPanelDocumentId = $this->revisionPanelDocumentId === $id ? '' : $id;
    }

    #[LiveAction]
    public function askDeleteDocument(#[LiveArg] string $id): void
    {
        $document = $this->findDocument($id);
        if ($document === null || !$this->canDeleteDocument($document)) {
            throw $this->createAccessDeniedException();
        }

        $this->confirmingDeleteDocumentId = $id;
    }

    #[LiveAction]
    public function cancelDeleteDocument(): void
    {
        $this->confirmingDeleteDocumentId = '';
    }

    #[LiveAction]
    public function deleteDocument(#[LiveArg] string $id): void
    {
        $document = $this->findDocument($id);
        if ($document === null || !$this->canDeleteDocument($document)) {
            throw $this->createAccessDeniedException();
        }

        $this->confirmingDeleteDocumentId = '';

        $this->trash->trashDocument($document, $this->teacher());

        $this->flashSuccess($this->t('document.flash.deleted'));
    }

    #[LiveAction]
    public function setActiveRevision(#[LiveArg] string $id, #[LiveArg] string $revisionId = ''): void
    {
        $this->applyActiveRevision($this->requireDocument($id), $revisionId);
    }

    #[LiveAction]
    public function startEditRevision(#[LiveArg] string $id, #[LiveArg] string $revisionId): void
    {
        $this->beginEditRevision($this->requireDocument($id), $revisionId);
    }

    #[LiveAction]
    public function saveEditRevision(#[LiveArg] string $id): void
    {
        $this->storeEditedRevision($this->requireDocument($id));
    }

    #[LiveAction]
    public function askDeleteRevision(#[LiveArg] string $id, #[LiveArg] string $revisionId): void
    {
        $this->beginDeleteRevision($this->requireDocument($id), $revisionId);
    }

    #[LiveAction]
    public function deleteRevision(#[LiveArg] string $id): void
    {
        $this->removeConfirmedRevision($this->requireDocument($id));
    }

    private function requireDocument(string $id): Document
    {
        return $this->findDocument($id) ?? throw $this->createNotFoundException();
    }

    /**
     * Every id reaching this component from the client (LiveArgs, writable LiveProps) goes through
     * these two: they only find what lives in $this->centre — a permission check against it (e.g.
     * requireEditPermission()) says nothing about where the entity itself lives.
     */
    private function findActivity(string $id): ?Activity
    {
        $activity = $this->activities->findByIdAndCentre($id, $this->centre);

        // A hidden activity doesn't exist for anyone but whoever can edit activities.
        return $activity !== null && $activity->isHidden() && !$this->canEdit() ? null : $activity;
    }

    private function findDocument(string $id): ?Document
    {
        return $this->documents->findByIdAndCentre($id, $this->centre);
    }
}
