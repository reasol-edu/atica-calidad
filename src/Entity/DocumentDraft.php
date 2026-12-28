<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\DocumentDraftRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;
use function Symfony\Component\Clock\now;

/**
 * What somebody is writing in the application for a Document: the text not published yet. One at most per document. A document with a
 * draft and no revision is unpublished: only whoever may edit it sees it (DocumentTreeAccessChecker::canSeeInFolder()). Publishing turns
 * the draft into a DocumentRevision (its PDF) with its frozen text (WrittenRevision), and the draft goes. See skills/writing.md.
 *
 * Not to be confused with the draft of a FormModel: this one is running text, without fields.
 */
#[ORM\Entity(repositoryClass: DocumentDraftRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_document_draft_document', columns: ['document_id'])]
class DocumentDraft
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\OneToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Document $document;

    /** HTML already cleaned (WrittenContent::clean()). */
    #[ORM\Column(type: Types::TEXT)]
    private string $content;

    /** The code printed in the header of the PDF. */
    #[ORM\Column(length: 40, nullable: true)]
    private ?string $code = null;

    /** Bumped on every save: two people cannot overwrite each other unnoticed. */
    #[ORM\Column]
    private int $version = 1;

    /** Who started it: the only one, with the folder's responsibles, who sees a document that has no revision yet. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $createdBy;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $updatedBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;

    /** The revision whose text it was started from; null for a new document, or if that revision was deleted since. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?DocumentRevision $source;

    public function __construct(Document $document, string $content, ?string $code, Teacher $by, ?DocumentRevision $source = null)
    {
        $this->source    = $source;
        $this->document  = $document;
        $this->content   = $content;
        $this->createdBy = $by;
        $this->updatedBy = $by;
        $this->updatedAt = now();
        $this->setCode($code);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getDocument(): Document
    {
        return $this->document;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    private function setCode(?string $code): void
    {
        $code       = mb_substr(trim((string) $code), 0, 40);
        $this->code = $code === '' ? null : $code;
    }

    public function save(string $content, ?string $code, Teacher $by): static
    {
        $this->content   = $content;
        $this->updatedBy = $by;
        $this->updatedAt = now();
        $this->setCode($code);
        ++$this->version;

        return $this;
    }

    /** Throws away what is written and starts again from $source. */
    public function restart(WrittenRevision $source, Teacher $by): static
    {
        $this->source = $source->getRevision();

        return $this->save($source->getContent(), $source->getCode(), $by);
    }

    public function getSource(): ?DocumentRevision
    {
        return $this->source;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    public function getCreatedBy(): ?Teacher
    {
        return $this->createdBy;
    }

    public function getUpdatedBy(): ?Teacher
    {
        return $this->updatedBy;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
