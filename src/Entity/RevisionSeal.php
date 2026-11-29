<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One link of a centre's integrity chain (RevisionIntegrity, optional: setting «integrity.chain»): a revision put in force — approved,
 * uploaded to a folder without review, or chosen as the active one —, sealed with what makes it that revision (its file's SHA-256,
 * its version, who and when) and chained to the previous link: $hash = SHA-256(previous hash + "\n" + $payload). Changing anything
 * sealed afterwards, in the application or straight in the database, breaks the chain from there on, and the verification says
 * where.
 *
 * The revision and the document are referenced by id, NOT by foreign key: deleting them for good (the trash is purged, a revision
 * is deleted) must not delete the evidence that they existed — the verification reports them as deleted after sealing. Only the
 * centre's own deletion takes its chain with it. Written once, never updated (no setters).
 */
#[ORM\Entity(repositoryClass: \App\Repository\RevisionSealRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_revision_seal_sequence', columns: ['centre_id', 'sequence'])]
#[ORM\Index(name: 'idx_revision_seal_revision', columns: ['revision_id'])]
class RevisionSeal
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'centre_id', nullable: false, onDelete: 'CASCADE')]
    private EducationalCentre $centre;

    /** 1, 2, 3… per centre, no gaps: a missing number is a deleted link. */
    #[ORM\Column]
    private int $sequence;

    #[ORM\Column(type: 'uuid')]
    private Uuid $documentId;

    #[ORM\Column(type: 'uuid')]
    private Uuid $revisionId;

    /** The sealed data as canonical JSON (RevisionIntegrity::payload()): exactly the bytes hashed. */
    #[ORM\Column(type: Types::TEXT)]
    private string $payload;

    /** The previous link's hash; 64 zeros for the first. */
    #[ORM\Column(length: 64)]
    private string $prevHash;

    #[ORM\Column(length: 64)]
    private string $hash;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $sealedAt;

    public function __construct(EducationalCentre $centre, int $sequence, Uuid $documentId, Uuid $revisionId, string $payload, string $prevHash, string $hash, \DateTimeImmutable $sealedAt)
    {
        $this->id         = Uuid::v7();
        $this->centre     = $centre;
        $this->sequence   = $sequence;
        $this->documentId = $documentId;
        $this->revisionId = $revisionId;
        $this->payload    = $payload;
        $this->prevHash   = $prevHash;
        $this->hash       = $hash;
        $this->sealedAt   = $sealedAt;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getCentre(): EducationalCentre
    {
        return $this->centre;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getDocumentId(): Uuid
    {
        return $this->documentId;
    }

    public function getRevisionId(): Uuid
    {
        return $this->revisionId;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getPrevHash(): string
    {
        return $this->prevHash;
    }

    public function getHash(): string
    {
        return $this->hash;
    }

    public function getSealedAt(): \DateTimeImmutable
    {
        return $this->sealedAt;
    }
}
