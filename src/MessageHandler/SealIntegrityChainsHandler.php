<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\SealIntegrityChainsMessage;
use App\Repository\EducationalCentreRepository;
use App\Service\Integrity\RevisionIntegrity;
use App\Service\Integrity\TrustedTimestamper;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Nightly (see Schedule.php), only for the centres with the integrity chain on: seals what is in force and has no seal yet (all of
 * it the first night after turning the setting on; afterwards, only what a failed seal left), then has the head of each chain
 * timestamped if a timestamping authority is configured. Before the backup, so the copy holds the night's links.
 */
#[AsMessageHandler]
final class SealIntegrityChainsHandler
{
    public function __construct(
        private readonly EducationalCentreRepository $centres,
        private readonly RevisionIntegrity $integrity,
        private readonly TrustedTimestamper $timestamper,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(SealIntegrityChainsMessage $message): void
    {
        foreach ($this->centres->findAll() as $centre) {
            if (!$this->integrity->isEnabled($centre)) {
                continue;
            }
            $sealed = $this->integrity->sealMissing($centre);
            if ($sealed > 0) {
                $this->logger->info('Cadena de integridad de {centre}: {count} revisiones en vigor selladas.', ['centre' => $centre->getName(), 'count' => $sealed]);
            }
        }
        $this->timestamper->stampAll();
    }
}
