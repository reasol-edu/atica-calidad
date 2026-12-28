<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\DocumentRevision;
use App\Entity\FormSubmissionRevision;
use App\Repository\FormSubmissionRevisionRepository;
use App\Service\DocumentCreationService;

/**
 * The PDF of a delivered form once somebody has decided about it, for the header and footer that say who ({revisado_por},
 * {fecha_revisado}, {aprobado_por}). What was delivered stays as it was: the same revision of the model, the same data and lists.
 */
final class DeliveredPdf
{
    public function __construct(
        private readonly FormSubmissionRevisionRepository $revisions,
        private readonly FormPdfBuilder $pdf,
        private readonly FormLayoutResolver $layouts,
        private readonly FormListOptions $lists,
        private readonly FormAttachmentService $attachments,
        private readonly DocumentCreationService $documents,
    ) {}

    /** Makes it again when its header or footer names whoever decides. Does nothing for a rejected one or for any other document. The caller flushes. */
    public function refresh(DocumentRevision $revision): void
    {
        $filled = $revision->isRejected() ? null : $this->revisions->findByRevision($revision);
        $centre = $revision->getDocument()->getFolder()->getEducationalCentre();
        if ($filled === null || !$this->layouts->namesDeciders($filled->getModelRevision()->getDefinition(), $centre)) {
            return;
        }
        $revision->replaceFile($this->documents->storeFile($this->build($filled), 'application/pdf', $revision->getDocument()->getName() . '.pdf'));
    }

    private function build(FormSubmissionRevision $filled): string
    {
        $revision   = $filled->getRevision();
        $submission = $filled->getSubmission();
        $activity   = $submission->getActivity();
        $centre     = $revision->getDocument()->getFolder()->getEducationalCentre();
        $name       = $revision->getDocument()->getName();
        $definition = $this->lists->delivered($filled);

        return $this->pdf->buildForRevision($filled->getModelRevision(), $definition, $filled->getData(), $centre, $name, false, [
            'centre'   => $activity->getCategory()->getEducationalCentre()->getName(),
            'year'     => $submission->getCycleYear() . '-' . ($submission->getCycleYear() + 1),
            'activity' => $activity->getTitle(),
            'slot'     => $name,
            // The day it was delivered, as in the first one.
            'date'     => $revision->getRevisedAt()->format('d/m/Y'),
        ], $this->attachments->contents($submission, $definition, $filled->getData()), $this->layouts->peopleOf($revision));
    }
}
