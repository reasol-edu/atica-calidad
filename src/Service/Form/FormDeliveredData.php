<?php

declare(strict_types=1);

namespace App\Service\Form;

use Symfony\Component\Uid\Uuid;

/**
 * What a definition says about the tables of deliveries and how their data is written: the pure part of FormDeliveredRows, which is
 * the one that reads the deliveries of another activity (it needs the database, this does not). Everything here is static and works on
 * the definition and data arrays alone: the fields and tables that can be read, the key of a row, the readings put into the data
 * (inject(), changes()), the rows of the data (rowsFromData()) and what saving keeps (clean(), keepSaved()).
 */
final class FormDeliveredData
{
    /** The UUID namespace of the row keys: Uuid::v5(ROW_KEY_NAMESPACE, slot key), the same row for the same slot whatever the order. (Not called NAMESPACE: PHP 8.6 deprecates it.) */
    public const string ROW_KEY_NAMESPACE = '4b1f6f0e-7a51-4c1e-9d0b-2f6a3c8e5d17';

    /** `partial`: a row of columns pinned to values (readByValue()) with some of them delivered. */
    public const array STATUSES  = ['delivered', 'partial', 'draft', 'none'];
    public const array APPROVALS = ['pending', 'approved', 'rejected'];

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
