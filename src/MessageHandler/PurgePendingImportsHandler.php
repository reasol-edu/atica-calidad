<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\PurgePendingImportsMessage;
use App\Service\PendingImportStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Every quarter of an hour, the abandoned import files older than an hour are deleted even if nobody imports again: they hold
 * personal data and must not stay on the server.
 */
#[AsMessageHandler]
final class PurgePendingImportsHandler
{
    public function __construct(
        private readonly PendingImportStore $store,
    ) {}

    public function __invoke(PurgePendingImportsMessage $message): void
    {
        $this->store->purgeStale();
    }
}
