<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\ApprovalStepType;
use App\Entity\Folder;
use App\Entity\FolderApprover;
use App\Entity\FolderResponsibleProfile;
use App\Entity\FolderUploadProfile;
use App\Entity\FolderVisibilityProfile;
use App\Model\ProfileAssignmentRow;

/**
 * Reads and rewrites a folder's three profile lists (responsible, upload, visibility) and its approval circuit from
 * the "profile key" arrays the pickers work with (ProfileAssignmentRow::key()). Shared by the
 * folder settings panel of the document tree and the activity form, which edits its folder's
 * profiles in place — one place for the rule "keys not offered are ignored, never a 500".
 *
 * @phpstan-type CircuitStep array{type: string, name: string, keys: list<string>, scoped: bool, preparer: bool}
 */
final class FolderProfileSynchronizer
{
    /** The most steps a folder's circuit has. */
    private const int MAX_STEPS = 6;

    public const string RESPONSIBLE = 'responsible';
    public const string UPLOAD      = 'upload';
    public const string VISIBILITY  = 'visibility';

    /**
     * @param iterable<FolderResponsibleProfile|FolderUploadProfile|FolderVisibilityProfile|FolderApprover> $restrictions
     *
     * @return string[]
     */
    public function keysFor(iterable $restrictions): array
    {
        $keys = [];
        foreach ($restrictions as $restriction) {
            $keys[] = ProfileAssignmentRow::keyFor($restriction->getSpecificProfile(), $restriction->getListItem());
        }

        return $keys;
    }

    /**
     * Makes the folder's list of $kind hold exactly $keys: restrictions whose key isn't there are
     * removed, keys with a matching row (in $rowsByKey) that the folder lacks are added, and keys
     * without a row (stale or tampered) are dropped.
     *
     * @param self::RESPONSIBLE|self::UPLOAD|self::VISIBILITY $kind
     * @param string[]                                                     $keys
     * @param array<string, ProfileAssignmentRow>                          $rowsByKey
     */
    public function sync(Folder $folder, string $kind, array $keys, array $rowsByKey): void
    {
        $current = match ($kind) {
            self::RESPONSIBLE => $folder->getResponsibleProfiles(),
            self::UPLOAD      => $folder->getUploadProfiles(),
            self::VISIBILITY  => $folder->getVisibilityProfiles(),
        };
        foreach (iterator_to_array($current) as $restriction) {
            if (!\in_array(ProfileAssignmentRow::keyFor($restriction->getSpecificProfile(), $restriction->getListItem()), $keys, true)) {
                match (true) {
                    $restriction instanceof FolderResponsibleProfile => $folder->removeResponsibleProfile($restriction),
                    $restriction instanceof FolderUploadProfile      => $folder->removeUploadProfile($restriction),
                    $restriction instanceof FolderVisibilityProfile  => $folder->removeVisibilityProfile($restriction),
                };
            }
        }
        foreach ($keys as $key) {
            $row = $rowsByKey[$key] ?? null;
            if ($row === null) {
                continue;
            }
            // Each add*() already ignores a profile the folder holds.
            match ($kind) {
                self::RESPONSIBLE => $folder->addResponsibleProfile($row->profile, $row->listItem),
                self::UPLOAD      => $folder->addUploadProfile($row->profile, $row->listItem),
                self::VISIBILITY  => $folder->addVisibilityProfile($row->profile, $row->listItem),
            };
        }
    }

    /**
     * Replaces the three lists and the circuit at once.
     *
     * @param string[]                            $responsible
     * @param string[]                            $upload
     * @param string[]                            $visibility
     * @param array<mixed>                        $circuit     see circuitOf()
     * @param array<string, ProfileAssignmentRow> $rowsByKey
     */
    public function syncAll(Folder $folder, array $responsible, array $upload, array $visibility, array $circuit, array $rowsByKey): void
    {
        $this->sync($folder, self::RESPONSIBLE, $responsible, $rowsByKey);
        $this->sync($folder, self::UPLOAD, $upload, $rowsByKey);
        $this->sync($folder, self::VISIBILITY, $visibility, $rowsByKey);
        $this->syncCircuit($folder, $circuit, $rowsByKey);
    }

