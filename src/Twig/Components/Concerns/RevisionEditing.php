<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\ApprovalStep;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Security\Voter\FolderVoter;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The revision panel of a document, shared by the document tree (SectionRevisions) and an activity's submissions
 * (ActivityRevisions): pick the active revision, edit its number (and, for an admin or quality manager, who uploaded it and when),
 * delete one. Each of those keeps its own LiveActions — they find the document their own way (the tree within a folder, the activity
 * within the centre) — and hands the document to these.
 *
 * The component provides $em, $revisions, $teachers, $translator, $garbageCollector, $centre, $errors, t(), flashSuccess(),
 * getMinRevision() and canEditRevisionMetadata().
 */
trait RevisionEditing
{
    #[LiveProp(writable: true)]
    public string $revisionPanelDocumentId = '';

    /** A document just landed on via search — briefly pulses instead of opening its revision panel. */
    #[LiveProp(writable: true)]
    public string $highlightedDocumentId = '';

    #[LiveProp(writable: true)]
    public string $editingRevisionId = '';

    #[LiveProp(writable: true)]
    public string $editVersionValue = '';

    /** Only editable by an admin/responsable de calidad — see canEditRevisionMetadata(). */
    #[LiveProp(writable: true)]
    public string $editUploadedById = '';

    /** Datetime-local input value ('Y-m-d\TH:i'). Only editable by an admin/responsable de calidad. */
    #[LiveProp(writable: true)]
    public string $editRevisedAtValue = '';

    /** Only deletable by an admin/responsable de calidad — see canEditRevisionMetadata(). */
    #[LiveProp(writable: true)]
    public string $confirmingDeleteRevisionId = '';

    #[LiveAction]
    public function cancelEditRevision(): void
    {
        $this->editingRevisionId = '';
        $this->errors            = [];
    }

    #[LiveAction]
    public function cancelDeleteRevision(): void
    {
        $this->confirmingDeleteRevisionId = '';
    }

    /** $revisionId '' leaves the document without an active revision; otherwise it must be an approved one of the document. */
    private function applyActiveRevision(Document $document, string $revisionId): void
    {
        $this->denyAccessUnlessGranted(FolderVoter::MANAGE, $document->getFolder());

        if ($revisionId === '') {
            $document->setActiveRevision(null);
            $this->em->flush();

            return;
        }

        $revision = $this->revisions->findByIdAndDocument($revisionId, $document);
        if ($revision === null || !$revision->isApproved()) {
            $this->errors = ['activeRevision' => $this->t('document.error.revision_not_approved')];

            return;
        }

        if ($this->modelUse->isLooseFile($revision)) {
            $this->errors = ['activeRevision' => $this->t('document.error.revision_not_the_model')];

            return;
        }

        $document->setActiveRevision($revision);
        $this->em->flush();
        $this->errors = [];
    }

    private function beginEditRevision(Document $document, string $revisionId): void
    {
        $this->denyAccessUnlessGranted(FolderVoter::MANAGE, $document->getFolder());
        $revision = $this->requireRevisionOf($document, $revisionId);

        $this->editingRevisionId = $revisionId;
        $this->editVersionValue  = (string) $revision->getVersion();
        if ($this->canEditRevisionMetadata()) {
            $this->editUploadedById   = $revision->getUploadedBy()->getId()->toRfc4122();
            $this->editRevisedAtValue = $revision->getRevisedAt()->format('Y-m-d\TH:i');
        }
    }

    private function storeEditedRevision(Document $document): void
    {
        $this->denyAccessUnlessGranted(FolderVoter::MANAGE, $document->getFolder());
        $revision = $this->requireRevisionOf($document, $this->editingRevisionId);

        $typed      = trim($this->editVersionValue);
        $newVersion = (int) $typed;
        // The floor only applies to a number being changed: a revision that already is "v0" stays editable if the centre later raises its minimum to 1.
        if ($typed === '' || !is_numeric($typed) || ($newVersion !== $revision->getVersion() && $newVersion < $this->getMinRevision())) {
            $this->errors = ['editRevision' => $this->translator->trans('document.error.invalid_version', ['%min%' => $this->getMinRevision()], 'admin')];

            return;
        }
        if ($newVersion !== $revision->getVersion() && $document->hasVersion($newVersion)) {
            $this->errors = ['editRevision' => $this->t('document.error.version_in_use')];

            return;
        }

        if ($this->canEditRevisionMetadata()) {
            $year    = $this->centre->getActiveAcademicYear();
            $teacher = $year === null ? null : $this->teachers->findByAcademicYearAndId($year, $this->editUploadedById);
            if ($teacher === null) {
                $this->errors = ['editRevision' => $this->t('document.error.uploaded_by_invalid')];

                return;
            }

            $revisedAt = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $this->editRevisedAtValue);
            if ($revisedAt === false) {
                $this->errors = ['editRevision' => $this->t('document.error.invalid_revised_at')];

                return;
            }

            // Whoever sent it cannot be the one who reviews it: it does not change hands meanwhile.
            if ($teacher !== $revision->getUploadedBy() && $revision->isPendingReview() && $revision->getSteps()->exists(static fn (int $i, ApprovalStep $s): bool => !$s->isPreparerDecides())) {
                $this->errors = ['editRevision' => $this->t('document.error.uploaded_by_checking')];

                return;
            }

            $revision->setUploadedBy($teacher);
            $revision->setRevisedAt($revisedAt);
        }

        $revision->setVersion($newVersion);
        $this->em->flush();

        $this->editingRevisionId = '';
        $this->errors            = [];
    }

    private function beginDeleteRevision(Document $document, string $revisionId): void
    {
        if (!$this->canEditRevisionMetadata()) {
            throw $this->createAccessDeniedException();
        }
        $this->requireRevisionOf($document, $revisionId);

        $this->confirmingDeleteRevisionId = $revisionId;
    }

    /** Only an admin/responsable de calidad may delete a revision outright — see canEditRevisionMetadata(). */
    private function removeConfirmedRevision(Document $document): void
    {
        if (!$this->canEditRevisionMetadata()) {
            throw $this->createAccessDeniedException();
        }
        $revision = $this->requireRevisionOf($document, $this->confirmingDeleteRevisionId);

        $this->confirmingDeleteRevisionId = '';

        if ($this->modelUse->isFilledInWith($revision)) {
            $this->errors = ['activeRevision' => $this->t('document.error.revision_filled_in')];

            return;
        }

        if ($document->getActiveRevision() === $revision) {
            $document->setActiveRevision(null);
        }

        $file = $revision->getFile();
        $document->getRevisions()->removeElement($revision);
        $this->em->remove($revision);
        $this->em->flush();

        $this->garbageCollector->deleteIfOrphaned($file);

        $this->flashSuccess($this->t('document.flash.revision_deleted'));
    }

    private function requireRevisionOf(Document $document, string $revisionId): DocumentRevision
    {
        return $this->revisions->findByIdAndDocument($revisionId, $document) ?? throw $this->createNotFoundException();
    }
}
