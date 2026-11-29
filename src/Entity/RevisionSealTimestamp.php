<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * A trusted timestamp (RFC 3161) of a centre's integrity chain as it stood: a timestamping authority signed that the hash of link
 * $sequence existed at that time — and with it every link before, which it chains. Optional and off by default (it calls a third
 * party): only with the global setting «integrity.tsa_url». Only the hash is ever sent. $token is the authority's TimeStampResp, as
 * received, to be checked with any RFC 3161 tool (`openssl ts -verify`).
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_revision_seal_timestamp_centre', columns: ['centre_id', 'sequence'])]
class RevisionSealTimestamp
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'centre_id', nullable: false, onDelete: 'CASCADE')]
    private EducationalCentre $centre;

    #[ORM\Column]
    private int $sequence;

    #[ORM\Column(length: 64)]
    private string $hash;

    /** @var resource|string */
    #[ORM\Column(type: Types::BLOB)]
    private $token;

    #[ORM\Column(length: 255)]
    private string $tsaUrl;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $stampedAt;

    public function __construct(EducationalCentre $centre, int $sequence, string $hash, string $token, string $tsaUrl, \DateTimeImmutable $stampedAt)
    {
        $this->id        = Uuid::v7();
        $this->centre    = $centre;
        $this->sequence  = $sequence;
        $this->hash      = $hash;
        $this->token     = $token;
        $this->tsaUrl    = $tsaUrl;
        $this->stampedAt = $stampedAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getToken(): string
    {
        if (is_resource($this->token)) {
            $this->token = (string) stream_get_contents($this->token);
        }

        return is_string($this->token) ? $this->token : '';
    }

    public function getTsaUrl(): string
    {
        return $this->tsaUrl;
    }

    public function getStampedAt(): \DateTimeImmutable
    {
        return $this->stampedAt;
    }
}
