<?php

declare(strict_types=1);

namespace App\Doctrine\Migration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Symfony\Component\Uid\Uuid;

/**
 * Version20261128110000 moves what identified each delivery into its slot (ActivitySlot, its values ActivitySlotValue) and the
 * combination of each «marcada como hecha» into ActivityCompletionValue, before the old text columns go. It works out, over plain
 * DBAL (no services: a migration runs on any later version of the code), the rows to insert and the links to set:
 *
 * - a form (form_submission) from its slot_key, which held every part (profile:subprofile:element:teacher[:v1+v2]);
 * - the document a form delivered, from that form's slot;
 * - any other document of an activity's folder by the rule the application used to find it — its upload row (profile and subprofile),
 *   in the Individual scope its first uploader, the combination in slot_combination and, for an activity named after the elements of
 *   a list, the element whose submission name is the document's (ActivityLeafResolver::submissionName(), the values « · …» left out;
 *   a name two elements share names neither);
 * - the values of a completion from its combination column.
 *
 * Whatever names something that no longer exists, or a document whose element cannot be told, is left without a slot (it was already
 * unreachable) and counted. Shared by the three platforms' migrations.
 */
final class ActivitySlotBackfill
{
    /** @var array<string, true> */
    private array $listItems = [];

    /** @var array<string, true> */
    private array $profiles = [];

    /** @var array<string, true> */
    private array $teachers = [];

    /** @var list<array{sql: string, params: list<mixed>, types: list<ParameterType>}> */
    private array $statements = [];

    /** @var array<string, string> new slot id by "activity|cycle|key" */
    private array $slots = [];

    /** @var array<string, int> what could not be linked, by kind */
    public array $skipped = ['forms' => 0, 'documents' => 0, 'completions' => 0];

    private bool $textIds;

    private function __construct(private readonly Connection $connection)
    {
        $this->textIds = $connection->getDatabasePlatform() instanceof PostgreSQLPlatform;
    }

    /**
     * Whether the database is where this backfill reads from: the slot tables (Version20261128100000) and the old text columns.
     * Not during `doctrine:migrations:migrate --dry-run` from a database further behind: a dry run applies nothing, so the tables
     * the previous migration creates are not there yet when this one is planned. In a real run they always are.
     */
    public static function isPlannable(Connection $connection): bool
    {
        $schema = $connection->createSchemaManager();
        if (!$schema->tablesExist(['activity_slot', 'activity_slot_value', 'activity_completion_value', 'form_submission', 'document'])) {
            return false;
        }
        $columns = array_map(static fn (\Doctrine\DBAL\Schema\Column $c): string => strtolower($c->getObjectName()->toString()), $schema->listTableColumns('form_submission'));

        return in_array('slot_key', $columns, true) && in_array('activity_slot_id', $columns, true);
    }

    /** @return self with the statements to run (statements()) and what was left out (skipped) */
    public static function plan(Connection $connection): self
    {
        $plan = new self($connection);
        $plan->load();
        $plan->forms();
        $plan->documents();
        $plan->completions();

        return $plan;
    }

    /** @return list<array{sql: string, params: list<mixed>, types: list<ParameterType>}> */
    public function statements(): array
    {
        return $this->statements;
    }

    private function load(): void
    {
        $this->listItems = $this->ids('list_item');
        $this->profiles  = $this->ids('specific_profile');
        $this->teachers  = $this->ids('teacher');
        // Slots the application may already have recorded (anything delivered after Version20261128100000): reused, never duplicated.
        foreach ($this->connection->fetchAllAssociative('SELECT id, activity_id, cycle_year, slot_key FROM activity_slot') as $slot) {
            $this->slots[$this->id($slot['activity_id']) . '|' . self::int($slot['cycle_year']) . '|' . self::str($slot['slot_key'])] = $this->id($slot['id']);
        }
    }

    /** @return array<string, true> every id of $table */
    private function ids(string $table): array
    {
        $ids = [];
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM ' . $table) as $id) {
            $ids[$this->id($id)] = true;
        }

        return $ids;
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** A boolean column as each engine returns it: true (PostgreSQL), 1 or '1' (MySQL, SQLite). */
    private static function bool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function forms(): void
    {
        $rows = $this->connection->fetchAllAssociative('SELECT id, activity_id, slot_key, cycle_year, document_id FROM form_submission WHERE activity_slot_id IS NULL');
        foreach ($rows as $row) {
            $parts = self::partsOf(self::str($row['slot_key']));
            $slot  = $parts === null ? null : $this->slot($this->id($row['activity_id']), self::int($row['cycle_year']), $parts);
            if ($slot === null) {
                ++$this->skipped['forms'];

                continue;
            }
            $this->link('form_submission', $this->id($row['id']), $slot);
            if ($row['document_id'] !== null) {
                $this->link('document', $this->id($row['document_id']), $slot);
            }
        }
    }

