<?php

declare(strict_types=1);

namespace App\Service\Form;

use App\Entity\Activity;
use App\Entity\FormSubmissionRevision;
use App\Model\ActivitySubmissionSlot;
use App\Repository\FormSubmissionRepository;
use App\Repository\FormSubmissionRevisionRepository;
use App\Repository\ListItemRepository;
use App\Service\ActivitySubmissionSlotBuilder;
use App\Service\SlotResponsibility;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The tables of deliveries («Una por entrega de otra actividad», FormDefinition mode `delivered`): a row per delivery of another
 * activity — the one the activity chose for the table (Activity::getDeliverySource()) — with the values of the named fields its
 * columns read and the state of each delivery. The server reads them (read()) when a draft is opened, when «Actualizar» is pressed
 * and when it is delivered, and writes them into the draft's data (inject()): the cells into `tables[<table key>]`, like any other
 * cell, and where they came from into `sources[<table key>]`:
 *
 *   sources[<table key>] = { activity: ?<activity id>, title, at: <ISO date>, assumedAll: bool, teachersAsked: bool,
 *                            rows: [ { key, slot, label, status: delivered|draft|none, approval: pending|approved|rejected|null,
 *                                      revision: ?<DocumentRevision id>, version: ?int, document: ?<Document id>, teachers: [names] } ] }
 *
 * The browser never reads a delivery: it draws what is in the data. Saving never reads either (an autosave every few seconds cannot
 * query deliveries): it keeps what the draft already had (keepSaved()). The rows of the table are in `sources`, and the definition only
 * gets them from there (rowsFromData()), for a draft and for a delivered revision alike.
 *
 * Not called «fuente» on purpose: that word is the lists' (FormSourceChoices, «fuente automática»).
 */
final class FormDeliveredRows
{
    /** The UUID namespace of the row keys: Uuid::v5(ROW_KEY_NAMESPACE, slot key), the same row for the same slot whatever the order. (Not called NAMESPACE: PHP 8.6 deprecates it.) */
    public const string ROW_KEY_NAMESPACE = '4b1f6f0e-7a51-4c1e-9d0b-2f6a3c8e5d17';

    /** `partial`: a row of columns pinned to values (readByValue()) with some of them delivered. */
    public const array STATUSES  = ['delivered', 'partial', 'draft', 'none'];
    public const array APPROVALS = ['pending', 'approved', 'rejected'];

    public function __construct(
        private readonly ActivitySubmissionSlotBuilder $slots,
        private readonly FormSubmissionRepository $submissions,
        private readonly FormSubmissionRevisionRepository $revisions,
        private readonly ListItemRepository $items,
        private readonly SlotResponsibility $responsibility,
        private readonly ClockInterface $clock,
    ) {}

    // ── Reading ──────────────────────────────────────────────────────────────

    /**
     * What every table of deliveries of the definition shows now for the document of $slotKey of $activity in $cycleYear: by table
     * key, `sources` (what goes into data.sources) and `values` (the cells read, by row key and column key; only the ones with a value)
     * and `columns` (the keys of the columns that read a delivery, the cells inject() replaces).
     *
     * The deliveries of the cycle of the activity (activities recur every academic year: the same year here and there). Building the
     * slots of the activity and two queries per activity read, whatever the number of rows (never a query per row).
     *
     * @param array<string, mixed>                                                                                                    $definition
     * @param array<string, array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>}> $cache what was
     *                                                                                                                                                  loaded of each source activity, to share between reads of one request
     *
     * @return array<string, array{sources: array<string, mixed>, values: array<string, array<string, mixed>>, columns: list<string>}>
     */
    public function read(array $definition, Activity $activity, int $cycleYear, string $slotKey, array &$cache = []): array
    {
        $readings = [];
        $now      = $this->clock->now()->format(\DateTimeInterface::ATOM);

        foreach (self::tables($definition) as $block) {
            $key     = FormDefinition::str($block['key'] ?? '');
            $columns = self::sourceColumns($block);
            $source  = $activity->getDeliverySource($key);
            if ($source === null || $source->getId()->equals($activity->getId())) {
                $readings[$key] = ['sources' => ['activity' => null, 'title' => '', 'at' => $now, 'assumedAll' => false, 'rows' => []], 'values' => [], 'columns' => array_keys($columns)];
                continue;
            }

            $id      = $source->getId()->toRfc4122();
            $loaded  = $cache[$id . '|' . $cycleYear] ??= $this->load($source, $cycleYear);
            // The lists both activities split their submissions by (the same root): only the deliveries with this document's value
            // of each — the report of the 1ª reads the reviews of the 1ª.
            ['match' => $match, 'positions' => $positions] = self::sharedValues($activity, $source, $slotKey);
            // Columns pinned to values of a list: that list is spread across the columns, so it never narrows the rows (even when
            // the document has a value of it too).
            $pinned   = self::pinnedValues($block);
            $position = $pinned === [] ? null : $this->pinnedPosition($source, $pinned);
            if ($position !== null && isset($positions[$position])) {
                unset($positions[$position], $match[$source->getDimensions()[$position]->getList()->getRoot()->getId()->toRfc4122()]);
            }
            // Only the slots with the first shared value (indexed once per source): a list of many rows does not walk every slot each time.
            $pool = $loaded['slots'];
            foreach ($positions as $position => $valueId) {
                $pool = $loaded['byValue'][$position][$valueId] ?? [];
                break;
            }
            $candidates = array_values(array_filter($pool, static function (ActivitySubmissionSlot $slot) use ($positions): bool {
                foreach ($positions as $position => $valueId) {
                    if (($slot->combination[$position] ?? null)?->getId()->toRfc4122() !== $valueId) {
                        return false;
                    }
                }

                return true;
            }));
            ['slots' => $slots, 'assumedAll' => $assumedAll] = $this->inScope($candidates, $source, FormDefinition::str($block['sourceScope'] ?? 'own'), $slotKey, $positions === []);

            // A table of the source (piece 3): a row per row of that table in each delivery. Columns pinned to a value of a list the
            // source splits by: one row per delivery without that list, a column per value. Otherwise, a row per delivery.
            ['rows' => $rows, 'values' => $values] = self::sourceTable($block) !== ''
                ? $this->readByTable($source, $slots, self::sourceTable($block), $columns, $loaded, array_keys($positions))
                : ($pinned !== []
                    ? $this->readByValue($source, $slots, $pinned, $columns, $loaded, array_keys($positions), $position)
                    : $this->readBySlot($source, $slots, $columns, $loaded, array_keys($positions)));

            $readings[$key] = [
                'sources' => ['activity' => $id, 'title' => $source->getTitle(), 'at' => $now, 'assumedAll' => $assumedAll, 'teachersAsked' => $source->isTeachersDeliver(), 'rows' => $rows]
                    + ($match === [] ? [] : ['match' => $match, 'within' => $this->valueNames($activity, $match)]),
                'values'  => $values,
                'columns' => array_keys($columns),
            ];
        }

        return $readings;
    }

