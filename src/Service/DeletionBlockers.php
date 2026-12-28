<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApprovalStepProfile;
use App\Entity\EducationalCentre;
use App\Entity\FormModel;
use App\Entity\SpecificProfile;
use App\Service\Form\FormDefinition;
use App\Repository\ActivityCompletionRepository;
use App\Repository\ActivityRepository;
use App\Repository\ActivitySlotRepository;
use App\Repository\DocumentRepository;
use App\Repository\ApprovalStepRepository;
use App\Repository\FormModelRepository;
use App\Repository\FormModelRevisionRepository;
use App\Repository\FormSubmissionRepository;
use App\Repository\IdSet;
use App\Repository\ImprovementActionRepository;
use App\Repository\IndicatorRepository;
use App\Repository\SpecificProfileAssignmentRepository;
use App\Repository\SpecificProfileRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * What keeps a list item, or a profile, from being deleted — and where to go to deal with it.
 *
 * Deleting either cascades (or sets to null) through the database: an activity loses the list it splits its submissions by, or the
 * dates of a value; a delivered document, a «marcada como hecha», a form (a draft too) or a step of an approval chain loses the
 * element, the value or the profile it was for, and quietly disappears from where it was shown. So none of that may be left behind:
 * the deletion is refused, and the screen lists what is in the way (grouped, with a link to each activity or document) so the person
 * can deal with it — or deactivate the item instead, which keeps the history.
 *
 * Every kind of use is read ONCE for the whole centre, as scalars (no entity is loaded), and tested in memory. A DOCUMENT in the trash
 * does not count (TrashFilter hides it): it is deleted as far as the screens go, and restored later it simply comes back without the
 * element or the profile (ActivitySlotCleanupListener drops its slot). An ACTIVITY in the trash does count: its slots, forms and
 * completions keep their foreign keys until it is deleted for good, so they are listed apart ('trash'), linked to the trash.
 *
 * The links open the activity or the document tree, which work on the centre selected in the session: the catalogue's own screens
 * take their centre from the URL, so with another centre selected a link would open that one (a known limit; it only happens to
 * someone who manages several centres).
 *
 * @phpstan-type Blocker array{group: string, label: string, count: int, url: string}
 */
