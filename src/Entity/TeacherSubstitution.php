<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\TeacherSubstitutionRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

use function Symfony\Component\Clock\now;

/**
 * One teacher covers the post of another (`replaced`, always its holder and never the previous substitute: {@see
 * \App\Service\SubstitutionStacks}) in an academic year, from a day until it is ended, by hand or because another year is activated
 * ({@see \App\Service\AcademicYearActivator}). It records what was added to the substitute
 * (profile assignments and list-item associations) so exactly that can be taken away again when it ends
 * ({@see \App\Service\TeacherReplacement}).
 */
#[ORM\Entity(repositoryClass: TeacherSubstitutionRepository::class)]
#[ORM\Index(name: 'idx_teacher_substitution_year', columns: ['academic_year_id'])]
#[ORM\Index(name: 'idx_teacher_substitution_replaced', columns: ['replaced_id'])]
#[ORM\Index(name: 'idx_teacher_substitution_substitute', columns: ['substitute_id'])]
class TeacherSubstitution
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AcademicYear $academicYear;

    /** The holder of the post. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $replaced;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Teacher $substitute;

    /** First day the substitute stands in for the replaced teacher. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    private \DateTimeImmutable $startsOn;

    /** The day the teacher came back (null: still going on). Before `startsOn`, the substitute never covered a day. */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedOn = null;

    /**
     * What was given to the substitute, as the keys of {@see \App\Service\TeacherReplacement} («assignment:<profile>:<item>»,
     * «list:<item>», and the responsibilities handed over: «indicator:<id>», «action:<id>», «finding:<id>», «audit:<id>»).
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $inherited = [];

    /**
     * What the substitute already had when they started, with the same keys: anything else was given to them during the substitution (null:
     * not known, it is from before it was recorded).
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $own = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $createdBy;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Teacher $endedBy = null;

    public function __construct(AcademicYear $academicYear, Teacher $replaced, Teacher $substitute, \DateTimeImmutable $startsOn, ?Teacher $createdBy = null)
    {
        $this->academicYear = $academicYear;
        $this->replaced     = $replaced;
        $this->substitute   = $substitute;
        $this->startsOn     = $startsOn->setTime(0, 0);
        $this->createdBy    = $createdBy;
        $this->createdAt    = now();
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getAcademicYear(): AcademicYear
    {
        return $this->academicYear;
    }

    public function getReplaced(): Teacher
    {
        return $this->replaced;
    }

    public function getSubstitute(): Teacher
    {
        return $this->substitute;
    }

    public function getStartsOn(): \DateTimeImmutable
    {
        return $this->startsOn;
    }

    public function getEndedOn(): ?\DateTimeImmutable
    {
        return $this->endedOn;
    }

    public function isOpen(): bool
    {
        return $this->endedOn === null;
    }

    public function end(\DateTimeImmutable $day, ?Teacher $by = null): static
    {
        $this->endedOn = $day->setTime(0, 0);
        $this->endedBy = $by;

        return $this;
    }

    /** @return list<string> what was given to the substitute, even if it was taken away from them in the meantime */
    public function getInherited(): array
    {
        return $this->inherited;
    }

    public function hasInherited(string $key): bool
    {
        return \in_array($key, $this->inherited, true);
    }

    public function setStartsOn(\DateTimeImmutable $startsOn): static
    {
        $this->startsOn = $startsOn->setTime(0, 0);

        return $this;
    }

    /** @param list<string> $keys */
    public function addInherited(array $keys): static
    {
        $this->inherited = array_values(array_unique([...$this->inherited, ...$keys]));

        return $this;
    }

    /** @return list<string>|null */
    public function getOwn(): ?array
    {
        return $this->own;
    }

    /** @param list<string> $keys */
    public function setOwn(array $keys): static
    {
        $this->own = $keys;

        return $this;
    }

    public function getCreatedBy(): ?Teacher
    {
        return $this->createdBy;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getEndedBy(): ?Teacher
    {
        return $this->endedBy;
    }
}
