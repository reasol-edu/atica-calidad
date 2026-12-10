<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;

/**
 * Revision panel of a document in the tree: the document is found within its folder (requireFolder() + requireDocument()), then
 * RevisionEditing does the rest — the same as an activity's submissions.
 */
trait SectionRevisions
{
    use RevisionEditing;

    #[LiveAction]
    public function toggleRevisionPanel(#[LiveArg] string $id): void
    {
        $this->revisionPanelDocumentId = $this->revisionPanelDocumentId === $id ? '' : $id;
        $this->dispatchLocation();
    }

    #[LiveAction]
    public function setActiveRevision(#[LiveArg] string $folderId, #[LiveArg] string $id, #[LiveArg] string $revisionId = ''): void
    {
        $this->applyActiveRevision($this->requireDocument($this->requireFolder($folderId), $id), $revisionId);
    }

    #[LiveAction]
    public function startEditRevision(#[LiveArg] string $folderId, #[LiveArg] string $id, #[LiveArg] string $revisionId): void
    {
        $this->beginEditRevision($this->requireDocument($this->requireFolder($folderId), $id), $revisionId);
    }

    #[LiveAction]
    public function saveEditRevision(#[LiveArg] string $folderId, #[LiveArg] string $id): void
    {
        $this->storeEditedRevision($this->requireDocument($this->requireFolder($folderId), $id));
    }

    #[LiveAction]
    public function askDeleteRevision(#[LiveArg] string $folderId, #[LiveArg] string $id, #[LiveArg] string $revisionId): void
    {
        $this->beginDeleteRevision($this->requireDocument($this->requireFolder($folderId), $id), $revisionId);
    }

    #[LiveAction]
    public function deleteRevision(#[LiveArg] string $folderId, #[LiveArg] string $id): void
    {
        $this->removeConfirmedRevision($this->requireDocument($this->requireFolder($folderId), $id));
    }
}
