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
 *
 * This class is the part that reads the deliveries (it needs the database). What a definition says about the tables of deliveries and
 * how their data is written — inject(), changes(), rowsFromData(), clean(), keepSaved(), value()… — is static and lives in FormDeliveredData.
 */
final class FormDeliveredRows
{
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

        foreach (FormDeliveredData::tables($definition) as $block) {
            $key     = FormDefinition::str($block['key'] ?? '');
            $columns = FormDeliveredData::sourceColumns($block);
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
            $rowKey    = FormDeliveredData::rowKey($slotKeyOf);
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
                $rowKey          = FormDeliveredData::rowKey($slotKeyOf . '|' . $sourceRow);
                $rows[]          = ['key' => $rowKey, 'source' => $sourceRow] + $meta;
                $values[$rowKey] = $cells;
                ++$found;
            }
            if ($found === 0) {
                $rows[] = ['key' => FormDeliveredData::rowKey($slotKeyOf), 'source' => ''] + $meta;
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
                $value = FormDeliveredData::value($column, $row[FormDefinition::str($column['key'] ?? '')] ?? null, $snapshot);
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
                        if ($columnName !== '' && FormDeliveredData::columnTypeFor(FieldType::of($column)) !== null) {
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
            $rowKey    = FormDeliveredData::rowKey($group);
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
        if (FormDeliveredData::tables($definition) === []) {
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
            $value = FormDeliveredData::value($field, $values[FormDefinition::str($field['key'] ?? '')] ?? null, $snapshot);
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

        return $this->namedFields[$modelRevision->getId()->toRfc4122()] ??= FormDeliveredData::namedFields($modelRevision->getDefinition());
    }
}
