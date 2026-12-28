<?php

declare(strict_types=1);

namespace App\Model;

/**
 * One line of "Tus próximos pasos": a single entry of the agenda or, when a teacher owes the same activity several
 * times over (a head of department, one per subject), all of its entries in the same bucket folded into one.
 */
final readonly class AgendaLine
{
    /** @param non-empty-list<AgendaEntry> $entries in the agenda's own order */
    public function __construct(
        public array $entries,
    ) {}

    public function first(): AgendaEntry
    {
        return $this->entries[0];
    }

    public function count(): int
    {
        return \count($this->entries);
    }

    /**
     * Folds the agenda into lines, each placed where its first entry was.
     *
     * @param list<AgendaEntry> $entries
     *
     * @return list<self>
     */
    public static function fold(array $entries): array
    {
        /** @var array<string, non-empty-list<AgendaEntry>> $lines */
        $lines = [];
        foreach ($entries as $position => $entry) {
            $key           = $entry->activity === null ? 'other:' . $position : $entry->bucket . ':' . $entry->activity->activity->getId()->toRfc4122();
            $lines[$key][] = $entry;
        }

        return array_map(static fn (array $group): self => new self($group), array_values($lines));
    }
}
