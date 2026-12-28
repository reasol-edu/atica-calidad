<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\EducationalCentre;
use App\Entity\FormModel;
use App\Entity\FormModelRevision;
use App\Entity\FormSubmission;
use App\Entity\FormSubmissionRevision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<FormSubmission>
 */
class FormSubmissionRepository extends ServiceEntityRepository
{
    use TrashQueryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FormSubmission::class);
    }

    /** Whether any draft or delivered document was filled in with $revision of its model. */
    public function isRevisionUsed(FormModelRevision $revision): bool
    {
        foreach ([FormSubmission::class, FormSubmissionRevision::class] as $class) {
            $count = $this->getEntityManager()->createQueryBuilder()
                ->select('COUNT(x.id)')->from($class, 'x')
                ->where('x.modelRevision = :revision')->setParameter('revision', $revision->getId(), 'uuid')
                ->getQuery()->getSingleScalarResult();
            if ((int) $count > 0) {
                return true;
            }
        }

        return false;
    }

    /** @return list<FormSubmission> every cycle of a slot (by its key, ActivitySlot::getSlotKey()), the most recent first */
    public function findByActivitySlot(Activity $activity, string $slotKey): array
    {
        /** @var list<FormSubmission> */
        return $this->createQueryBuilder('s')
            ->join('s.activitySlot', 'slot')->addSelect('slot')
            ->where('s.activity = :activity')
            ->andWhere('slot.slotKey = :key')
            ->setParameter('activity', $activity->getId(), 'uuid')
            ->setParameter('key', $slotKey)
            ->orderBy('s.cycleYear', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /** @return list<FormSubmission> the submissions (drafts and delivered) of every activity filled with the model */
    public function findForModel(FormModel $model): array
    {
        /** @var list<FormSubmission> $found */
        $found = $this->createQueryBuilder('s')
            ->join('s.activity', 'a')
            ->where('a.formModel = :model')
            ->setParameter('model', $model->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        return $found;
    }

    /** @return list<FormSubmission> every submission of an activity in one academic-year cycle, with its slot (its key is read for each) */
    public function findByActivityCycle(Activity $activity, int $cycleYear): array
    {
        /** @var list<FormSubmission> */
        return $this->createQueryBuilder('s')
            ->leftJoin('s.activitySlot', 'slot')->addSelect('slot')
            ->where('s.activity = :activity')
            ->andWhere('s.cycleYear = :cycle')
            ->setParameter('activity', $activity->getId(), 'uuid')
            ->setParameter('cycle', $cycleYear)
            ->getQuery()
            ->getResult();
    }

    /** The form of a slot (by its key, ActivitySlot::getSlotKey()) in one cycle, if it was opened. */
    public function findBySlot(Activity $activity, string $slotKey, int $cycleYear): ?FormSubmission
    {
        /** @var FormSubmission|null */
        return $this->createQueryBuilder('s')
            ->join('s.activitySlot', 'slot')->addSelect('slot')
            ->where('s.activity = :activity')
            ->andWhere('slot.slotKey = :key')
            ->andWhere('slot.cycleYear = :cycle')
            ->setParameter('activity', $activity->getId(), 'uuid')
            ->setParameter('key', $slotKey)
            ->setParameter('cycle', $cycleYear)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * «Centre — activity» of every activity with a form (a draft too) owed by this teacher alone (the Individual scope: the slot names
     * them) — in the trash too: what keeps the teacher from being deleted (the slot's teacher has no ON DELETE, see ActivitySlot).
     *
     * @return list<string>
     */
    public function findActivitiesOwedBy(\App\Entity\Teacher $teacher): array
    {
        /** @var list<array{centre: string, title: string}> $rows */
        $rows = $this->withTrash(fn (): array => $this->createQueryBuilder('s')
            ->select('DISTINCT ec.name AS centre', 'a.title AS title')
            ->join('s.activitySlot', 'slot')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->join('cat.educationalCentre', 'ec')
            ->where('slot.teacher = :teacher')
            ->setParameter('teacher', $teacher->getId(), 'uuid')
            ->orderBy('ec.name')
            ->addOrderBy('a.title')
            ->getQuery()
            ->getScalarResult());

        return array_map(static fn (array $row): string => $row['centre'] . ' — ' . $row['title'], $rows);
    }

    /**
     * The slot of every form of the centre — drafts too — with its activity, as scalars: the slot names the profile, the element and
     * the combination it is for (ActivitySlotRepository::findReferencesByCentre()), what DeletionBlockers reads to tell which a deletion
     * would orphan.
     *
     * @return list<array{slot: mixed, document: mixed, activity: mixed, title: string, category: mixed, trashed: mixed}>
     */
    public function findSlotsByCentre(EducationalCentre $centre): array
    {
        // With the trash in: a form of an activity in the trash still holds its slot (see ActivitySlotRepository::findReferencesByCentre()).
        /** @var list<array{slot: mixed, document: mixed, activity: mixed, title: string, category: mixed, trashed: mixed}> */
        return $this->withTrash(fn (): array => $this->createQueryBuilder('s')
            // Its document only when it is not in the trash: one in the trash reads as none, so the form counts as a draft.
            ->select('IDENTITY(s.activitySlot) AS slot', 'd.id AS document', 'a.id AS activity', 'a.title AS title', 'IDENTITY(a.category) AS category', 'a.deletedAt AS trashed')
            ->leftJoin('s.document', 'd', 'WITH', 'd.deletedAt IS NULL')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult());
    }
}
