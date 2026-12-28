<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\FormModel;
use App\Repository\FormModelRepository;
use App\Repository\FormModelRevisionRepository;
use App\Repository\FormSubmissionRepository;

/**
 * What a model is needed for: the activities delivered with it and what was filled in with it, whatever the activity asks now — hidden
 * and in the trash too, since they can come back. While there is any, its document can go neither to the trash nor for good, on its own
 * or with its folder or section: an activity would be left with nothing to fill in, and what was delivered without what it was made
 * with. A model that is not used any more is kept in an obsolete folder.
 */
final class FormModelUse
{
    public function __construct(
        private readonly FormModelRepository $models,
        private readonly FormModelRevisionRepository $revisions,
        private readonly FormSubmissionRepository $submissions,
    ) {}

    /** @throws FormModelInUseException when $what is, or has in it, a model in use */
    public function refuseIfInUse(Document|Folder|DocumentSection $what): void
    {
        $centre = match (true) {
            $what instanceof Document => $what->getFolder()->getEducationalCentre(),
            default                   => $what->getEducationalCentre(),
        };
        $id = $what->getId()->toRfc4122();
        foreach ($this->models->findUses($centre) as $use) {
            if ($id === match (true) {
                $what instanceof Document => $use['document'],
                $what instanceof Folder   => $use['folder'],
                default                   => $use['section'],
            }) {
                throw new FormModelInUseException($use['name'], $use['activities']);
            }
        }
    }

    /** @return array<string, true> the ids of the documents of $centre that are models in use */
    public function documentsInUse(EducationalCentre $centre): array
    {
        return array_fill_keys(array_column($this->models->findUses($centre), 'document'), true);
    }

    public function modelOf(Document $document): ?FormModel
    {
        return $this->models->findByDocument($document);
    }

    /** Whether something was filled in with this revision of a model: it cannot be deleted. */
    public function isFilledInWith(DocumentRevision $revision): bool
    {
        $model = $this->revisions->findByRevision($revision);

        return $model !== null && $this->submissions->isRevisionUsed($model);
    }

    /** A file uploaded as a version of a model: it is not a revision of the model, so nothing could be filled in with it in force. */
    public function isLooseFile(DocumentRevision $revision): bool
    {
        return $this->models->findByDocument($revision->getDocument()) !== null && $this->revisions->findByRevision($revision) === null;
    }
}
