<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Service\Integrity\RevisionIntegrity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;

/**
 * Seals (RevisionIntegrity) every revision put in force, whatever puts it there: an approval, an upload to a folder without review,
 * a delivered form, choosing the active revision by hand. All of them end in Document::$activeRevision pointing to a revision, which
 * is what this notices in each flush; the seals are written right after it (postFlush), only for the centres with the chain on. A
 * revision in force whose sealed data is corrected by hand (its version) is sealed again: a correction, recorded, not a tampering.
 *
 * A seal that cannot be written never undoes what was flushed: it is logged, and the night's sweep (sealMissing()) seals the
 * revision still in force.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class RevisionSealListener
{
    /** The fields of a revision that its seal records (RevisionIntegrity::payload()). */
    private const array SEALED_FIELDS = ['version' => true, 'revisedAt' => true, 'uploadedBy' => true, 'file' => true, 'approvedAt' => true, 'reviewedBy' => true];

    /** @var list<array{centre: EducationalCentre, revision: string}> put in force in the flush under way */
    private array $pending = [];

    public function __construct(
        private readonly RevisionIntegrity $integrity,
        private readonly LoggerInterface $logger,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $unit = $args->getObjectManager()->getUnitOfWork();
        foreach ($unit->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Document && $entity->getActiveRevision() !== null) {
                $this->remember($entity, $entity->getActiveRevision());
            }
        }
        foreach ($unit->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Document) {
                $change = $unit->getEntityChangeSet($entity)['activeRevision'] ?? null;
                if ($change !== null && $change[1] instanceof DocumentRevision) {
                    $this->remember($entity, $change[1]);
                }
            } elseif ($entity instanceof DocumentRevision
                && $entity->getDocument()->getActiveRevision() === $entity
                && array_intersect_key($unit->getEntityChangeSet($entity), self::SEALED_FIELDS) !== []
            ) {
                // A revision in force corrected by hand (its version, its date, who uploaded it): sealed again as it is now, so the
                // chain records the correction and the verification compares with the latest seal of each revision.
                $this->remember($entity->getDocument(), $entity);
            }
        }
    }

    public function postFlush(): void
    {
        if ($this->pending === []) {
            return;
        }
        // Taken before sealing: sealing runs queries, and a flush in between must not see them again.
        $pending       = $this->pending;
        $this->pending = [];

        $byCentre = [];
        foreach ($pending as ['centre' => $centre, 'revision' => $revision]) {
            $byCentre[spl_object_id($centre)]['centre']      = $centre;
            $byCentre[spl_object_id($centre)]['revisions'][] = $revision;
        }
        foreach ($byCentre as ['centre' => $centre, 'revisions' => $revisions]) {
            try {
                if ($this->integrity->isEnabled($centre)) {
                    $this->integrity->seal($centre, array_values(array_unique($revisions)));
                }
            } catch (\Throwable $e) {
                $this->logger->error('Integrity chain: could not seal {count} revision(s) put in force: {reason}', ['count' => count($revisions), 'reason' => $e->getMessage(), 'exception' => $e]);
            }
        }
    }

    private function remember(Document $document, DocumentRevision $revision): void
    {
        $this->pending[] = ['centre' => $document->getFolder()->getEducationalCentre(), 'revision' => $revision->getId()->toRfc4122()];
    }
}
