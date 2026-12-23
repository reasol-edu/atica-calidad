<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Failure\FailedMessageRepository;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * The messages the worker gave up on after its retries (the `failed` transport): e-mails that never left, a reminder, a
 * purge. Listed so an administrator notices them, and retried or discarded one by one.
 *
 * Retrying sends the message to the `async` transport (where the worker picks it up) and removes it from `failed`: it is
 * never dispatched through the bus from the web request (which is why FailedMessageRepository::redispatch() is not used),
 * because messages without routing (the scheduled ones) would run inside the HTTP request.
 */
class FailedMessages
{
    public function __construct(
        private readonly FailedMessageRepository $failed,
        #[Autowire(service: 'messenger.transport.async')]
        private readonly SenderInterface $async,
    ) {}

    /** How many there are, or null if the transport cannot say (an unreachable table). */
    public function count(): ?int
    {
        try {
            return $this->failed->count();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<array{id: string, message: string, error: string, at: \DateTimeImmutable|null}>|null null if they cannot be read
     */
    public function list(int $limit = 20): ?array
    {
        try {
            $rows = [];
            foreach ($this->failed->all(limit: $limit) as $envelope) {
                $id = FailedMessageRepository::getMessageId($envelope);
                if (!\is_int($id) && !\is_string($id)) {
                    continue;
                }

                $redelivered = $envelope->last(RedeliveryStamp::class)?->getRedeliveredAt();

                $rows[] = [
                    'id'      => (string) $id,
                    'message' => $this->shortName($envelope),
                    'error'   => mb_strimwidth($envelope->last(ErrorDetailsStamp::class)?->getExceptionMessage() ?? '', 0, 300, '…'),
                    'at'      => $redelivered === null ? null : \DateTimeImmutable::createFromInterface($redelivered),
                ];
            }

            return $rows;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Puts the message back in the queue the worker consumes and takes it out of the failed ones. Returns its class, or null if it no longer exists. */
    public function retry(string $id): ?string
    {
        $envelope = $this->find($id);
        if ($envelope === null) {
            return null;
        }

        $this->async->send(new Envelope($envelope->getMessage()));
        $this->failed->remove($envelope);

        return $this->shortName($envelope);
    }

    /** Discards the message for good. Returns its class, or null if it no longer exists. */
    public function discard(string $id): ?string
    {
        $envelope = $this->find($id);
        if ($envelope === null) {
            return null;
        }

        $this->failed->remove($envelope);

        return $this->shortName($envelope);
    }

    private function shortName(Envelope $envelope): string
    {
        return (new \ReflectionClass($envelope->getMessage()))->getShortName();
    }

    private function find(string $id): ?Envelope
    {
        try {
            return $this->failed->find($id);
        } catch (\Throwable) {
            return null;
        }
    }
}
