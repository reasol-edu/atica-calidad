<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use App\Repository\SpecificProfileAssignmentRepository;
use App\Repository\SpecificProfileRepository;

/**
 * Which list items of a centre are in use, for the places that decide what can be removed (deleting a branch, importing a list):
 * ONE query per kind of use for the whole centre, tested in memory per item, instead of one query per item and kind.
 */
final class ListItemUsage
{
    public function __construct(
        private readonly SpecificProfileRepository $profiles,
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly DeletionBlockers $blockers,
    ) {}

    /** @return array<string, true> items a profile takes its list from */
    public function profileLists(EducationalCentre $centre): array
    {
        return $this->profiles->findListItemIdsInUse($centre);
    }

    /**
     * Items that block a deletion: a profile takes its list from them, a teacher is assigned through them, an activity is configured
     * with them or something was delivered for them (DeletionBlockers, which also says which, for the screen).
     *
     * @return array<string, true>
     */
    public function blocking(EducationalCentre $centre): array
    {
        return $this->profiles->findListItemIdsInUse($centre) + $this->assignments->findAssignedListItemIds($centre)
            + $this->blockers->listItemsInUseByActivities($centre);
    }

    /**
     * Items that cannot be deleted (only deactivated) by an import: the blocking ones — which include the ones documents were uploaded
     * under, and everything else delivered for them.
     *
     * @return array<string, true>
     */
    public function keptByImports(EducationalCentre $centre): array
    {
        return $this->blocking($centre);
    }
}
