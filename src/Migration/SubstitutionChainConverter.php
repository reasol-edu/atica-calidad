<?php

declare(strict_types=1);

namespace App\Migration;

/**
 * Turns the chained substitutions of 2.24.0 to 2.28.1 (Quim replaces Nico, who replaces Ana) into stacked posts (both Quim and Nico
 * replace Ana). Used by the three Version20270101100000 migrations: it works with plain rows, without entities, so that a later change in
 * them does not alter what the migration does.
 *
 * @phpstan-type Row array{id: string, academic_year_id: string, replaced_id: string, substitute_id: string, starts_on: string, ended_on: ?string, inherited: list<string>, created_by_id: ?string, created_at: string, ended_by_id: ?string}
 */
final class SubstitutionChainConverter
{
    /**
     * @param list<Row>         $rows  in the order they were created
     * @param \Closure(): string $newId a new id, later than all the previous ones
     *
     * @return array{insert: list<Row>, update: list<Row>, delete: list<string>}
     */
    public static function convert(array $rows, \Closure $newId): array
    {
        $original = array_column($rows, null, 'id');
        $done     = [];
        // Each new row can be, in turn, the previous link of another: repeated until there is no pair left to look at.
        do {
            $changed = false;
            foreach ($rows as $i => $row) {
                foreach ($rows as $below) {
                    $pair = $row['id'] . '|' . $below['id'];
                    if (isset($done[$pair]) || $below['substitute_id'] !== $row['replaced_id'] || $below['academic_year_id'] !== $row['academic_year_id']) {
                        continue;
                    }
                    $done[$pair] = true;
                    $startsOn    = max($row['starts_on'], $below['starts_on']);
                    $ends        = array_filter([$row['ended_on'], $below['ended_on']], is_string(...));
                    $endedOn     = $ends === [] ? null : min($ends);
                    if ($below['replaced_id'] === $row['substitute_id'] || ($endedOn !== null && $startsOn > $endedOn)) {
                        continue;
                    }

                    $changed    = true;
                    $new        = $row;
                    $new['id']  = $newId();
                    $new['replaced_id'] = $below['replaced_id'];
                    $new['starts_on']   = $startsOn;
                    $new['ended_on']    = $endedOn;
                    $new['ended_by_id'] = $endedOn === null ? null : ($endedOn === $row['ended_on'] ? $row['ended_by_id'] : $below['ended_by_id']);
                    $new['inherited']   = array_values(array_intersect($row['inherited'], $below['inherited']));
                    $row['inherited']   = array_values(array_diff($row['inherited'], $below['inherited']));
                    $rows[$i]           = $row;
                    // They may have got to that post already by another way: if they replaced the one in the middle in two.
                    $same = array_find_key($rows, static fn (array $r): bool => $r['replaced_id'] === $new['replaced_id'] && $r['substitute_id'] === $new['substitute_id']
                        && $r['starts_on'] === $new['starts_on'] && $r['ended_on'] === $new['ended_on']);
                    if ($same === null) {
                        $rows[] = $new;
                    } else {
                        $rows[$same]['inherited'] = array_values(array_unique([...$rows[$same]['inherited'], ...$new['inherited']]));
                    }
                    // If the teacher in the middle had nothing of their own left to cover, their post does not exist.
                    if ($row['inherited'] === [] && $endedOn === $row['ended_on']) {
                        unset($rows[$i]);
                        break;
                    }
                }
                if ($changed) {
                    break;
                }
            }
        } while ($changed);

        $rows   = array_column($rows, null, 'id');
        $update = array_filter(array_intersect_key($rows, $original), static fn (array $row): bool => $row !== $original[$row['id']]);

        return [
            'insert' => array_values(array_diff_key($rows, $original)),
            'update' => array_values($update),
            'delete' => array_map(strval(...), array_keys(array_diff_key($original, $rows))),
        ];
    }
}
