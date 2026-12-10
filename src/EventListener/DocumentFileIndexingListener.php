<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\DocumentFile;
use App\Message\IndexDocumentFileMessage;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Hands a newly stored file to the worker to read its text for the search once the flush that saves it is done.
 * DocumentCreationService::storeFile() persists but never flushes (an upload of several files is saved all at once or not at all)
 * and asks for it here (queue()); a file reused by its hash is not new and was already read.
 *
 * Never allowed to fail what was flushed: if the message cannot be queued, the sweep in Schedule reads the file a few minutes later.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DocumentFileIndexingListener implements ResetInterface
{
    /** @var array<int, DocumentFile> asked for and not flushed yet, by object id */
    private array $queued = [];

    /** @var list<string> ids of the queued files the flush under way inserts */
    private array $pending = [];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {}

    public function queue(DocumentFile $file): void
    {
        $this->queued[spl_object_id($file)] = $file;
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        // Started afresh: a flush that failed after its onFlush never reached postFlush, and its files were never saved.
        $this->pending = [];
        foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof DocumentFile && isset($this->queued[spl_object_id($entity)])) {
                $this->pending[] = $entity->getId()->toRfc4122();
                unset($this->queued[spl_object_id($entity)]);
            }
        }
    }

    public function postFlush(): void
    {
        // Taken before dispatching: a handler run inline (the test environment) may flush again.
        $pending       = $this->pending;
        $this->pending = [];
        foreach ($pending as $id) {
            try {
                $this->bus->dispatch(new IndexDocumentFileMessage($id));
            } catch (\Throwable $e) {
                $this->logger->warning('Could not queue the text indexing of a new file: {reason}', ['reason' => $e->getMessage()]);
            }
        }
    }

    /** Between requests of a long-lived worker: what was stored and never flushed is gone with its request. */
    public function reset(): void
    {
        $this->queued  = [];
        $this->pending = [];
    }
}