    private function documents(): void
    {
        $activities = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, folder_id, list_item_id, submission_name_full_path, split_by_element, submission_scope FROM activity WHERE folder_id IS NOT NULL') as $activity) {
            $activities[$this->id($activity['folder_id'])] = $activity;
        }
        $tree = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, parent_id, name FROM list_item') as $item) {
            $tree[$this->id($item['id'])] = ['parent' => $item['parent_id'] === null ? null : $this->id($item['parent_id']), 'name' => self::str($item['name'])];
        }

        $rows = $this->connection->fetchAllAssociative(
            'SELECT d.id, d.folder_id, d.name, d.upload_profile_id, d.upload_list_item_id, d.slot_combination, d.activity_cycle_year,'
            . ' (SELECT r.uploaded_by_id FROM document_revision r WHERE r.document_id = d.id ORDER BY r.version LIMIT 1) AS first_uploader'
            . ' FROM document d WHERE d.activity_cycle_year IS NOT NULL AND d.activity_slot_id IS NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM form_submission s WHERE s.document_id = d.id)',
        );
        $namesByActivity = [];
        foreach ($rows as $row) {
            $activity = $activities[$this->id($row['folder_id'])] ?? null;
            if ($activity === null) {
                continue;
            }
            if ($row['upload_profile_id'] === null) {
                ++$this->skipped['documents'];

                continue;
            }
            $combination = self::str($row['slot_combination']);
            $element     = '';
            if ($activity['list_item_id'] !== null && self::bool($activity['split_by_element'])) {
                $activityId = $this->id($activity['id']);
                $names      = $namesByActivity[$activityId] ??= self::leavesByName($tree, $this->id($activity['list_item_id']), self::bool($activity['submission_name_full_path']));
                $values     = $combination === '' ? 0 : count(explode('+', $combination));
                $parts      = explode(' · ', self::str($row['name']));
                $element    = $names[implode(' · ', array_slice($parts, 0, max(0, count($parts) - $values)))] ?? '';
                if ($element === '') {
                    ++$this->skipped['documents'];

                    continue;
                }
            }
            $teacher = $activity['submission_scope'] === 'individual' && $row['first_uploader'] !== null ? $this->id($row['first_uploader']) : '';
            $parts   = [$this->id($row['upload_profile_id']), $row['upload_list_item_id'] === null ? '' : $this->id($row['upload_list_item_id']), $element, $teacher, $combination];
            $slot    = $this->slot($this->id($activity['id']), self::int($row['activity_cycle_year']), $parts);
            if ($slot === null) {
                ++$this->skipped['documents'];

                continue;
            }
            $this->link('document', $this->id($row['id']), $slot);
        }
    }

    private function completions(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT c.id, c.combination FROM activity_completion c WHERE c.combination IS NOT NULL'
            . ' AND NOT EXISTS (SELECT 1 FROM activity_completion_value v WHERE v.completion_id = c.id)',
        );
        foreach ($rows as $row) {
            $values = explode('+', self::str($row['combination']));
            if (array_filter($values, fn (string $id): bool => !isset($this->listItems[$id])) !== []) {
                ++$this->skipped['completions'];

                continue;
            }
            foreach ($values as $position => $value) {
                $this->insert('activity_completion_value', ['id' => Uuid::v7()->toRfc4122(), 'completion_id' => $this->id($row['id']), 'position' => $position, 'list_item_id' => $value]);
            }
        }
    }

    /**
     * The slot of these parts (profile, subprofile, element, teacher, combination — ids, '' for none), inserted the first time; null
     * when one of them no longer exists.
     *
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|list<string> $parts
     */
    private function slot(string $activityId, int $cycleYear, array $parts): ?string
    {
        [$profile, $listItem, $element, $teacher, $combination] = $parts + ['', '', '', '', ''];
        $values = $combination === '' ? [] : explode('+', $combination);
        if (!isset($this->profiles[$profile])
            || ($listItem !== '' && !isset($this->listItems[$listItem]))
            || ($element !== '' && !isset($this->listItems[$element]))
            || ($teacher !== '' && !isset($this->teachers[$teacher]))
            || array_filter($values, fn (string $id): bool => !isset($this->listItems[$id])) !== []
        ) {
            return null;
        }

        $key = implode(':', [$profile, $listItem, $element, $teacher]) . ($values === [] ? '' : ':' . $combination);
        $own = $activityId . '|' . $cycleYear . '|' . $key;
        if (isset($this->slots[$own])) {
            return $this->slots[$own];
        }

        $id = Uuid::v7()->toRfc4122();
        $this->insert('activity_slot', [
            'id' => $id, 'activity_id' => $activityId, 'cycle_year' => $cycleYear, 'profile_id' => $profile,
            'list_item_id' => $listItem === '' ? null : $listItem, 'element_id' => $element === '' ? null : $element,
            'teacher_id' => $teacher === '' ? null : $teacher, 'slot_key' => $key,
        ]);
        foreach ($values as $position => $value) {
            $this->insert('activity_slot_value', ['id' => Uuid::v7()->toRfc4122(), 'slot_id' => $id, 'position' => $position, 'list_item_id' => $value]);
        }

        return $this->slots[$own] = $id;
    }

    private function link(string $table, string $id, string $slot): void
    {
        $this->statements[] = [
            'sql'    => 'UPDATE ' . $table . ' SET activity_slot_id = ? WHERE id = ?',
            'params' => [$this->dbId($slot), $this->dbId($id)],
            'types'  => [$this->idType(), $this->idType()],
        ];
    }

    /** @param array<string, string|int|null> $row ids as RFC4122 text in every column ending in «id» */
    private function insert(string $table, array $row): void
    {
        // A null goes as the literal NULL: Doctrine Migrations cannot log a null parameter.
        $params       = [];
        $types        = [];
        $placeholders = [];
        foreach ($row as $column => $value) {
            if ($value === null) {
                $placeholders[] = 'NULL';

                continue;
            }
            $isId           = $column === 'id' || str_ends_with($column, '_id');
            $placeholders[] = '?';
            $params[]       = $isId && is_string($value) ? $this->dbId($value) : $value;
            $types[]        = $isId ? $this->idType() : (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        $this->statements[] = [
            'sql'    => 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', $placeholders) . ')',
            'params' => $params,
            'types'  => $types,
        ];
    }

    /** An id as the engine stores it: text (PostgreSQL) or 16 raw bytes (MySQL, SQLite). */
    private function dbId(string $rfc4122): string
    {
        return $this->textIds ? $rfc4122 : Uuid::fromString($rfc4122)->toBinary();
    }

    private function idType(): ParameterType
    {
        return $this->textIds ? ParameterType::STRING : ParameterType::BINARY;
    }

    /** An id as a query returns it (raw bytes or text), as RFC4122 text. */
    private function id(mixed $raw): string
    {
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw);
        }
        $raw = self::str($raw);

        return strlen($raw) === 16 ? Uuid::fromBinary($raw)->toRfc4122() : strtolower($raw);
    }

    /**
     * The parts of a slot key («profile:subprofile:element:teacher[:v1+v2]»), null for something that is not one.
     *
     * @return list<string>|null
     */
    private static function partsOf(string $key): ?array
    {
        $parts = explode(':', $key);
        if (count($parts) !== 4 && count($parts) !== 5) {
            return null;
        }

        return array_map('strtolower', $parts + [4 => '']);
    }

    /**
     * Each leaf under $root by its submission name (ActivityLeafResolver::submissionName(): the path below $root joined with « › »,
     * or the leaf's own name); a name two leaves share names neither.
     *
     * @param array<string, array{parent: ?string, name: string}> $tree
     *
     * @return array<string, string> leaf id by name
     */
    private static function leavesByName(array $tree, string $root, bool $fullPath): array
    {
        $children = [];
        foreach ($tree as $id => $node) {
            if ($node['parent'] !== null) {
                $children[$node['parent']][] = $id;
            }
        }
        $byName = [];
        $shared = [];
        $walk   = static function (string $id) use (&$walk, $children, $tree, $root, $fullPath, &$byName, &$shared): void {
            if (!isset($children[$id])) {
                $trail = [];
                for ($node = $id; $node !== null && $node !== $root; $node = $tree[$node]['parent'] ?? null) {
                    array_unshift($trail, $tree[$node]['name']);
                }
                $name = !$fullPath || $trail === [] ? $tree[$id]['name'] : implode(' › ', $trail);
                if (isset($byName[$name])) {
                    $shared[$name] = true;
                }
                $byName[$name] = $id;

                return;
            }
            foreach ($children[$id] as $child) {
                $walk($child);
            }
        };
        $walk($root);

        return array_diff_key($byName, $shared);
    }
}