    /**
     * One row per delivery (slot) of the source.
     *
     * @param list<ActivitySubmissionSlot>                                                                                                                                      $slots
     * @param array<string, string>                                                                                                                                             $columns
     * @param array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>} $loaded
     * @param list<int>                                                                                                                                                         $shared the positions of the lists both activities share (left out of the names)
     *
     * @return array{rows: list<array<string, mixed>>, values: array<string, array<string, mixed>>}
     */
    private function readBySlot(Activity $source, array $slots, array $columns, array $loaded, array $shared): array
    {
        // A name that two rows of this table share says whose each one is («FP › 2ª — Jefe/a de Departamento Sanidad»).
        $names  = array_count_values(array_map(static fn (ActivitySubmissionSlot $s): string => self::rowLabel($s, $shared, false), $slots));
        $rows   = [];
        $values = [];
        foreach ($slots as $slot) {
            $slotKeyOf = $slot->key();
            $rowKey    = self::rowKey($slotKeyOf);
            $filled    = $loaded['delivered'][$slotKeyOf] ?? null;
            $revision  = $filled?->getRevision();
            $rows[]    = [
                'key'      => $rowKey,
                'slot'     => $slotKeyOf,
                'label'    => self::rowLabel($slot, $shared, ($names[self::rowLabel($slot, $shared, false)] ?? 0) > 1),
                'status'   => $filled !== null ? 'delivered' : (($loaded['drafts'][$slotKeyOf] ?? false) ? 'draft' : 'none'),
                'approval' => $revision === null ? null : ($revision->isRejected() ? 'rejected' : ($revision->isPendingReview() ? 'pending' : 'approved')),
                'revision' => $revision?->getId()->toRfc4122(),
                'version'  => $revision?->getVersion(),
                'document' => $revision?->getDocument()->getId()->toRfc4122(),
                'teachers' => array_map(static fn ($t): string => $t->getName()->full(), $this->responsibility->teachersOf($source, $slot)),
            ];
            if ($filled !== null) {
                $cells = $this->cells($filled, $columns);
                if ($cells !== []) {
                    $values[$rowKey] = $cells;
                }
            }
        }

        return ['rows' => $rows, 'values' => $values];
    }

    /**
     * One row per ROW of a table of each delivery of the source (the timing of the subject, say): the columns read the columns of that
     * table by their internal name; the delivery is the row's «procedencia» (its label). A delivery that is not there yet, or whose
     * table has no row with anything in the columns read, is one row with no cells, so it still shows (and counts as pending).
     * The row's key comes from the delivery and the row of the table: the same row, the same key, whatever the order.
     *
     * @param list<ActivitySubmissionSlot>                                                                                                                                      $slots
     * @param array<string, string>                                                                                                                                             $columns column key → name of the column of the source table
     * @param array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>} $loaded
     * @param list<int>                                                                                                                                                         $shared
     *
     * @return array{rows: list<array<string, mixed>>, values: array<string, array<string, mixed>>}
     */
    private function readByTable(Activity $source, array $slots, string $table, array $columns, array $loaded, array $shared): array
    {
        $names  = array_count_values(array_map(static fn (ActivitySubmissionSlot $s): string => self::rowLabel($s, $shared, false), $slots));
        $rows   = [];
        $values = [];
        foreach ($slots as $slot) {
            $slotKeyOf = $slot->key();
            $filled    = $loaded['delivered'][$slotKeyOf] ?? null;
            $revision  = $filled?->getRevision();
            $meta      = [
                'slot'     => $slotKeyOf,
                'label'    => self::rowLabel($slot, $shared, ($names[self::rowLabel($slot, $shared, false)] ?? 0) > 1),
                'status'   => $filled !== null ? 'delivered' : (($loaded['drafts'][$slotKeyOf] ?? false) ? 'draft' : 'none'),
                'approval' => $revision === null ? null : ($revision->isRejected() ? 'rejected' : ($revision->isPendingReview() ? 'pending' : 'approved')),
                'revision' => $revision?->getId()->toRfc4122(),
                'version'  => $revision?->getVersion(),
                'document' => $revision?->getDocument()->getId()->toRfc4122(),
                'teachers' => array_map(static fn ($t): string => $t->getName()->full(), $this->responsibility->teachersOf($source, $slot)),
            ];

            $found = 0;
            foreach ($filled === null ? [] : $this->tableCells($filled, $table, $columns) as $sourceRow => $cells) {
                $rowKey          = self::rowKey($slotKeyOf . '|' . $sourceRow);
                $rows[]          = ['key' => $rowKey, 'source' => $sourceRow] + $meta;
                $values[$rowKey] = $cells;
                ++$found;
            }
            if ($found === 0) {
                $rows[] = ['key' => self::rowKey($slotKeyOf), 'source' => ''] + $meta;
            }
        }

        return ['rows' => $rows, 'values' => $values];
    }

    /**
     * The rows of the table $table (by its internal name) in the data a delivery was filled with, as the cells the columns read: by
     * the row's own key, the cell of each column (those without a value left out); the rows that give none are left out. A table or a
     * column that is not in that revision of the model, or whose type does not fit, is nothing — never an error.
     *
     * @param array<string, string> $columns column key → name of the column of the source table
     *
     * @return array<string, array<string, mixed>>
     */
    private function tableCells(FormSubmissionRevision $filled, string $table, array $columns): array
    {
        $modelRevision = $filled->getModelRevision();
        $tables        = $this->namedTables[$modelRevision->getId()->toRfc4122()] ??= self::namedTables($modelRevision->getDefinition());
        $def           = $tables[$table] ?? null;
        if ($def === null) {
            return [];
        }
        $data     = FormDefinition::map($filled->getData()['tables'] ?? null) ?? [];
        $snapshot = $filled->getOptionsSnapshot() ?? [];

        $out = [];
        foreach (FormDefinition::listOf($data[FormDefinition::str($def['block']['key'] ?? '')] ?? []) as $at => $row) {
            $cells = [];
            foreach ($columns as $columnKey => $name) {
                $column = $def['columns'][$name] ?? null;
                if ($column === null) {
                    continue;
                }
                $value = self::value($column, $row[FormDefinition::str($column['key'] ?? '')] ?? null, $snapshot);
                if ($value !== null) {
                    $cells[$columnKey] = $value;
                }
            }
            if ($cells !== []) {
                $rowKey = FormDefinition::str($row['_key'] ?? '');
                $out[$rowKey !== '' ? $rowKey : 'n' . $at] = $cells;
            }
        }

        return $out;
    }

