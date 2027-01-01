<?php

declare(strict_types=1);

namespace App\Tests\Unit\Migration;

use App\Migration\SubstitutionChainConverter;
use PHPUnit\Framework\TestCase;

final class SubstitutionChainConverterTest extends TestCase
{
    public function testAChainBecomesAStackOnTheFirstPost(): void
    {
        $result = $this->convert([
            $this->row('1', 'ana', 'nico', '2026-01-12', null, ['g1', 't1']),
            $this->row('2', 'nico', 'quim', '2026-01-19', null, ['g1']),
            $this->row('3', 'quim', 'rosa', '2026-01-26', null, ['g1']),
        ]);

        self::assertSame(['ana < nico 2026-01-12..- g1,t1', 'ana < quim 2026-01-19..- g1', 'ana < rosa 2026-01-26..- g1'], $result);
    }

    public function testWhatTheMiddleOneHadOnTheirOwnIsAnotherPost(): void
    {
        $result = $this->convert([
            $this->row('1', 'ana', 'nico', '2026-01-12', null, ['g1']),
            $this->row('2', 'nico', 'quim', '2026-01-19', null, ['g1', 'g2']),
            $this->row('3', 'quim', 'rosa', '2026-01-26', null, ['g1', 'g2']),
        ]);

        self::assertSame(['ana < nico 2026-01-12..- g1', 'ana < quim 2026-01-19..- g1', 'ana < rosa 2026-01-26..- g1', 'nico < quim 2026-01-19..- g2', 'nico < rosa 2026-01-26..- g2'], $result);
    }

    public function testEachPeriodIsKeptAfterAHandover(): void
    {
        // Nico left on the 26th and Quim went on to replace Ana directly; the row of Nico stayed open because of what was his.
        $result = $this->convert([
            $this->row('1', 'ana', 'nico', '2026-01-12', '2026-01-26', ['g1']),
            $this->row('2', 'nico', 'quim', '2026-01-19', null, ['g1', 'g2']),
            $this->row('3', 'ana', 'quim', '2026-01-26', null, ['g1']),
        ]);

        self::assertSame(['ana < nico 2026-01-12..2026-01-26 g1', 'ana < quim 2026-01-19..2026-01-26 g1', 'ana < quim 2026-01-26..- g1', 'nico < quim 2026-01-19..- g2'], $result);
    }

    public function testUnrelatedOnesAreLeftAlone(): void
    {
        $changes = SubstitutionChainConverter::convert([
            $this->row('1', 'ana', 'nico', '2026-01-12', '2026-01-16', ['g1']),
            $this->row('2', 'nico', 'quim', '2026-01-19', null, ['g2']),
            $this->row('3', 'tere', 'nico', '2025-10-01', '2025-10-09', []),
            $this->row('4', 'nico', 'ana', '2025-11-05', '2025-11-06', []),
        ], static fn (): string => self::fail('there is nothing to convert'));

        self::assertSame([], array_merge(...array_values($changes)));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function convert(array $rows): array
    {
        $next    = 100;
        $changes = SubstitutionChainConverter::convert($rows, static function () use (&$next): string {
            return (string) $next++;
        });
        $rows = array_column($rows, null, 'id');
        foreach ($changes['delete'] as $id) {
            unset($rows[$id]);
        }
        foreach ([...$changes['update'], ...$changes['insert']] as $row) {
            $rows[$row['id']] = $row;
        }
        $labels = array_map(static fn (array $r): string => sprintf('%s < %s %s..%s %s', $r['replaced_id'], $r['substitute_id'], $r['starts_on'], $r['ended_on'] ?? '-', implode(',', $r['inherited'])), $rows);
        sort($labels);

        return array_values($labels);
    }

    /**
     * @param list<string> $inherited
     *
     * @return array<string, mixed>
     */
    private function row(string $id, string $replaced, string $substitute, string $startsOn, ?string $endedOn, array $inherited): array
    {
        return ['id' => $id, 'academic_year_id' => 'y', 'replaced_id' => $replaced, 'substitute_id' => $substitute, 'starts_on' => $startsOn, 'ended_on' => $endedOn, 'inherited' => $inherited, 'created_by_id' => null, 'created_at' => $startsOn, 'ended_by_id' => null];
    }
}