final class DeletionBlockers
{
    public function __construct(
        private readonly ActivityRepository $activities,
        private readonly DocumentRepository $documents,
        private readonly ActivityCompletionRepository $completions,
        private readonly FormSubmissionRepository $submissions,
        private readonly ActivitySlotRepository $slots,
        private readonly ApprovalStepRepository $approvalSteps,
        private readonly SpecificProfileRepository $profiles,
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly FormModelRepository $models,
        private readonly FormModelRevisionRepository $modelRevisions,
        private readonly IndicatorRepository $indicators,
        private readonly ImprovementActionRepository $actions,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    /**
     * The list items of the centre its activities are configured with, its deliveries were made for (see the class) or a version waits to be
     * checked by («Revisado por»): what ListItemUsage::blocking() adds to the profiles and the teachers.
     *
     * @return array<string, true> RFC4122 ids
     */
    public function listItemsInUseByActivities(EducationalCentre $centre): array
    {
        $ids = [];
        foreach ($this->activityUses($centre) as $use) {
            foreach ($use['items'] as $id) {
                $ids[$id] = true;
            }
        }
        foreach ($this->approvalSteps->findOpenByCentre($centre) as $step) {
            foreach ($step->getProfiles() as $asked) {
                if ($asked->getListItem() !== null) {
                    $ids[$asked->getListItem()->getId()->toRfc4122()] = true;
                }
            }
        }
        $ids += $this->listItemsOfModelCircuits($centre);

        return $ids;
    }

    /**
     * What stands in the way of deleting these items (a branch: the item and all its descendants), as the screen lists it.
     *
     * @param list<string> $itemIds RFC4122 ids
     *
     * @return list<Blocker>
     */
    public function ofListItems(EducationalCentre $centre, array $itemIds): array
    {
        $ids     = array_fill_keys($itemIds, true);
        $centreId = $centre->getId()->toRfc4122();
        $blockers = [];

        foreach ($this->profiles->findByCentre($centre) as $profile) {
            $list = $profile->getListItem();
            if ($list !== null && isset($ids[$list->getId()->toRfc4122()])) {
                $blockers[] = $this->entry('profiles', $profile->getName(), $this->urls->generate('app_responsibilities_specific_profiles', ['centreId' => $centreId]));
            }
        }

        foreach ($this->assignments->findAllForCentre($centre) as $assignment) {
            $item = $assignment->getListItem();
            if ($item !== null && isset($ids[$item->getId()->toRfc4122()])) {
                $label      = \sprintf('%s · %s › %s', $assignment->getTeacher()->getName()->full(), $assignment->getSpecificProfile()->getName(), $item->getName());
                $blockers[] = $this->entry('teachers', $label, $this->urls->generate('app_responsibilities_assignments', ['centreId' => $centreId]));
            }
        }

        $hits      = [];
        $documents = [];
        foreach ($this->activityUses($centre) as $use) {
            if (array_intersect_key(array_flip($use['items']), $ids) === []) {
                continue;
            }
            if ($use['activity'] !== null) {
                $hits[] = ['group' => $use['kind'] === 'config' ? 'activities' : 'deliveries', 'activity' => $use['activity']];
            } elseif ($use['document'] !== null) {
                $documents[] = $use['document'];
            }
        }

        return [...$blockers, ...$this->activityEntries($hits, $centreId), ...$this->documentEntries($documents),
            ...$this->stepEntries($centre, static fn (ApprovalStepProfile $p): bool => isset($ids[$p->getListItem()?->getId()->toRfc4122() ?? ''])), ...$this->modelEntries($centre, static fn (array $asked): bool => isset($ids[$asked['item']]))];
    }

    /**
     * What stands in the way of deleting a profile: the teachers who hold it, the history recorded under it — the documents
     * delivered under it, its «marcadas como hechas», the forms owed by it (drafts too), the steps of approval chains it decides, the versions
     * waiting for it to check them —
     * and what would be left without it (ownedBy(): the approval chains of the models, the indicators and improvement actions it
     * answers for). Not what it is merely given permission for (folders, activities, events…): those rows go with it by design.
     *
     * @return list<Blocker>
     */
    public function ofProfile(SpecificProfile $profile): array
    {
        $centre    = $profile->getEducationalCentre();
        $centreId  = $centre->getId()->toRfc4122();
        $profileId = $profile->getId()->toRfc4122();
        $blockers  = [];

        foreach ($this->assignments->findAllForCentre($centre) as $assignment) {
            if ($assignment->getSpecificProfile() === $profile) {
                $item       = $assignment->getListItem();
                $label      = $assignment->getTeacher()->getName()->full() . ($item !== null ? ' › ' . $item->getName() : '');
                $blockers[] = $this->entry('teachers', $label, $this->urls->generate('app_responsibilities_assignments', ['centreId' => $centreId]));
            }
        }

        $activities = []; // one per delivery, document, completion, draft or approval step recorded under the profile
        $documents  = [];
        foreach ($this->documents->findListItemAndProfileReferences($centre) as $row) {
            if (self::id($row['profile']) === $profileId) {
                $activity = self::activityOf($row);
                if ($activity !== null) {
                    $activities[] = $activity;
                } else {
                    $documents[] = self::documentOf($row);
                }
            }
        }
        foreach (self::byCompletion($this->completions->findListItemAndProfileReferences($centre)) as $row) {
            if (self::id($row['profile']) === $profileId) {
                $activities[] = self::activityOf($row);
            }
        }
        $slots = $this->slotReferences($centre);
        foreach ($this->submissions->findSlotsByCentre($centre) as $row) {
            // A delivered form is already counted by its document; only the drafts are left.
            if (self::id($row['document']) === '' && ($slots[self::id($row['slot'])]['profile'] ?? '') === $profileId) {
                $activities[] = self::activityOf($row);
            }
        }
        foreach ($this->approvalSteps->findProfileReferences($centre) as $row) {
            if (self::id($row['profile']) === $profileId) {
                $activities[] = self::activityOf($row);
            }
        }
        $hits = [];
        foreach (array_filter($activities) as $activity) {
            $hits[] = ['group' => 'deliveries', 'activity' => $activity];
        }

        return [...$blockers, ...$this->activityEntries($hits, $centreId), ...$this->documentEntries($documents),
            ...$this->stepEntries($centre, static fn (ApprovalStepProfile $p): bool => $p->getSpecificProfile() === $profile), ...$this->ownedBy($profile)];
    }

    /**
     * What else would be left without the profile: the models whose approval chain (in force or in the draft) has a step decided
     * by it — a delivery would get a step nobody can decide —, and the indicators and improvement actions it answers for (set null).
     *
     * @return list<Blocker>
     */
    private function ownedBy(SpecificProfile $profile): array
    {
        $centre    = $profile->getEducationalCentre();
        $profileId = $profile->getId()->toRfc4122();
        $entries   = $this->modelEntries($centre, static fn (array $asked): bool => $asked['profile'] === $profileId);
        foreach ($this->indicators->findByResponsibleProfile($profile) as $indicator) {
            $entries[] = $this->entry('indicators', $indicator->getName(), $this->urls->generate('app_quality_indicator', ['id' => $indicator->getId()->toRfc4122()]));
        }
        foreach ($this->actions->findByResponsibleProfile($profile) as $action) {
            $label     = trim(($action->getCode() ?? '') . ' ' . mb_strimwidth($action->getDescription(), 0, 80, '…'));
            $entries[] = $this->entry('actions', $label, $this->urls->generate('app_quality_action', ['id' => $action->getId()->toRfc4122()]));
        }

        return $entries;
    }

    /**
     * Every use of the centre's list items by its activities: their configuration ('config': the lists they split by, their list of
     * elements, the values with dates of their own) and their deliveries ('delivery': documents — of an activity or not —, «marcadas
     * como hechas», forms, drafts included). Each with the ids it names and its activity (or, for a document outside any activity, the
     * document).
     *
     * @return list<array{kind: 'config'|'delivery', items: list<string>, activity: ?array{id: string, title: string, category: string, trashed: bool}, document: ?array{id: string, name: string, folder: string, section: string}}>
     */
    private function activityUses(EducationalCentre $centre): array
    {
        $uses  = [];
        $slots = $this->slotReferences($centre);
        foreach ($this->activities->findListItemUses($centre) as $row) {
            $uses[] = ['kind' => 'config', 'items' => [self::id($row['item'])], 'activity' => self::activityOf($row), 'document' => null];
        }
        foreach ($this->documents->findListItemAndProfileReferences($centre) as $row) {
            $items = self::nonEmpty([self::id($row['item']), ...($slots[self::id($row['slot'])]['items'] ?? [])]);
            if ($items !== []) {
                $activity = self::activityOf($row);
                $uses[]   = ['kind' => 'delivery', 'items' => $items, 'activity' => $activity, 'document' => $activity === null ? self::documentOf($row) : null];
            }
        }
        foreach (self::byCompletion($this->completions->findListItemAndProfileReferences($centre)) as $row) {
            $items = self::nonEmpty([self::id($row['item']), self::id($row['leaf']), ...$row['values']]);
            if ($items !== []) {
                $uses[] = ['kind' => 'delivery', 'items' => $items, 'activity' => self::activityOf($row), 'document' => null];
            }
        }
        foreach ($this->submissions->findSlotsByCentre($centre) as $row) {
            // A delivered form is already counted by its document (same slot); only the drafts are left.
            $items = self::id($row['document']) === '' ? ($slots[self::id($row['slot'])]['items'] ?? []) : [];
            if ($items !== []) {
                $uses[] = ['kind' => 'delivery', 'items' => $items, 'activity' => self::activityOf($row), 'document' => null];
            }
        }

        return $uses;
    }

    /**
     * What each slot of the centre names: its profile and the list items — subprofile, element, values of its combination.
     *
     * @return array<string, array{profile: string, items: list<string>}> by slot id
     */
    private function slotReferences(EducationalCentre $centre): array
    {
        $slots = [];
        foreach ($this->slots->findReferencesByCentre($centre) as $row) {
            $id = self::id($row['slot']);
            if (!isset($slots[$id])) {
                $slots[$id] = ['profile' => self::id($row['profile']), 'items' => self::nonEmpty([self::id($row['item']), self::id($row['element'])])];
            }
            $value = self::id($row['value']);
            if ($value !== '' && !in_array($value, $slots[$id]['items'], true)) {
                $slots[$id]['items'][] = $value;
            }
        }

        return $slots;
    }

    /**
     * The completion rows (one per value of its combination) folded into one per completion, with its values.
     *
     * @param list<array{id: mixed, item: mixed, leaf: mixed, value: mixed, profile: mixed, activity: mixed, title: string, category: mixed, trashed: mixed}> $rows
     *
     * @return list<array{item: mixed, leaf: mixed, values: list<string>, profile: mixed, activity: mixed, title: string, category: mixed, trashed: mixed}>
     */
    private static function byCompletion(array $rows): array
    {
        $completions = [];
        foreach ($rows as $row) {
            $id                  = self::id($row['id']);
            $completions[$id]  ??= ['item' => $row['item'], 'leaf' => $row['leaf'], 'values' => [], 'profile' => $row['profile'], 'activity' => $row['activity'], 'title' => $row['title'], 'category' => $row['category'], 'trashed' => $row['trashed']];
            $value               = self::id($row['value']);
            if ($value !== '') {
                $completions[$id]['values'][] = $value;
            }
        }

        return array_values($completions);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> without the empty ones, each once
     */
    private static function nonEmpty(array $ids): array
    {
        return array_values(array_unique(array_filter($ids, static fn (string $id): bool => $id !== '')));
    }

    /**
     * One entry per activity and group — the activities configured with what is deleted ('activities'), then the ones with deliveries
     * for it ('deliveries', with how many) —, linked to the activity. An activity in the trash still holds what was delivered for it
     * (until it is deleted for good): its deliveries go apart ('trash'), linked to the centre's trash, where it can be deleted.
     *
     * @param list<array{group: string, activity: array{id: string, title: string, category: string, trashed: bool}}> $hits
     *
     * @return list<Blocker>
     */
    private function activityEntries(array $hits, string $centreId): array
    {
        /** @var array<string, Blocker> $entries */
        $entries = [];
        foreach ($hits as ['group' => $group, 'activity' => $activity]) {
            if ($activity['trashed']) {
                $group = 'trash';
            }
            $key = $group . '|' . $activity['id'];
            if (isset($entries[$key])) {
                // How many deliveries; an activity configured with the item several ways (a dimension and dates) is just itself.
                $entries[$key]['count'] += $group === 'activities' ? 0 : 1;

                continue;
            }
            $url           = $group === 'trash'
                ? $this->urls->generate('app_trash_index', ['centreId' => $centreId])
                : $this->urls->generate('app_activities', ['category' => $activity['category'], 'activity' => $activity['id']]);
            $entries[$key] = ['group' => $group, 'label' => $activity['title'], 'count' => 1, 'url' => $url];
        }
        $order = ['activities' => 0, 'deliveries' => 1, 'trash' => 2];
        usort($entries, static fn (array $a, array $b): int => [$order[$a['group']] ?? 3, $a['label']] <=> [$order[$b['group']] ?? 3, $b['label']]);

        return $entries;
    }

    /**
     * One entry per document outside any activity, linked to where it is in the document tree.
     *
     * @param list<array{id: string, name: string, folder: string, section: string}> $documents
     *
     * @return list<Blocker>
     */
    private function documentEntries(array $documents): array
    {
        $entries = [];
        foreach ($documents as $document) {
            $url       = $this->urls->generate('app_document_tree', ['section' => $document['section'], 'folder' => $document['folder'], 'document' => $document['id']]);
            $entries[] = $this->entry('documents', $document['name'], $url);
        }

        return $entries;
    }

    /**
     * The documents with a version under way that has a step for somebody of what is deleted: it would be left without them.
     *
     * @param \Closure(ApprovalStepProfile): bool $asked
     *
     * @return list<Blocker>
     */
    private function stepEntries(EducationalCentre $centre, \Closure $asked): array
    {
        $entries = [];
        foreach ($this->approvalSteps->findOpenByCentre($centre) as $step) {
            $document = $step->getRevision()->getDocument();
            if (isset($entries[$document->getId()->toRfc4122()]) || !$step->getProfiles()->exists(static fn (int $i, ApprovalStepProfile $p): bool => $asked($p))) {
                continue;
            }
            $folder = $document->getFolder();

            $entries[$document->getId()->toRfc4122()] = $this->entry('checks', $document->getName(), $this->urls->generate('app_document_tree', [
                'section' => $folder->getDocumentSection()->getId()->toRfc4122(), 'folder' => $folder->getId()->toRfc4122(), 'document' => $document->getId()->toRfc4122(),
            ]));
        }

        return array_values($entries);
    }

    /**
     * The models whose circuit, in force or in the draft, asks for what is deleted.
     *
     * @param \Closure(array{profile: string, item: string}): bool $asks
     *
     * @return list<Blocker>
     */
    private function modelEntries(EducationalCentre $centre, \Closure $asks): array
    {
        $entries = [];
        foreach ($this->modelCircuits($centre) as ['model' => $model, 'asked' => $asked]) {
            if (array_any($asked, $asks)) {
                $entries[] = $this->entry('models', $model->getDocument()->getName(), $this->urls->generate('app_form_model_edit', ['id' => $model->getId()->toRfc4122()]));
            }
        }

        return $entries;
    }

    /** @return array<string, true> RFC4122 ids */
    private function listItemsOfModelCircuits(EducationalCentre $centre): array
    {
        $ids = [];
        foreach ($this->modelCircuits($centre) as ['asked' => $asked]) {
            foreach (array_filter(array_column($asked, 'item')) as $id) {
                $ids[$id] = true;
            }
        }

        return $ids;
    }

    /** @return list<array{model: FormModel, asked: list<array{profile: string, item: string}>}> whom the circuit of each model asks, in force or in the draft */
    private function modelCircuits(EducationalCentre $centre): array
    {
        $inForce = $this->modelRevisions->findAllInForceByCentre($centre);

        return array_map(static function (FormModel $model) use ($inForce): array {
            $revision = $inForce[$model->getId()->toRfc4122()] ?? null;
            $steps    = [...FormDefinition::approvalSteps($model->getDraftDefinition()), ...FormDefinition::approvalSteps($revision?->getDefinition() ?? [])];

            return ['model' => $model, 'asked' => array_merge(...array_column($steps, 'profiles'))];
        }, $this->models->findByCentre($centre));
    }

    /** @return Blocker */
    private function entry(string $group, string $label, string $url): array
    {
        return ['group' => $group, 'label' => $label, 'count' => 1, 'url' => $url];
    }

    /**
     * @param array{activity: mixed, title: ?string, category: mixed, trashed?: mixed} $row $trashed: when the activity went to the trash
     *
     * @return array{id: string, title: string, category: string, trashed: bool}|null
     */
    private static function activityOf(array $row): ?array
    {
        $id = self::id($row['activity']);

        return $id === '' ? null : ['id' => $id, 'title' => (string) $row['title'], 'category' => self::id($row['category']), 'trashed' => ($row['trashed'] ?? null) !== null];
    }

    /**
     * @param array{id: mixed, name: string, folder: mixed, section: mixed} $row
     *
     * @return array{id: string, name: string, folder: string, section: string}
     */
    private static function documentOf(array $row): array
    {
        return ['id' => self::id($row['id']), 'name' => $row['name'], 'folder' => self::id($row['folder']), 'section' => self::id($row['section'])];
    }

    /** An id as a scalar query returns it (Uuid, raw bytes or text, see IdSet), as RFC4122 text; '' for none. */
    private static function id(mixed $raw): string
    {
        return $raw === null ? '' : (string) array_key_first(IdSet::of([$raw]));
    }
}