    /** @var array<string, array<string, array{block: array<string, mixed>, columns: array<string, array<string, mixed>>}>> the tables by name, by model revision id */
    private array $namedTables = [];

    /**
     * The tables of a definition a table of deliveries can read the rows of, by their internal name: those of the document itself
     * (not inside a repeating section) that have a name, with their columns that have a name and a type a column can show, by name.
     * Double-entry tables, tables of deliveries and the columns they read are left out.
     *
     * @param array<string, mixed> $definition
     *
     * @return array<string, array{block: array<string, mixed>, columns: array<string, array<string, mixed>>}>
     */
    public static function namedTables(array $definition): array
    {
        $out   = [];
        $visit = static function (mixed $sections) use (&$visit, &$out): void {
            foreach (FormDefinition::listOf($sections) as $section) {
                if (FormDefinition::map($section['repeat'] ?? null) !== null) {
                    continue;
                }
                foreach (FormDefinition::listOf($section['blocks'] ?? []) as $block) {
                    $name = FormDefinition::str($block['name'] ?? '');
                    if (($block['type'] ?? '') !== 'table' || $name === '' || isset($out[$name]) || in_array($block['mode'] ?? '', ['matrix', 'delivered'], true)) {
                        continue;
                    }
                    $columns = [];
                    foreach (FormDefinition::listOf($block['columns'] ?? []) as $column) {
                        $columnName = FormDefinition::str($column['name'] ?? '');
                        if ($columnName !== '' && self::columnTypeFor(FieldType::of($column)) !== null) {
                            $columns[$columnName] ??= $column;
                        }
                    }
                    $out[$name] = ['block' => $block, 'columns' => $columns];
                }
                $visit($section['children'] ?? []);
            }
        };
        $visit($definition['sections'] ?? []);

        return $out;
    }

    /**
     * The internal name of the table of the source whose rows this table of deliveries shows; '' = a row per delivery.
     *
     * @param array<string, mixed> $block
     */
    public static function sourceTable(array $block): string
    {
        return FormDefinition::str($block['sourceTable'] ?? '');
    }

    /**
     * The position, among the source's dimensions, of the list the pinned values belong to; null when none of them is of a list the
     * source splits by.
     *
     * @param array<string, string> $pinned value id by column key
     */
    private function pinnedPosition(Activity $source, array $pinned): ?int
    {
        $index = $this->items->indexByCentre($source->getCategory()->getEducationalCentre());
        foreach (array_unique($pinned) as $valueId) {
            $root = ($index[$valueId] ?? null)?->getRoot();
            foreach ($source->getDimensions() as $at => $dimension) {
                if ($root !== null && $dimension->getList()->getRoot()->identityKey() === $root->identityKey()) {
                    return $at;
                }
            }
        }

        return null;
    }

    /**
     * The columns of a table that read the delivery of one value of a list (`sourceValue`), by column key.
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, string>
     */
    public static function pinnedValues(array $block): array
    {
        $out = [];
        foreach (FormDefinition::listOf($block['columns'] ?? []) as $column) {
            $value = FormDefinition::str($column['sourceValue'] ?? '');
            if ($value !== '' && FormDefinition::str($column['sourceField'] ?? '') !== '') {
                $out[FormDefinition::str($column['key'] ?? '')] = $value;
            }
        }

        return $out;
    }

    /**
     * One row per delivery of the source WITHOUT the list the pinned columns take their values from: the review of Física in the 1ª,
     * the 2ª and the Ordinaria is one row, and each pinned column reads the delivery of its value («Cumplimiento en la 1ª»). A column
     * not pinned reads nothing here (the model says so). The row's state: `delivered` when every pinned value is, `partial` when some
     * is, else `draft` or `none`; `revisions` holds the revision read for each value (what «Hay datos más recientes» compares).
     *
     * When the pinned values are not of a list the source splits by, the table has no rows.
     *
     * @param list<ActivitySubmissionSlot>                                                                                                                                      $slots
     * @param array<string, string>                                                                                                                                             $pinned  value id by column key
     * @param array<string, string>                                                                                                                                             $columns field name by column key
     * @param array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>} $loaded
     * @param list<int>                                                                                                                                                         $shared
     *
     * @return array{rows: list<array<string, mixed>>, values: array<string, array<string, mixed>>}
     */
    private function readByValue(Activity $source, array $slots, array $pinned, array $columns, array $loaded, array $shared, ?int $position): array
    {
        if ($position === null) {
            return ['rows' => [], 'values' => []];
        }

        // The deliveries of one element (and the other lists' values), each by its value of the pinned list.
        $groups = [];
        foreach ($slots as $slot) {
            $value = $slot->combination[$position] ?? null;
            if ($value === null) {
                continue;
            }
            $rest = $slot->combination;
            unset($rest[$position]);
            $group = implode(':', [
                $slot->profile->getId()->toRfc4122(),
                $slot->listItem?->getId()->toRfc4122() ?? '',
                $slot->nameListItem?->getId()->toRfc4122() ?? '',
                $slot->teacher?->getId()->toRfc4122() ?? '',
            ]) . ($rest === [] ? '' : ':' . implode('+', array_map(static fn ($v): string => $v->getId()->toRfc4122(), $rest)));
            $groups[$group][$value->getId()->toRfc4122()] = $slot;
        }

        $hidden = [...$shared, $position];
        $label  = static fn (ActivitySubmissionSlot $s, bool $owner): string => self::rowLabel($s, $hidden, $owner);
        $names  = array_count_values(array_map(static fn (array $g): string => $label(reset($g), false), $groups));
        $rows   = [];
        $values = [];
        foreach ($groups as $group => $byValue) {
            $first     = reset($byValue);
            $rowKey    = self::rowKey($group);
            $revisions = [];
            $delivered = 0;
            $drafts    = false;
            foreach (array_unique($pinned) as $valueId) {
                $slot   = $byValue[$valueId] ?? null;
                $filled = $slot === null ? null : ($loaded['delivered'][$slot->key()] ?? null);
                $revisions[$valueId] = $filled?->getRevision()->getId()->toRfc4122();
                $delivered += $filled !== null ? 1 : 0;
                $drafts = $drafts || ($slot !== null && ($loaded['drafts'][$slot->key()] ?? false));
            }
            foreach ($pinned as $columnKey => $valueId) {
                $slot   = $byValue[$valueId] ?? null;
                $filled = $slot === null ? null : ($loaded['delivered'][$slot->key()] ?? null);
                if ($filled !== null && isset($columns[$columnKey])) {
                    $values[$rowKey] = ($values[$rowKey] ?? []) + $this->cells($filled, [$columnKey => $columns[$columnKey]]);
                }
            }
            $rows[] = [
                'key'       => $rowKey,
                'slot'      => '',
                'label'     => $label($first, ($names[$label($first, false)] ?? 0) > 1),
                'status'    => $delivered === \count($revisions) ? 'delivered' : ($delivered > 0 ? 'partial' : ($drafts ? 'draft' : 'none')),
                'approval'  => null,
                'revision'  => null,
                'version'   => null,
                'document'  => null,
                'revisions' => $revisions,
                'teachers'  => array_map(static fn ($t): string => $t->getName()->full(), $this->responsibility->teachersOf($source, $first)),
            ];
        }

        return ['rows' => $rows, 'values' => $values];
    }

