<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ActivitySlot;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\EventListener\DocumentFileIndexingListener;
use App\Model\ApprovalStepPlan;
use App\Model\ProfileAssignmentRow;
use App\Repository\DocumentFileRepository;
use App\Repository\DocumentRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Shared "store a file, create a Document with its first revision" logic, extracted from
 * FolderController::upload() so both the document tree's own new-document upload and the
 * activities feature's submission upload (see ActivityController) — which needs a
 * server-computed name instead of one derived from the uploaded file — can create a Document the
 * same way, rather than duplicating the dedup/revision/auto-activate rules in two places.
 */
final class DocumentCreationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DocumentFileRepository $documentFiles,
        private readonly DocumentRepository $documents,
        private readonly DocumentVersioning $versioning,
        private readonly DocumentFileIndexingListener $indexing,
    ) {}

    /**
     * Deduplicates by SHA-256 content hash: reuses an existing DocumentFile if one already matches, stored or only persisted
     * earlier in this same unit of work (two equal files in one upload are one file). Persists but never flushes: the caller's
     * flush saves the file together with whatever uses it, and DocumentFileIndexingListener then hands a new one to the worker.
     */
    public function storeFile(string $content, string $mimeType, string $originalFilename): DocumentFile
    {
        $hash         = hash('sha256', $content);
        $documentFile = $this->pendingFile($hash) ?? $this->documentFiles->findByHash($hash);
        if ($documentFile === null) {
            $documentFile = new DocumentFile($hash, $content, $mimeType, $originalFilename, strlen($content));
            $this->em->persist($documentFile);
            $this->indexing->queue($documentFile);
        }

        return $documentFile;
    }

    /** A file with $hash persisted but not flushed yet: findByHash() only sees the database. */
    private function pendingFile(string $hash): ?DocumentFile
    {
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof DocumentFile && $entity->getHash() === $hash) {
                return $entity;
            }
        }

        return null;
    }

    /** The documents of $folder persisted but not flushed yet: nextPositionInFolder() only counts the stored ones. */
    private function pendingDocumentsIn(Folder $folder): int
    {
        $count = 0;
        foreach ($this->em->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Document && $entity->getFolder() === $folder) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Creates a brand-new Document in $folder with its first revision, activating it immediately
     * unless the folder requires review. Persists but never flushes — callers batch their own
     * flush, so several documents can be created atomically in one request. $version defaults to the
     * lowest number the centre allows (DocumentVersioning: 1, or 0 where the first edition is "v0"),
     * which is the only choice offered anywhere except the document tree's own "upload a new
     * document" dropzone, which lets whoever is creating it pick a starting version.
     */
    public function createWithFirstRevision(
        Folder $folder,
        string $name,
        ?SpecificProfile $profile,
        ?ListItem $listItem,
        UploadedFile $file,
        Teacher $uploader,
        ?int $version = null,
        ?ActivitySlot $slot = null,
        ?ProfileAssignmentRow $reviewer = null,
    ): Document {
        $content      = (string) file_get_contents($file->getPathname());
        $documentFile = $this->storeFile($content, $file->getMimeType() ?? 'application/octet-stream', $file->getClientOriginalName());

        return $this->createFromStoredFile($folder, $name, $profile, $listItem, $documentFile, $uploader, $version, null, $slot, $reviewer);
    }

    /**
     * The same as createWithFirstRevision() for a file already stored (the PDF a filled document generates). $slot is the activity
     * submission it is (ActivitySlots::findOrCreate()), set before persisting: the document takes its cycle from it
     * (DocumentActivityCycleListener).
     *
     * @param ?list<ApprovalStepPlan> $circuit  what it has to go through instead of the circuit of the folder (a model's own)
     * @param ?ProfileAssignmentRow   $reviewer who has to look at it before that («Revisado por»)
     */
    public function createFromStoredFile(
        Folder $folder,
        string $name,
        ?SpecificProfile $profile,
        ?ListItem $listItem,
        DocumentFile $documentFile,
        Teacher $uploader,
        ?int $version = null,
        ?array $circuit = null,
        ?ActivitySlot $slot = null,
        ?ProfileAssignmentRow $reviewer = null,
    ): Document {
        $version ??= $this->versioning->minimum($folder->getEducationalCentre());

        $document = new Document($folder, $name);
        $document->setUploadProfile($profile, $listItem);
        $document->setActivitySlot($slot);
        // Counted before persisting it: the earlier documents of the same batch, not flushed yet, take the positions before.
        $document->setPosition($this->documents->nextPositionInFolder($folder) + $this->pendingDocumentsIn($folder));
        $this->em->persist($document);

        $circuit       = self::circuitFor($folder, $circuit, $reviewer);
        $pendingReview = $circuit !== [];
        $revision      = new DocumentRevision($document, $version, $documentFile, $pendingReview, $uploader, $circuit);
        $this->em->persist($revision);
        // DocumentRevision's constructor only sets its own $document reference (the owning
        // side); this manually keeps Document::$revisions consistent too, so a caller that
        // inspects the returned Document right away (getPendingRevision(), etc.) — instead of
        // reloading it fresh from the database, where Doctrine would hydrate this collection
        // itself — sees the revision it just created.
        $document->getRevisions()->add($revision);

        if (!$pendingReview) {
            $document->setActiveRevision($revision);
        }

        return $document;
    }

    /**
     * A new revision of an existing document, with the next version number (or $version, already checked): pending when the folder requires review, active at
     * once otherwise (the same rule as an upload in the tree). Persists but never flushes, and does not notify the reviewers.
     *
     * @param ?list<ApprovalStepPlan> $circuit  see createFromStoredFile()
     * @param ?ProfileAssignmentRow   $reviewer see createFromStoredFile()
     */
    public function addRevision(Document $document, DocumentFile $documentFile, Teacher $uploader, ?string $description = null, ?array $circuit = null, ?int $version = null, ?ProfileAssignmentRow $reviewer = null): DocumentRevision
    {
        $circuit       = self::circuitFor($document->getFolder(), $circuit, $reviewer);
        $pendingReview = $circuit !== [];
        $revision      = new DocumentRevision($document, $version ?? $document->getNextVersion(), $documentFile, $pendingReview, $uploader, $circuit);
        $revision->setDescription($description);
        $this->em->persist($revision);
        $document->getRevisions()->add($revision);

        if (!$pendingReview) {
            $document->setActiveRevision($revision);
        }

        return $revision;
    }

    /**
     * What a new revision goes through before it is in force; empty when it is in force at once.
     *
     * @param ?list<ApprovalStepPlan> $circuit
     *
     * @return list<ApprovalStepPlan>
     */
    private static function circuitFor(Folder $folder, ?array $circuit, ?ProfileAssignmentRow $reviewer): array
    {
        return [...($reviewer === null ? [] : [ApprovalStepPlan::priorReview($reviewer)]), ...($circuit ?? $folder->getApprovalPlan())];
    }
}
