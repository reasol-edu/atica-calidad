<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\AcademicYearRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: AcademicYearRepository::class)]
#[ORM\UniqueConstraint(name: 'uq_academic_year_centre', columns: ['name', 'educational_centre_id'])]
class AcademicYear
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator('doctrine.uuid_generator')]
    #[ORM\Column(type: 'uuid')]
    private Uuid $id;

    #[ORM\Column(length: 50)]
    private string $name;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private EducationalCentre $educationalCentre;

    /** @var Collection<int, Teacher> */
    #[ORM\ManyToMany(targetEntity: Teacher::class, inversedBy: 'academicYears', fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'teacher_academic_year')]
    private Collection $teachers;

    public function __construct()
    {
        $this->teachers = new ArrayCollection();
    }

    /**
     * The name of the year a centre created that day starts with: until June, the one going on; from July, when the next one is already
     * being prepared, the one that starts that year.
     */
    public static function nameForNewCentre(\DateTimeImmutable $today): string
    {
        $startYear = (int) $today->format('Y') - ((int) $today->format('n') < 7 ? 1 : 0);

        return $startYear . '-' . ($startYear + 1);
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** The calendar year it starts in, by its name: the first number of four digits («2026-2027» → 2026). Null when it has none. */
    public function getFirstYear(): ?int
    {
        return preg_match('/\b(\d{4})\b/', $this->name, $m) === 1 ? (int) $m[1] : null;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getEducationalCentre(): EducationalCentre
    {
        return $this->educationalCentre;
    }

    public function setEducationalCentre(EducationalCentre $educationalCentre): static
    {
        $this->educationalCentre = $educationalCentre;

        return $this;
    }

    /** @return Collection<int, Teacher> */
    public function getTeachers(): Collection
    {
        return $this->teachers;
    }

    public function addTeacher(Teacher $teacher): static
    {
        if (!$this->teachers->contains($teacher)) {
            $this->teachers->add($teacher);
            $teacher->addAcademicYear($this);
        }

        return $this;
    }

    public function removeTeacher(Teacher $teacher): static
    {
        if ($this->teachers->removeElement($teacher)) {
            $teacher->removeAcademicYear($this);
        }

        return $this;
    }
}
