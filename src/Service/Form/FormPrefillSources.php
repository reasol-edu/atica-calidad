<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\FormSubmission;
use App\Entity\FormSubmissionRevision;
use App\Entity\Teacher;
use App\Repository\FormSubmissionRevisionRepository;
use App\Service\DocumentTreeAccessChecker;

/**
 * The documents a draft may be copied from by choice of whoever fills it (besides the origin the activity sets): the latest delivery of
 * every other submission made with the same model in the centre, that the teacher can see. The same model on purpose: it copies by
 * identity key, so nothing is guessed (the copy by field names stays the activity's own setting, FormPrefiller). Also tells whether
 * what a draft was copied from has been delivered again since (`changed()`), so the page can say so.
 */
final class FormPrefillSources
{
    public function __construct(
        private readonly FormSubmissionRevisionRepository $revisions,
        private readonly DocumentTreeAccessChecker $access,
    ) {}

    /** @return list<FormSubmissionRevision> newest first */
    public function candidates(FormSubmission $draft, Teacher $teacher): array
    {
        $model  = $draft->getModelRevision()->getModel();
        $centre = $draft->getActivity()->getCategory()->getEducationalCentre();
        $found  = [];
        foreach ($this->revisions->findLatestDeliveredByModel($model, $centre) as $filled) {
            if ($filled->getSubmission()->getId()->equals($draft->getId())
                || !$this->access->canViewDocument($teacher, $filled->getRevision()->getDocument())
            ) {
                continue;
            }
            $found[] = $filled;
        }

        return $found;
    }

    /** The delivery the teacher chose, if it is one they may copy from this draft (never a guess from the browser: it is looked up again). */
    public function find(string $revisionId, FormSubmission $draft, Teacher $teacher): ?FormSubmissionRevision
    {
        foreach ($this->candidates($draft, $teacher) as $filled) {
            if ($filled->getRevision()->getId()->toRfc4122() === $revisionId) {
                return $filled;
            }
        }

        return null;
    }

    /**
     * Whether what the draft was copied from (`prefilledFrom`) has been delivered again since: its submission has a newer revision than
     * the one that was copied.
     *
     * @param array<string, mixed>|null $from
     */
    public function changed(?array $from): bool
    {
        $revisionId = FormDefinition::str($from['revisionId'] ?? '');
        $copied     = $revisionId === '' ? null : $this->revisions->findByRevisionId($revisionId);
        if ($copied === null) {
            return false;
        }
        $latest = $this->revisions->findLatest($copied->getSubmission());

        return $latest !== null && !$latest->getRevision()->getId()->equals($copied->getRevision()->getId());
    }
}
