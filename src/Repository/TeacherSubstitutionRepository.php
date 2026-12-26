<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AcademicYear;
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

    /** The substitution going on for a teacher (who replaces them now), if any. */
    public function findOpenByReplaced(AcademicYear $year, Teacher $replaced): ?TeacherSubstitution
    {
        return $this->findOneBy(['academicYear' => $year, 'replaced' => $replaced, 'endedOn' => null]);
    }

    /**
     * The substitutions going on that a teacher is doing (whom they replace now).
     *
     * @return list<TeacherSubstitution>
     */
    public function findOpenBySubstitute(AcademicYear $year, Teacher $substitute): array
    {
        return $this->findBy(['academicYear' => $year, 'substitute' => $substitute, 'endedOn' => null]);
    }
}
