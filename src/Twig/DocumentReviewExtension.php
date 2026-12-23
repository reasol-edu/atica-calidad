<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Document;
use App\Service\DocumentReviewSchedule;
use Twig\Attribute\AsTwigFunction;

/** How close a document's next review is, for the badge next to it in the document tree (see DocumentReviewSchedule). */
final class DocumentReviewExtension
{
    public function __construct(
        private readonly DocumentReviewSchedule $schedule,
    ) {}

    #[AsTwigFunction('next_review_state')]
    public function nextReviewState(Document $document): ?string
    {
        return $this->schedule->stateOf($document->getNextReviewAt());
    }
}
