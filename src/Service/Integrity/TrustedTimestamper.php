<?php

declare(strict_types=1);

namespace App\Service\Integrity;

use App\Entity\EducationalCentre;
use App\Entity\RevisionSealTimestamp;
use App\Repository\EducationalCentreRepository;
use App\Service\AppSettingsInterface;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Has a timestamping authority (RFC 3161) sign the head of each centre's integrity chain (RevisionSealTimestamp), once a day when
 * it moved: proof, signed by a third party, that every sealed revision existed by then. OFF by default — it calls a third party —:
 * only with the global setting «integrity.tsa_url» (the authority's address, e.g. https://freetsa.org/tsr), and only for the centres
 * with the chain on. Only the hash of the head is sent (it IS the SHA-256 the request carries): nothing of the documents leaves.
 *
 * The request is built here (a few DER bytes), the answer is checked only for «granted» and kept whole, to be checked with any RFC
 * 3161 tool: `openssl ts -verify -digest <head hash> -in token.tsr -CAfile <the authority's certificate>`.
 */
final class TrustedTimestamper
{
    public const string SETTING = 'integrity.tsa_url';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly RevisionIntegrity $integrity,
        private readonly AppSettingsInterface $settings,
        private readonly HttpClientInterface $http,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function isEnabled(): bool
    {
        return $this->url() !== '';
    }

    /** @return int how many chains were stamped */
    public function stampAll(): int
    {
        if (!$this->isEnabled()) {
            return 0;
        }
        $stamped = 0;
        foreach ($this->centres->findAll() as $centre) {
            if ($this->integrity->isEnabled($centre)) {
                try {
                    $stamped += $this->stamp($centre) ? 1 : 0;
                } catch (\Throwable $e) {
                    $this->logger->warning('Integrity chain of {centre}: the timestamping authority did not stamp it: {reason}', ['centre' => $centre->getName(), 'reason' => $e->getMessage()]);
                }
            }
        }

        return $stamped;
    }

    /** Stamps the head of the centre's chain unless it is already stamped (nothing sealed since). @return bool whether it stamped */
    public function stamp(EducationalCentre $centre): bool
    {
        $connection = $this->em->getConnection();
        $platform   = $connection->getDatabasePlatform();
        $head       = $connection->fetchAssociative($platform->modifyLimitQuery('SELECT sequence, hash FROM revision_seal WHERE centre_id = ? ORDER BY sequence DESC', 1), [$centre->getId()], ['uuid']);
        if ($head === false) {
            return false;
        }
        $sequence = is_numeric($head['sequence']) ? (int) $head['sequence'] : 0;
        $hash     = is_string($head['hash']) ? $head['hash'] : '';
        $last     = $connection->fetchOne($platform->modifyLimitQuery('SELECT sequence FROM revision_seal_timestamp WHERE centre_id = ? ORDER BY sequence DESC', 1), [$centre->getId()], ['uuid']);
        if (is_numeric($last) && (int) $last >= $sequence) {
            return false;
        }

        $url      = $this->url();
        $response = $this->http->request('POST', $url, [
            'headers' => ['Content-Type' => 'application/timestamp-query', 'Accept' => 'application/timestamp-reply'],
            'body'    => self::request($hash),
            'timeout' => 30,
        ]);
        $token = $response->getContent();
        if (!self::granted($token)) {
            throw new \RuntimeException('the authority refused the request');
        }
        $this->em->persist(new RevisionSealTimestamp($centre, $sequence, $hash, $token, $url, $this->clock->now()));
        $this->em->flush();

        return true;
    }

    /**
     * A TimeStampReq (RFC 3161 §2.4.1) for a SHA-256 given in hex: version 1, the message imprint (SHA-256 and the hash), a random
     * nonce, and the authority's certificate asked for in the answer (so the token can be checked on its own).
     */
    public static function request(string $sha256Hex): string
    {
        $sha256    = self::der(0x06, "\x60\x86\x48\x01\x65\x03\x04\x02\x01");
        $algorithm = self::der(0x30, $sha256 . "\x05\x00");
        $imprint   = self::der(0x30, $algorithm . self::der(0x04, (string) hex2bin($sha256Hex)));
        $nonce     = self::der(0x02, "\x01" . random_bytes(8)); // leading 0x01: positive, never a redundant leading zero

        return self::der(0x30, self::der(0x02, "\x01") . $imprint . $nonce . self::der(0x01, "\xFF"));
    }

    /** Whether a TimeStampResp says «granted» (0) or «granted with modifications» (1): the first INTEGER of its status. */
    public static function granted(string $response): bool
    {
        // TimeStampResp ::= SEQUENCE { status PKIStatusInfo ::= SEQUENCE { status INTEGER, … }, timeStampToken … }
        $offset = 0;
        $length = 0;
        foreach ([0x30, 0x30, 0x02] as $expected) {
            if (self::readHeader($response, $offset, $length) !== $expected) {
                return false;
            }
        }
        $status = $length === 1 && isset($response[$offset]) ? ord($response[$offset]) : -1;

        return $status === 0 || $status === 1;
    }

    private function url(): string
    {
        $url = $this->settings->getGlobal(self::SETTING);

        return is_string($url) ? trim($url) : '';
    }

    private static function der(int $tag, string $content): string
    {
        $length = strlen($content);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $content;
        }
        $bytes = ltrim(pack('N', $length), "\x00");

        return chr($tag) . chr(0x80 | strlen($bytes)) . $bytes . $content;
    }

    /** Reads a tag and its length at $offset, leaves $offset at the content; -1 when the bytes are not DER. */
    private static function readHeader(string $der, int &$offset, ?int &$length = null): int
    {
        if ($offset + 2 > strlen($der)) {
            return -1;
        }
        $tag    = ord($der[$offset++]);
        $length = ord($der[$offset++]);
        if ($length & 0x80) {
            $count  = $length & 0x7F;
            $length = 0;
            for ($i = 0; $i < $count && $offset < strlen($der); ++$i) {
                $length = ($length << 8) | ord($der[$offset++]);
            }
        }

        return $tag;
    }
}