    /**
     * How many of the deliveries a delivered document's tables read have something newer now: a delivered revision other than the one
     * read, or a delivery that has come into the table since (delivered). Drafts, approvals and who teaches do not count: only data. By
     * the title of each source activity with any, for the warning «Hay datos más recientes en 3 entregas de «…»».
     *
     * $cache is shared with read(): to check the deliveries of a list, each source activity and year is loaded once.
     *
     * @param array<string, array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>}> $cache
     *
     * @return array{count: int, titles: list<string>}
     */
    public function outdated(FormSubmissionRevision $filled, array &$cache = []): array
    {
        $definition = $filled->getModelRevision()->getDefinition();
        if (self::tables($definition) === []) {
            return ['count' => 0, 'titles' => []];
        }
        $submission = $filled->getSubmission();
        $stored     = FormDefinition::map($filled->getData()['sources'] ?? null) ?? [];
        $count      = 0;
        $titles     = [];
        foreach ($this->read($definition, $submission->getActivity(), $submission->getCycleYear(), $submission->getSlotKey(), $cache) as $key => $reading) {
            // The revisions each row read, by value ('' for a row of one delivery; a row of pinned columns has one per value).
            $revisionsOf = static fn (array $row): array => is_array($row['revisions'] ?? null) ? $row['revisions'] : ['' => $row['revision'] ?? null];
            $read        = [];
            foreach (FormDefinition::listOf((FormDefinition::map($stored[$key] ?? null) ?? [])['rows'] ?? []) as $row) {
                $read[FormDefinition::str($row['key'] ?? '')] = $revisionsOf($row);
            }
            $newer = 0;
            $seen  = [];
            foreach (FormDefinition::listOf($reading['sources']['rows'] ?? []) as $row) {
                // The rows of a table of the source are several per delivery: one delivery counts once.
                $delivery = FormDefinition::str($row['slot'] ?? '') ?: FormDefinition::str($row['key'] ?? '');
                $before   = $read[FormDefinition::str($row['key'] ?? '')] ?? [];
                foreach ($revisionsOf($row) as $value => $revision) {
                    if ($revision !== null && ($before[$value] ?? null) !== $revision && !isset($seen[$delivery])) {
                        $seen[$delivery] = true;
                        ++$newer;
                        break;
                    }
                }
            }
            if ($newer > 0) {
                $count   += $newer;
                $titles[] = FormDefinition::str($reading['sources']['title'] ?? '');
            }
        }

        return ['count' => $count, 'titles' => array_values(array_unique($titles))];
    }

    /** @return array{slots: list<ActivitySubmissionSlot>, byValue: array<int, array<string, list<ActivitySubmissionSlot>>>, delivered: array<string, FormSubmissionRevision>, drafts: array<string, bool>} */
    private function load(Activity $source, int $cycleYear): array
    {
        $drafts = [];
        foreach ($this->submissions->findByActivityCycle($source, $cycleYear) as $submission) {
            if ($submission->hasDraft()) {
                $drafts[$submission->getSlotKey()] = true;
            }
        }

        $slots   = array_values($this->slots->buildSlots($source));
        $byValue = [];
        foreach ($slots as $slot) {
            foreach ($slot->combination as $position => $value) {
                $byValue[$position][$value->getId()->toRfc4122()][] = $slot;
            }
        }

        return [
            'slots'     => $slots,
            'byValue'   => $byValue,
            'delivered' => $this->revisions->findLatestDeliveredByActivityCycle($source, $cycleYear),
            'drafts'    => $drafts,
        ];
    }

    /**
     * The values this document has in the lists both activities split their submissions by — a dimension of each with the same root
     * («Evaluación» in the review and in the report) —: by that list's root id, the value's id (`match`, what the table's header says), and
     * by the position of that list among the SOURCE's dimensions, the value's id its slots must have (`positions`).
     *
     * @return array{match: array<string, string>, positions: array<int, string>}
     */
    public static function sharedValues(Activity $activity, Activity $source, string $slotKey): array
    {
        $ids       = ActivitySubmissionSlot::combinationOf($slotKey);
        $match     = [];
        $positions = [];
        foreach ($activity->getDimensions() as $index => $dimension) {
            $root = $dimension->getList()->getRoot();
            foreach ($source->getDimensions() as $position => $theirs) {
                if (isset($ids[$index]) && $theirs->getList()->getRoot()->identityKey() === $root->identityKey()) {
                    $match[$root->getId()->toRfc4122()] = $ids[$index];
                    $positions[$position]               = $ids[$index];
                }
            }
        }

        return ['match' => $match, 'positions' => $positions];
    }

    /**
     * The names of the values in $match («1ª»), for the header of the table.
     *
     * @param array<string, string> $match
     *
     * @return list<string>
     */
    private function valueNames(Activity $activity, array $match): array
    {
        $index = $this->items->indexByCentre($activity->getCategory()->getEducationalCentre());

        return array_values(array_filter(array_map(static fn (string $id): ?string => ($index[$id] ?? null)?->getName(), array_values($match))));
    }

    /**
     * A row's name: the delivery's own name without the values of the lists both activities share (the header already says «solo las
     * de «1ª»»), and, with $withOwner (two rows of the table would read the same), who delivers it («Tecnología — Jefe/a de
     * Departamento Informática»). A grouped delivery, whose name was only values, is named after who delivers it.
     *
     * @param list<int> $sharedPositions positions among the source's dimensions
     */
    public static function rowLabel(ActivitySubmissionSlot $slot, array $sharedPositions, bool $withOwner = true): string
    {
        $count  = \count($slot->combination);
        $parts  = $count === 0 ? [$slot->displayName] : explode(' · ', $slot->displayName);
        $offset = \count($parts) - $count;
        foreach ($sharedPositions as $position) {
            unset($parts[$offset + $position]);
        }
        $label = implode(' · ', $parts);
        $owner = $slot->ownerLabel ?? '';
        if ($label === '') {
            return $owner;
        }

        return $withOwner && $owner !== '' ? $label . ' — ' . $owner : $label;
    }