    /**
     * The approval circuit of a folder as the screens edit it: its steps in order, the last one always the approval — also there, with
     * nobody, when the folder has no circuit.
     *
     * @return non-empty-list<CircuitStep>
     */
    public function circuitOf(?Folder $folder): array
    {
        $circuit = [];
        foreach ($folder?->getApprovalSteps() ?? [] as $step) {
            $circuit[] = [
                'type'     => $step->getType()->value,
                'name'     => $step->getName(),
                'keys'     => $this->keysFor($step->getApprovers()),
                'scoped'   => $step->isElementScoped(),
                'preparer' => $step->isPreparerDecides(),
            ];
        }

        return self::cleanCircuit($circuit);
    }

    /** @param array<mixed> $circuit whether it says something else than the circuit $folder has now */
    public function isCircuitChanged(Folder $folder, array $circuit): bool
    {
        $now  = $this->circuitOf($folder);
        $said = self::cleanCircuit($circuit);
        foreach ([&$now, &$said] as &$steps) {
            foreach ($steps as $i => $step) {
                $steps[$i]['keys'] = self::sorted($step['keys']);
            }
        }

        return $now !== $said;
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    private static function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    /** @return CircuitStep a review to put before the approval; whoever prepares the document does not review it unless told otherwise */
    public static function newReview(): array
    {
        return ['type' => ApprovalStepType::Review->value, 'name' => '', 'keys' => [], 'scoped' => false, 'preparer' => false];
    }

    /**
     * What came from the browser with the shape of a circuit.
     *
     * @param array<mixed> $circuit
     *
     * @return non-empty-list<CircuitStep>
     */
    public static function cleanCircuit(array $circuit): array
    {
        $clean = [];
        foreach (\array_slice(array_values($circuit), -self::MAX_STEPS) as $step) {
            $step    = \is_array($step) ? $step : [];
            $clean[] = [
                'type'     => ($step['type'] ?? '') === ApprovalStepType::Approve->value ? ApprovalStepType::Approve->value : ApprovalStepType::Review->value,
                'name'     => mb_substr(trim(\is_string($step['name'] ?? null) ? $step['name'] : ''), 0, 255),
                'keys'     => array_values(array_unique(array_filter(\is_array($step['keys'] ?? null) ? $step['keys'] : [], 'is_string'))),
                'scoped'   => filter_var($step['scoped'] ?? false, \FILTER_VALIDATE_BOOL),
                'preparer' => filter_var($step['preparer'] ?? false, \FILTER_VALIDATE_BOOL),
            ];
        }
        if ($clean === []) {
            $clean[] = ['type' => ApprovalStepType::Approve->value, 'name' => '', 'keys' => [], 'scoped' => false, 'preparer' => true];
        }
        $last = array_pop($clean);

        return [...$clean, ['type' => ApprovalStepType::Approve->value] + $last];
    }

    /**
     * Makes the circuit of the folder be $circuit: a review nobody is asked for is left out, and with nobody in any step the folder has
     * none. What is already under way keeps the steps it was sent with. The steps are rewritten in place, not made again, so that two
     * never have the same position on the way.
     *
     * @param array<mixed>                        $circuit
     * @param array<string, ProfileAssignmentRow> $rowsByKey
     */
    public function syncCircuit(Folder $folder, array $circuit, array $rowsByKey): void
    {
        $wanted = [];
        $clean  = self::cleanCircuit($circuit);
        foreach ($clean as $i => $step) {
            $step['keys'] = array_values(array_filter($step['keys'], static fn (string $key): bool => isset($rowsByKey[$key])));
            if ($step['keys'] !== [] || $i === \count($clean) - 1) {
                $wanted[] = $step;
            }
        }
        if (array_all($wanted, static fn (array $step): bool => $step['keys'] === [])) {
            $wanted = [];
        }

        $steps = array_values($folder->getApprovalSteps()->toArray());
        foreach (\array_slice($steps, \count($wanted)) as $extra) {
            $folder->removeApprovalStep($extra);
        }
        foreach ($wanted as $i => $definition) {
            $type = ApprovalStepType::from($definition['type']);
            $step = isset($steps[$i])
                ? $steps[$i]->define($type, $definition['name'], $definition['scoped'], $definition['preparer'])
                : $folder->addApprovalStep($type, $definition['name'], $definition['scoped'], $definition['preparer']);
            foreach ($step->getApprovers() as $approver) {
                if (!\in_array(ProfileAssignmentRow::keyFor($approver->getSpecificProfile(), $approver->getListItem()), $definition['keys'], true)) {
                    $folder->removeApprover($approver);
                }
            }
            foreach ($definition['keys'] as $key) {
                $folder->addApprover($rowsByKey[$key]->profile, $rowsByKey[$key]->listItem, $step);
            }
        }
    }
}
