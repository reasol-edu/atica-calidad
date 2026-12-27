<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<TeacherSubstitution>
 */
class TeacherSubstitutionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, TeacherSubstitution::class);
    }

    /**
     * The year's substitutions, ended or not, newest first, with both teachers.
     *
     * @return list<TeacherSubstitution>
     */
    public function findByAcademicYear(AcademicYear $year): array
    {
        /** @var list<TeacherSubstitution> $result */
        $result = $this->createQueryBuilder('s')
            ->addSelect('r', 't')
            ->join('s.replaced', 'r')
            ->join('s.substitute', 't')
            ->where('s.academicYear = :year')
            ->setParameter('year', $year->getId(), 'uuid')
            ->orderBy('s.startsOn', \SortDirection::Descending)
            ->addOrderBy('s.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return $result;
    }

    /**
     * The substitutions going on in a centre. They end with their year (AcademicYearActivator), so they are those of the active one; the
     * year is not asked for because version 2.24 left them open, and what they copied does not depend on the year.
     *
     * @return list<TeacherSubstitution>
     */
    public function findOpenByCentre(EducationalCentre $centre): array
    {
        /** @var list<TeacherSubstitution> $result */
        $result = $this->createQueryBuilder('s')
            ->addSelect('r', 't')
            ->join('s.replaced', 'r')
            ->join('s.substitute', 't')
            ->join('s.academicYear', 'y')
            ->where('y.educationalCentre = :centre')
            ->andWhere('s.endedOn IS NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('s.startsOn', \SortDirection::Descending)
            ->addOrderBy('s.createdAt', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        // One just ended and not saved yet still comes out of the query.
        return array_values(array_filter($result, static fn (TeacherSubstitution $s): bool => $s->isOpen()));
    }

    /** The substitution going on for a teacher (who replaces them now) in the centre of the year, if any. */
    public function findOpenByReplaced(AcademicYear $year, Teacher $replaced): ?TeacherSubstitution
    {
        foreach ($this->findOpenByCentre($year->getEducationalCentre()) as $substitution) {
            if ($substitution->getReplaced() === $replaced) {
                return $substitution;
            }
        }

        return null;
    }

    /**
     * The substitutions going on that a teacher is doing (whom they replace now) in the centre of the year.
     *
     * @return list<TeacherSubstitution>
     */
    public function findOpenBySubstitute(AcademicYear $year, Teacher $substitute): array
    {
        return array_values(array_filter(
            $this->findOpenByCentre($year->getEducationalCentre()),
            static fn (TeacherSubstitution $s): bool => $s->getSubstitute() === $substitute,
        ));
    }

    /**
     * The substitutions going on a teacher takes part in, on either side and in any centre.
     *
     * @return list<TeacherSubstitution>
     */
    public function findOpenInvolving(Teacher $teacher): array
    {
        /** @var list<TeacherSubstitution> $result */
        $result = $this->createQueryBuilder('s')
            ->where('s.replaced = :teacher OR s.substitute = :teacher')
            ->andWhere('s.endedOn IS NULL')
            ->setParameter('teacher', $teacher->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        return $result;
    }
}
