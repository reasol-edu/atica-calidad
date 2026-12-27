<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\NonWorkingDay;
use App\Entity\SchoolEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<AcademicYear>
 */
class AcademicYearRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AcademicYear::class);
    }

    public function findById(string $id): ?AcademicYear
    {
        $result = $this->createQueryBuilder('ay')
            ->where('ay.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof AcademicYear ? $result : null;
    }

    /** @return AcademicYear[] */
    public function findByCentreOrderedByName(EducationalCentre $centre): array
    {
        return $this->createQueryBuilder('ay')
            ->where('ay.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('ay.name', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * What hangs from each of the centre's years, by kind and leaving out what a year has none of: one query per kind for them all.
     * Everything is deleted with its year except the plan actions, which are kept without one, and so out of every improvement plan.
     * An entity that starts to reference AcademicYear has to be added here (AcademicYearControllerTest checks it).
     *
     * @return array<string, array<string, int>> year id (RFC 4122) => kind => how many
     */
    public function countContentsByCentre(EducationalCentre $centre): array
    {
        $kinds = [
            'non_working_days'      => 'App\Entity\NonWorkingDay x JOIN x.academicYear ay',
            'events'                => 'App\Entity\SchoolEvent x JOIN x.academicYear ay',
            'teachers'              => 'App\Entity\AcademicYear ay JOIN ay.teachers x',
            'substitutions'         => 'App\Entity\TeacherSubstitution x JOIN x.academicYear ay',
            'audits'                => 'App\Entity\Audit x JOIN x.program p JOIN p.academicYear ay',
            'audit_evidence'        => 'App\Entity\QualityAttachment x JOIN x.auditItem i JOIN i.audit a JOIN a.program p JOIN p.academicYear ay',
            'management_reviews'    => 'App\Entity\ManagementReview x JOIN x.academicYear ay',
            'indicator_targets'     => 'App\Entity\IndicatorTarget x JOIN x.academicYear ay',
            'measurement_calendars' => 'App\Entity\MeasurementCalendar x JOIN x.academicYear ay',
            'measurements'          => 'App\Entity\Measurement x JOIN x.period p JOIN p.calendar c JOIN c.academicYear ay',
            'plan_actions'          => 'App\Entity\ImprovementAction x JOIN x.academicYear ay',
        ];

        $contents = [];
        foreach ($kinds as $kind => $from) {
            /** @var list<array{id: Uuid, total: int|string}> $rows */
            $rows = $this->getEntityManager()
                ->createQuery("SELECT ay.id AS id, COUNT(x.id) AS total FROM {$from} WHERE ay.educationalCentre = :centre GROUP BY ay.id")
                ->setParameter('centre', $centre->getId(), 'uuid')
                ->getArrayResult();
            foreach ($rows as $row) {
                $contents[$row['id']->toRfc4122()][$kind] = (int) $row['total'];
            }
        }

        return $contents;
    }

    /** Deletes the year's non-working days and events: their foreign key holds the year, so they go before it. */
    public function deleteCalendarOf(AcademicYear $year): void
    {
        foreach ([NonWorkingDay::class, SchoolEvent::class] as $entity) {
            $this->getEntityManager()
                ->createQuery("DELETE FROM {$entity} x WHERE x.academicYear = :year")
                ->setParameter('year', $year->getId(), 'uuid')
                ->execute();
        }
    }

    public function findByCentreAndId(EducationalCentre $centre, string $yearId): ?AcademicYear
    {
        if (!Uuid::isValid($yearId)) {
            return null;
        }

        $result = $this->createQueryBuilder('ay')
            ->where('ay.educationalCentre = :centre')
            ->andWhere('ay.id = :id')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('id', $yearId, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof AcademicYear ? $result : null;
    }
}
