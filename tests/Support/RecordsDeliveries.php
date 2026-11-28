<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Activity;
use App\Entity\Document;
use App\Entity\Teacher;
use App\Model\ActivitySubmissionSlot;
use App\Service\ActivitySlots;
use App\Service\ActivitySubmissionSlotBuilder;

/**
 * For tests that build a delivered document by hand (new Document(...)) in an activity's folder: records it for one of the activity's
 * slots, as an upload does (ActivityController::uploadSubmissions() → ActivitySlots::findOrCreate()). A document is never matched to its
 * slot by its name: without this it would be delivered for nothing.
 */
trait RecordsDeliveries
{
    /**
     * Records $document as the delivery of the slot of $activity named $name (its own name by default) and owed by the same profile and
     * subprofile — and, in the Individual scope, by $teacher. Call it before persisting the document.
     */
    protected function deliverFor(Document $document, Activity $activity, ?string $name = null, ?Teacher $teacher = null, ?int $cycleYear = null): Document
    {
        $container = static::getContainer();
        /** @var ActivitySubmissionSlotBuilder $builder */
        $builder = $container->get(ActivitySubmissionSlotBuilder::class);
        /** @var ActivitySlots $slots */
        $slots = $container->get(ActivitySlots::class);

        foreach ($builder->buildSlots($activity) as $slot) {
            if ($slot->displayName !== ($name ?? $document->getName())
                || $slot->profile !== $document->getUploadProfile()
                || $slot->listItem !== $document->getUploadListItem()
                || ($teacher !== null && $slot->teacher !== null && $slot->teacher->getUserIdentifier() !== $teacher->getUserIdentifier())
            ) {
                continue;
            }
            $cycle = $cycleYear ?? $builder->cycleKeyFor($activity, $slot);
            $document->setActivitySlot($slots->findOrCreate($activity, $slot, $cycle));
            $document->setActivityCycleYear($cycle);

            return $document;
        }

        throw new \LogicException(\sprintf('No slot of «%s» is named «%s».', $activity->getTitle(), $name ?? $document->getName()));
    }

    /** Records $document as the delivery of $slot (one the test already holds). Call it before persisting the document. */
    protected function deliverForSlot(Document $document, Activity $activity, ActivitySubmissionSlot $slot): Document
    {
        $container = static::getContainer();
        /** @var ActivitySubmissionSlotBuilder $builder */
        $builder = $container->get(ActivitySubmissionSlotBuilder::class);
        /** @var ActivitySlots $slots */
        $slots = $container->get(ActivitySlots::class);

        return $document->setActivitySlot($slots->findOrCreate($activity, $slot, $builder->cycleKeyFor($activity, $slot)));
    }
}
