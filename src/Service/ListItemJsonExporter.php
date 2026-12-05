<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Repository\ListItemRepository;

/**
 * Serialises a centre's list-item tree (Responsabilidades › Catálogo del centro) to a plain array, ready for
 * json_encode(): each node with its name, whether it is active and its children, nested.
 */
class ListItemJsonExporter
{
    public function __construct(
        private readonly ListItemRepository $items,
    ) {}

    /** @return array{type: string, items: array<int, mixed>} */
    public function export(EducationalCentre $centre): array
    {
        $byParent = [];
        foreach ($this->items->findAllByCentre($centre) as $item) {
            $key              = $item->getParent()?->getId()->toRfc4122() ?? '';
            $byParent[$key][] = $item;
        }

        return [
            'type'  => 'list_items',
            'items' => $this->serializeLevel('', $byParent),
        ];
    }

    /**
     * @param array<string, ListItem[]> $byParent
     *
     * @return array<int, mixed>
     */
    private function serializeLevel(string $parentKey, array $byParent): array
    {
        $nodes = [];
        foreach ($byParent[$parentKey] ?? [] as $item) {
            $nodes[] = [
                'name'     => $item->getName(),
                'active'   => $item->isActive(),
                // Only when it does not inherit («No heredar»): the files of a tree that never uses it stay as they were.
                ...($item->inheritsAssociations() ? [] : ['inherits' => false]),
                'children' => $this->serializeLevel($item->getId()->toRfc4122(), $byParent),
            ];
        }

        return $nodes;
    }
}