    /**
     * The slots a table shows: all of them, or (scope `own`) those whose element belongs to who delivers the document — the same rule as
     * the rows of a table of a list (FormListOptions::belongsToSlot()). Slots with no element always stay. When no slot with an element
     * is left, all of them, and the table says so (`assumedAll`) — unless $fallBack is false (the activities share a list: an empty
     * table is the truth, «nothing of this department in this evaluation»).
     *
     * @param list<ActivitySubmissionSlot> $slots
     *
     * @return array{slots: list<ActivitySubmissionSlot>, assumedAll: bool}
     */
    private function inScope(array $slots, Activity $source, string $scope, string $slotKey, bool $fallBack = true): array
    {
        // «La del mismo elemento»: the delivery of this document's own element (the review of Física for the report of Física), and
        // nothing for a document without one.
        if ($scope === 'same') {
            $element = ActivitySubmissionSlot::leafOf($slotKey);

            return ['slots' => $element === null ? [] : array_values(array_filter(
                $slots,
                static fn (ActivitySubmissionSlot $s): bool => ($s->nameListItem ?? $s->listItem)?->getId()->toRfc4122() === $element,
            )), 'assumedAll' => false];
        }

        $who = ActivitySubmissionSlot::deliveredBy($slotKey);
        if ($scope !== 'own' || $who === null) {
            return ['slots' => $slots, 'assumedAll' => false];
        }

        $index = $this->items->indexByCentre($source->getCategory()->getEducationalCentre());
        $kept  = [];
        $any   = false;
        foreach ($slots as $slot) {
            $item = $slot->nameListItem ?? $slot->listItem;
            if ($item === null) {
                $kept[] = $slot;
            } elseif ($this->isOfWhoDelivers($slot, $item, $who, $index)) {
                $kept[] = $slot;
                $any    = true;
            }
        }

        if (!$any && !$fallBack) {
            return ['slots' => array_values(array_filter($kept, static fn (ActivitySubmissionSlot $s): bool => ($s->nameListItem ?? $s->listItem) === null)), 'assumedAll' => false];
        }

        return $any ? ['slots' => $kept, 'assumedAll' => false] : ['slots' => $slots, 'assumedAll' => true];
    }

    /**
     * Whether a slot of the activity read belongs to who delivers this document. When both are delivered by the same profile of a list,
     * the slot's own row decides: a subject shared by two departments asks each one for its own delivery, and each head sees theirs,
     * not the other's. Otherwise, the element's associations (FormListOptions::belongsToSlot(), as the tables of a list).
     *
     * @param array{profile: string, subprofile: ?string} $who
     * @param array<string, \App\Entity\ListItem>          $index
     */
    private function isOfWhoDelivers(ActivitySubmissionSlot $slot, \App\Entity\ListItem $item, array $who, array $index): bool
    {
        if ($slot->profile->getId()->toRfc4122() === $who['profile'] && $slot->listItem !== null && $who['subprofile'] !== null) {
            for ($node = $slot->listItem; $node !== null; $node = $node->getParent()) {
                if ($node->getId()->toRfc4122() === $who['subprofile']) {
                    return true;
                }
            }

            return false;
        }

        return FormListOptions::belongsToSlot($item, $who, $index);
    }

