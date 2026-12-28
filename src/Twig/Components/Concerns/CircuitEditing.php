<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Service\FolderProfileSynchronizer;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * The approval circuit of the folder being edited, in its settings or in the form of its activity (components/_circuit.html.twig):
 * who approves and, when asked for, the reviews before that. Saved with the rest (FolderProfileSynchronizer::syncCircuit()).
 */
trait CircuitEditing
{
    /** @var list<array{type: string, name: string, keys: list<string>, scoped: bool, preparer: bool}> the last one approves */
    #[LiveProp(writable: true)]
    public array $circuit = [];

    #[LiveAction]
    public function addPriorReview(): void
    {
        $circuit = FolderProfileSynchronizer::cleanCircuit($this->circuit);
        array_splice($circuit, -1, 0, [FolderProfileSynchronizer::newReview()]);
        $this->circuit = FolderProfileSynchronizer::cleanCircuit($circuit);
    }

    #[LiveAction]
    public function removePriorReview(#[LiveArg] int $index): void
    {
        // The last one is the approval: it stays, with nobody when nobody has to approve.
        if ($index >= 0 && $index < \count($this->circuit) - 1) {
            array_splice($this->circuit, $index, 1);
            $this->circuit = FolderProfileSynchronizer::cleanCircuit($this->circuit);
        }
    }
}
