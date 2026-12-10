<?php

declare(strict_types=1);

namespace App\Model;

use App\Entity\Activity;
use App\Entity\ActivitySubmissionScope;
use App\Entity\Folder;
use App\Entity\FormModel;
use App\Entity\ListItem;

/**
 * The activity form once checked (ActivityFormActions::readActivityForm()): everything a save writes that needed reading or validating,
 * with the entities already found within the centre. The plain fields (description, flags...) are read straight from the form when
 * applying.
 */
final readonly class ActivityFormInput
{
    /**
     * @param array<string, array{leaf: ListItem, startDay: int, startMonth: int, endDay: int, endMonth: int}> $deadlineOverrides by leaf id
     * @param array<string, Activity>                                                                      $deliverySources   by table key
     * @param list<ListItem>                                                                               $dimensions
     */
    public function __construct(
        public ?Activity $activity,
        public string $title,
        public ?ListItem $listItem,
        public int $startDay,
        public int $startMonth,
        public int $endDay,
        public int $endMonth,
        public array $deadlineOverrides,
        public ?Folder $folder,
        public bool $restricted,
        public ?FormModel $formModel,
        public array $deliverySources,
        public ActivitySubmissionScope $scope,
        public array $dimensions,
        public ?int $datedIndex,
        public bool $splitByElement,
    ) {}
}
