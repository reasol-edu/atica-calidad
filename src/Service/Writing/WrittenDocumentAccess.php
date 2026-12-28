<?php

declare(strict_types=1);

namespace App\Service\Writing;

use App\Entity\Document;
use App\Entity\DocumentDraft;
use App\Entity\Folder;
use App\Entity\Teacher;
use App\Service\DocumentTreeAccessChecker;

/**
 * Who may write documents in the application, and who sees one that is not published yet. The rules are those of uploading
 * (DocumentTreeAccessChecker): whoever may upload to a folder may write in it, and whoever may upload a new revision of a document may
 * edit it. Every route and every row of the tree asks here.
 */
final class WrittenDocumentAccess
{
    public function __construct(
        private readonly DocumentTreeAccessChecker $access,
    ) {}

    /**
     * Whether documents can be written in $folder at all, whoever asks: not in an activity's (its deliveries come through the activity),
     * and not where the allowed formats leave the PDF out, which is what publishing gives.
     */
    public static function isOfferedIn(Folder $folder): bool
    {
        return $folder->getActivity() === null && $folder->acceptsFile('documento.pdf', 'application/pdf');
    }

    public function canCreateIn(Teacher $teacher, Folder $folder): bool
    {
        return self::isOfferedIn($folder) && $this->access->canUploadToFolder($teacher, $folder);
    }

    /**
     * Whether $teacher may edit $document, whose draft (if it has one) is $draft: whoever may upload a new revision of it, plus — while it
     * has never been published, when there is no revision to be the uploader of — who started it, as long as they may still upload to
     * the folder.
     */
    public function canEdit(Teacher $teacher, Document $document, ?DocumentDraft $draft): bool
    {
        if ($this->access->canManageDocumentAsUploader($teacher, $document) || $this->access->canResubmitRejected($teacher, $document)) {
            return true;
        }

        return $draft !== null
            && $document->getRevisions()->isEmpty()
            && $draft->getCreatedBy()?->getId()->equals($teacher->getId()) === true
            && $this->access->canUploadToFolder($teacher, $document->getFolder());
    }

    /** Whether the folder's listing shows it to $teacher: always, unless it is a draft never published, which only whoever may edit it sees. */
    public function canSeeInFolder(Teacher $teacher, Document $document, ?DocumentDraft $draft): bool
    {
        return $draft === null || !$document->getRevisions()->isEmpty() || $this->canEdit($teacher, $document, $draft);
    }
}