    /**
     * The cells of a delivery for the columns that read it: the value of the named field in the data it was delivered with, read with
     * the definition of the model revision it was filled with. A field that is not there (an older revision), or whose type cannot
     * go into the column, is no value — never an error.
     *
     * @param array<string, string> $columns column key → field name
     *
     * @return array<string, mixed>
     */
    private function cells(FormSubmissionRevision $filled, array $columns): array
    {
        $fields   = $this->namedFieldsOf($filled);
        $data     = $filled->getData();
        $values   = FormDefinition::map($data['fields'] ?? null) ?? [];
        $snapshot = $filled->getOptionsSnapshot() ?? [];

        $cells = [];
        foreach ($columns as $columnKey => $name) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                continue;
            }
            $value = self::value($field, $values[FormDefinition::str($field['key'] ?? '')] ?? null, $snapshot);
            if ($value !== null) {
                $cells[$columnKey] = $value;
            }
        }

        return $cells;
    }

    /** @var array<string, array<string, array<string, mixed>>> named fields by model revision id (a definition is walked once) */
    private array $namedFields = [];

    /** @return array<string, array<string, mixed>> */
    private function namedFieldsOf(FormSubmissionRevision $filled): array
    {
        $modelRevision = $filled->getModelRevision();

        return $this->namedFields[$modelRevision->getId()->toRfc4122()] ??= self::namedFields($modelRevision->getDefinition());
    }

    // ── What can be read ─────────────────────────────────────────────────────

    /**
     * The fields of a definition a table of deliveries can read, by their internal name: those of the document itself (not inside a
     * table or a repeating section) that have a name — named foot totals included —, except files.
     *
     * @param array<string, mixed> $definition
     *
     * @return array<string, array<string, mixed>>
     */
    public static function namedFields(array $definition): array
    {
        $out   = [];
        $visit = static function (mixed $sections) use (&$visit, &$out): void {
            foreach (FormDefinition::listOf($sections) as $section) {
                if (FormDefinition::map($section['repeat'] ?? null) !== null) {
                    continue; // one value per copy: not one value per delivery
                }
                foreach (FormDefinition::listOf($section['blocks'] ?? []) as $block) {
                    $name = FormDefinition::str($block['name'] ?? '');
                    if (($block['type'] ?? '') === 'field' && $name !== '' && self::columnTypeFor(FieldType::of($block)) !== null) {
                        $out[$name] ??= $block;
                    }
                }
                $visit($section['children'] ?? []);
            }
        };
        $visit($definition['sections'] ?? []);

        return $out;
    }

    /**
     * The type of the column that shows a field of this type, or null when it cannot be shown: numbers (typed, calculated or a rating)
     * as numbers, choices as the text of what was chosen, and texts, dates, times and yes/no as they are.
     */
    public static function columnTypeFor(?FieldType $type): ?FieldType
    {
        return match ($type) {
            FieldType::Number, FieldType::Calculated, FieldType::Scale                       => FieldType::Number,
            FieldType::Choice, FieldType::MultiChoice                                        => FieldType::Short,
            FieldType::Short, FieldType::Long, FieldType::Date, FieldType::Time, FieldType::Bool => $type,
            default                                                                          => null,
        };
    }

    /**
     * A value of a delivery as the column shows it; null when there is none or it does not fit.
     *
     * @param array<string, mixed>                                    $field
     * @param array<string, list<array{key: string, label: string}>> $snapshot the options a delivery froze (lists of the centre)
     */
    public static function value(array $field, mixed $value, array $snapshot = []): string|int|float|bool|null
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        switch (FieldType::of($field)) {
            case FieldType::Number:
            case FieldType::Calculated:
            case FieldType::Scale:
                return is_int($value) || is_float($value) ? $value : (is_string($value) && is_numeric($value) ? $value + 0 : null);

            case FieldType::Short:
                $text = is_string($value) ? trim($value) : '';

                return $text === '' ? null : $text;

            case FieldType::Long:
                // Rich text keeps its formatting (bold, lists…): the column shows it as it was written. The normalizer sanitizes it.
                return is_string($value) && trim(FormRichText::plain($value)) !== '' ? FormRichText::html($value) : null;

            case FieldType::Date:
            case FieldType::Time:
                return is_string($value) ? $value : null;

            case FieldType::Bool:
                return is_bool($value) ? $value : null;

            case FieldType::Choice:
            case FieldType::MultiChoice:
                $labels = [];
                foreach ([...FormDefinition::listOf($field['options'] ?? []), ...($snapshot[FormDefinition::str($field['key'] ?? '')] ?? [])] as $option) {
                    $labels[FormDefinition::str($option['key'] ?? '')] = FormDefinition::str($option['label'] ?? '');
                }
                $chosen = array_filter(array_map(static fn (mixed $k): string => $labels[FormDefinition::str($k)] ?? '', is_array($value) ? $value : [$value]), static fn (string $l): bool => $l !== '');

                return $chosen === [] ? null : implode(', ', $chosen);
        }

        return null;
    }

    // ── The data ─────────────────────────────────────────────────────────────

    /**
     * The tables of deliveries of a definition that a reading fills: those of the document (inside a repeating section a table would be
     * one per copy — not supported; the model's checks say so).
     *
     * @param array<string, mixed> $definition
     *
     * @return list<array<string, mixed>>
     */
    public static function tables(array $definition): array
    {
        $out   = [];
        $visit = static function (mixed $sections) use (&$visit, &$out): void {
            foreach (FormDefinition::listOf($sections) as $section) {
                if (FormDefinition::map($section['repeat'] ?? null) !== null) {
                    continue;
                }
                foreach (FormDefinition::listOf($section['blocks'] ?? []) as $block) {
                    if (($block['type'] ?? '') === 'table' && ($block['mode'] ?? '') === 'delivered') {
                        $out[] = $block;
                    }
                }
                $visit($section['children'] ?? []);
            }
        };
        $visit($definition['sections'] ?? []);

        return $out;
    }

    /**
     * The sections that repeat by a table of deliveries (phase 4, piece 2): one copy per delivery, keyed by its row. `nested` = inside
     * another repeating section, where the copies would be one set per outer copy — not supported, a model problem. The others keep
     * their copies in the document's own scope (`data.copies[sectionKey]`).
     *
     * @param array<string, mixed> $definition
     *
     * @return list<array{section: array<string, mixed>, table: string, nested: bool}>
     */
    public static function repeatedSections(array $definition): array
    {
        $delivered = [];
        foreach (FormDefinition::blocks($definition) as ['block' => $block]) {
            if (($block['type'] ?? '') === 'table' && ($block['mode'] ?? '') === 'delivered') {
                $delivered[FormDefinition::str($block['key'] ?? '')] = true;
            }
        }

        $out   = [];
        $visit = static function (mixed $sections, bool $nested) use (&$visit, &$out, $delivered): void {
            foreach (FormDefinition::listOf($sections) as $section) {
                $repeat = FormDefinition::map($section['repeat'] ?? null);
                $table  = ($repeat['mode'] ?? '') === 'table' ? FormDefinition::str($repeat['table'] ?? '') : '';
                if ($table !== '' && isset($delivered[$table])) {
                    $out[] = ['section' => $section, 'table' => $table, 'nested' => $nested];
                }
                $visit($section['children'] ?? [], $nested || $repeat !== null);
            }
        };
        $visit($definition['sections'] ?? [], false);

        return $out;
    }

    /**
     * What a new reading would throw away: the copies of sections repeated by a table of deliveries whose row is gone and that have
     * something written. Reading never discards that silently (refreshDelivered() holds it back until it is confirmed). The rows are
     * named as the table named them before.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return list<string> the names of those rows, once each
     */
    public static function lostSections(array $definition, array $before, array $after): array
    {
        $names    = [];
        $computed = self::computedKeys($definition);
        foreach (self::repeatedSections($definition) as ['section' => $section, 'table' => $table, 'nested' => $nested]) {
            if ($nested) {
                continue;
            }
            $kept = [];
            foreach (FormDefinition::listOf((FormDefinition::map($after['tables'] ?? null) ?? [])[$table] ?? []) as $row) {
                $kept[FormDefinition::str($row['_key'] ?? '')] = true;
            }
            $labels = [];
            $read = FormDefinition::map((FormDefinition::map($before['sources'] ?? null) ?? [])[$table] ?? null) ?? [];
            foreach (FormDefinition::listOf($read['rows'] ?? []) as $row) {
                $labels[FormDefinition::str($row['key'] ?? '')] = FormDefinition::str($row['label'] ?? '');
            }
            $copies = (FormDefinition::map($before['copies'] ?? null) ?? [])[FormDefinition::str($section['key'] ?? '')] ?? [];
            foreach (FormDefinition::listOf($copies) as $copy) {
                $source = FormDefinition::str($copy['_source'] ?? '');
                if ($source !== '' && !isset($kept[$source]) && self::hasContent($copy, $computed)) {
                    $names[$labels[$source] ?? $source] = true;
                }
            }
        }

        return array_keys($names);
    }

    /**
     * The keys whose values the application writes, not a person: calculated fields and columns, and the totals of a table. Their
     * results are stored with the data, so they say nothing about whether something was typed.
     *
     * @param array<string, mixed> $definition
     *
     * @return array<string, true>
     */
    private static function computedKeys(array $definition): array
    {
        $keys = [];
        foreach (FormDefinition::blocks($definition) as ['block' => $block]) {
            if (FormDefinition::str($block['formula'] ?? '') !== '') {
                $keys[FormDefinition::str($block['key'] ?? '')] = true;
            }
            foreach (FormDefinition::listOf($block['columns'] ?? []) as $column) {
                if (FormDefinition::str($column['formula'] ?? '') !== '') {
                    $keys[FormDefinition::str($column['key'] ?? '')] = true;
                }
                if (FormDefinition::str($column['totalKey'] ?? '') !== '') {
                    $keys[FormDefinition::str($column['totalKey'] ?? '')] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * Whether a scope (a copy) holds anything typed: a value, a text, a row, a nested copy. The `_` keys are its bookkeeping; the
     * computed ones (see computedKeys()) are left out; a rich text counts by its words, not by its tags.
     *
     * @param array<string, true> $computed
     */
    private static function hasContent(mixed $value, array $computed): bool
    {
        if (is_array($value)) {
            foreach ($value as $childKey => $item) {
                $name = is_string($childKey) ? $childKey : null;
                if (($name === null || (!str_starts_with($name, '_') && !isset($computed[$name]))) && self::hasContent($item, $computed)) {
                    return true;
                }
            }

            return false;
        }
        // A text counts by its words, not by its tags: a rich text left empty is stored as «<p></p>».
        if (is_string($value)) {
            return trim(html_entity_decode(strip_tags($value))) !== '';
        }

        return $value !== null && $value !== false;
    }

    /**
     * The columns of a table that read a delivery: column key → field name.
     *
     * @param array<string, mixed> $block
     *
     * @return array<string, string>
     */
    public static function sourceColumns(array $block): array
    {
        $out = [];
        foreach (FormDefinition::listOf($block['columns'] ?? []) as $column) {
            $field = FormDefinition::str($column['sourceField'] ?? '');
            if ($field !== '') {
                $out[FormDefinition::str($column['key'] ?? '')] = $field;
            }
        }

        return $out;
    }

    public static function rowKey(string $slotKey): string
    {
        return Uuid::v5(Uuid::fromString(self::ROW_KEY_NAMESPACE), $slotKey)->toRfc4122();
    }

    /**
     * The data with what was read: each table rebuilt in the order of its rows, every row keeping what was typed in its own columns
     * (found by `_key`) with the cells read on top (an empty one, removed); the rows that are not there any more go, with what was typed
     * in them, and the new ones come in their place. `sources` written. Pure.
     *
     * @param array<string, mixed>                                                                                                   $data
     * @param array<string, array{sources: array<string, mixed>, values: array<string, array<string, mixed>>, columns: list<string>}> $readings
     *
     * @return array<string, mixed>
     */
    public static function inject(array $data, array $readings): array
    {
        $tables  = FormDefinition::map($data['tables'] ?? null) ?? [];
        $sources = FormDefinition::map($data['sources'] ?? null) ?? [];

        foreach ($readings as $key => $reading) {
            $before = [];
            foreach (FormDefinition::listOf($tables[$key] ?? []) as $row) {
                $before[FormDefinition::str($row['_key'] ?? '')] = $row;
            }
            $rows = [];
            foreach (FormDefinition::listOf($reading['sources']['rows'] ?? []) as $sourceRow) {
                $rowKey = FormDefinition::str($sourceRow['key'] ?? '');
                $row    = $before[$rowKey] ?? [];
                foreach ($reading['columns'] as $column) {
                    unset($row[$column]);
                }
                $rows[] = ['_key' => $rowKey] + $row + ($reading['values'][$rowKey] ?? []);
            }
            $tables[$key]  = $rows;
            $sources[$key] = $reading['sources'];
        }
        $data['tables']  = $tables;
        $data['sources'] = $sources;

        return $data;
    }

    /**
     * How many rows of the tables of deliveries differ between two versions of the data — in a cell read, in the state or in the
     * approval of the delivery, or because they come in or go — and which cells changed (to show them). Who teaches an element is only
     * shown: a change there is no change. What was typed in the own columns is the same on both sides (inject() keeps it).
     *
     * @param array<string, mixed>                                                                                                   $before
     * @param array<string, mixed>                                                                                                   $after
     * @param array<string, array{sources: array<string, mixed>, values: array<string, array<string, mixed>>, columns: list<string>}> $readings
     *
     * @return array{count: int, cells: list<array{table: string, row: string, column: string}>}
     */
    public static function changes(array $before, array $after, array $readings): array
    {
        $count = 0;
        $cells = [];
        foreach ($readings as $key => $reading) {
            $oldRows = self::rowsByKey($before, $key);
            $newRows = self::rowsByKey($after, $key);
            $oldMeta = self::metaByKey($before, $key);
            $newMeta = self::metaByKey($after, $key);
            $count  += count(array_diff_key($oldRows, $newRows));

            foreach ($newRows as $rowKey => $row) {
                if (!isset($oldRows[$rowKey])) {
                    ++$count;
                    continue;
                }
                $changed = ($oldMeta[$rowKey] ?? null) !== ($newMeta[$rowKey] ?? null);
                foreach ($reading['columns'] as $column) {
                    if (($oldRows[$rowKey][$column] ?? null) !== ($row[$column] ?? null)) {
                        $changed = true;
                        $cells[] = ['table' => (string) $key, 'row' => $rowKey, 'column' => $column];
                    }
                }
                $count += $changed ? 1 : 0;
            }
        }

        return ['count' => $count, 'cells' => $cells];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, array<string, mixed>>
     */
    private static function rowsByKey(array $data, string $table): array
    {
        $out = [];
        foreach (FormDefinition::listOf((FormDefinition::map($data['tables'] ?? null) ?? [])[$table] ?? []) as $row) {
            $out[FormDefinition::str($row['_key'] ?? '')] = $row;
        }

        return $out;
    }

    /**
     * The state and approval of each row as data.sources says (a row read before the state existed has none).
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, string>
     */
    private static function metaByKey(array $data, string $table): array
    {
        $out    = [];
        $source = FormDefinition::map((FormDefinition::map($data['sources'] ?? null) ?? [])[$table] ?? null) ?? [];
        foreach (FormDefinition::listOf($source['rows'] ?? []) as $row) {
            $out[FormDefinition::str($row['key'] ?? '')] = FormDefinition::str($row['status'] ?? '') . '|' . FormDefinition::str($row['approval'] ?? '');
        }

        return $out;
    }

    /**
     * The definition with the rows of each table of deliveries taken from the data (`sources`): the only way it gets them, so that a
     * draft, a delivered revision, its PDF, the comparison and the explorer all see the rows that were read. Each row also carries
     * what the fill page shows about its delivery (state, approval, teachers, document). A table with nothing read has no rows.
     *
     * @param array<string, mixed> $definition
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function rowsFromData(array $definition, array $data): array
    {
        $sources = FormDefinition::map($data['sources'] ?? null) ?? [];
        $map     = static function (mixed $sections) use (&$map, $sources): array {
            $out = [];
            foreach (FormDefinition::listOf($sections) as $section) {
                $blocks = [];
                foreach (FormDefinition::listOf($section['blocks'] ?? []) as $block) {
                    if (($block['type'] ?? '') === 'table' && ($block['mode'] ?? '') === 'delivered') {
                        $source = FormDefinition::map($sources[FormDefinition::str($block['key'] ?? '')] ?? null) ?? [];
                        $block['rows'] = array_map(static fn (array $r): array => [
                            'key'      => FormDefinition::str($r['key'] ?? ''),
                            'slot'     => FormDefinition::str($r['slot'] ?? ''),
                            'label'    => FormDefinition::str($r['label'] ?? ''),
                            'status'   => FormDefinition::str($r['status'] ?? 'none'),
                            'approval' => is_string($r['approval'] ?? null) ? $r['approval'] : null,
                            'revision' => is_string($r['revision'] ?? null) ? $r['revision'] : null,
                            'document' => is_string($r['document'] ?? null) ? $r['document'] : null,
                            'teachers' => array_values(array_filter(is_array($r['teachers'] ?? null) ? $r['teachers'] : [], 'is_string')),
                        ], FormDefinition::listOf($source['rows'] ?? []));
                    }
                    $blocks[] = $block;
                }
                $section['blocks']   = $blocks;
                $section['children'] = $map($section['children'] ?? []);
                $out[]               = $section;
            }

            return $out;
        };
        $definition['sections'] = $map($definition['sections'] ?? []);

        return $definition;
    }

    /**
     * `sources` as data (what the normalizer keeps): only the shape described above, with known values; anything else is dropped.
     * Whether they are true is not this method's business: what the browser sends is replaced by what the draft had (keepSaved()).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function clean(mixed $sources): array
    {
        $out = [];
        foreach (FormDefinition::map($sources) ?? [] as $key => $source) {
            $source = FormDefinition::map($source);
            if ($source === null || !FormListOptions::isItemId($key)) {
                continue;
            }
            $activity = FormDefinition::str($source['activity'] ?? '');
            $rows     = [];
            foreach (array_slice(FormDefinition::listOf($source['rows'] ?? []), 0, FormDataNormalizer::MAX_ROWS) as $row) {
                $rowKey = FormDefinition::str($row['key'] ?? '');
                if (!FormListOptions::isItemId($rowKey)) {
                    continue;
                }
                $status   = FormDefinition::str($row['status'] ?? '');
                $approval = FormDefinition::str($row['approval'] ?? '');
                $revision = FormDefinition::str($row['revision'] ?? '');
                $document = FormDefinition::str($row['document'] ?? '');
                $rows[]   = [
                    'key'      => $rowKey,
                    'slot'     => mb_substr(FormDefinition::str($row['slot'] ?? ''), 0, 400),
                    'source'   => mb_substr(FormDefinition::str($row['source'] ?? ''), 0, 64),
                    'label'    => mb_substr(FormDefinition::str($row['label'] ?? ''), 0, 500),
                    'status'   => in_array($status, self::STATUSES, true) ? $status : 'none',
                    'approval' => in_array($approval, self::APPROVALS, true) ? $approval : null,
                    'revision' => FormListOptions::isItemId($revision) ? $revision : null,
                    'version'  => is_int($row['version'] ?? null) ? $row['version'] : null,
                    'document' => FormListOptions::isItemId($document) ? $document : null,
                    'teachers' => array_slice(array_map(static fn (string $t): string => mb_substr($t, 0, 255), array_values(array_filter(is_array($row['teachers'] ?? null) ? $row['teachers'] : [], 'is_string'))), 0, 20),
                ];
                // A row of columns pinned to values: the revision read for each value (null: not delivered).
                if (is_array($row['revisions'] ?? null)) {
                    $revisions = [];
                    foreach (array_slice($row['revisions'], 0, 20, true) as $value => $revisionId) {
                        if (FormListOptions::isItemId((string) $value)) {
                            $revisions[(string) $value] = is_string($revisionId) && FormListOptions::isItemId($revisionId) ? $revisionId : null;
                        }
                    }
                    $rows[\count($rows) - 1]['revisions'] = $revisions;
                }
            }
            $out[$key] = [
                'activity'   => FormListOptions::isItemId($activity) ? $activity : null,
                'title'      => mb_substr(FormDefinition::str($source['title'] ?? ''), 0, 255),
                'at'         => mb_substr(FormDefinition::str($source['at'] ?? ''), 0, 40),
                'assumedAll' => ($source['assumedAll'] ?? false) === true,
                'teachersAsked' => ($source['teachersAsked'] ?? false) === true,
                'rows'       => $rows,
            ];
            // The values of the lists both activities share (only when there are): by list root id, the value's id, and their names.
            $match = [];
            foreach (FormDefinition::map($source['match'] ?? null) ?? [] as $root => $value) {
                if (FormListOptions::isItemId($root) && is_string($value) && FormListOptions::isItemId($value)) {
                    $match[$root] = $value;
                }
            }
            if ($match !== []) {
                $out[$key]['match']  = $match;
                $out[$key]['within'] = array_slice(array_map(static fn (string $n): string => mb_substr($n, 0, 255), array_values(array_filter(is_array($source['within'] ?? null) ? $source['within'] : [], 'is_string'))), 0, 3);
            }
        }

        return $out;
    }

    /**
     * What the browser sent, with what it cannot change put back as the draft has it: the `sources` and every cell a column of a table
     * of deliveries read. Before normalizing, so formulas and totals are worked out on the values read, not on edited ones.
     *
     * @param array<string, mixed> $definition the draft's definition (with the saved rows)
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $saved      the draft as it is stored
     *
     * @return array<string, mixed>
     */
    public static function keepSaved(array $definition, array $raw, array $saved): array
    {
        $raw['sources'] = FormDefinition::map($saved['sources'] ?? null) ?? [];
        $tables         = FormDefinition::map($raw['tables'] ?? null) ?? [];
        foreach (self::tables($definition) as $block) {
            $key     = FormDefinition::str($block['key'] ?? '');
            $columns = array_keys(self::sourceColumns($block));
            $stored  = self::rowsByKey($saved, $key);
            $rows    = [];
            foreach (FormDefinition::listOf($tables[$key] ?? []) as $row) {
                $rowKey = FormDefinition::str($row['_key'] ?? '');
                foreach ($columns as $column) {
                    unset($row[$column]);
                    if (array_key_exists($column, $stored[$rowKey] ?? [])) {
                        $row[$column] = $stored[$rowKey][$column];
                    }
                }
                $rows[] = $row;
            }
            $tables[$key] = $rows;
        }
        $raw['tables'] = $tables;

        return $raw;
    }
}
