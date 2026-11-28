<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\EducationalCentre;
use App\Entity\FormModel;
use App\Entity\FormSubmission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;

/**
 * @extends ServiceEntityRepository<FormSubmission>
 */
class FormSubmissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FormSubmission::class);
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
     * The slot of every form of the centre — drafts too — with its activity, as scalars: the slot names the profile, the element and
     * the combination it is for (ActivitySlotRepository::findReferencesByCentre()), what DeletionBlockers reads to tell which a deletion
     * would orphan.
     *
     * @return list<array{slot: mixed, document: mixed, activity: mixed, title: string, category: mixed}>
     */
    public function findSlotsByCentre(EducationalCentre $centre): array
    {
        /** @var list<array{slot: mixed, document: mixed, activity: mixed, title: string, category: mixed}> */
        return $this->createQueryBuilder('s')
            // Its document through a join, not IDENTITY(): one in the trash (TrashFilter) reads as none, so the form counts as a draft.
            ->select('IDENTITY(s.activitySlot) AS slot', 'd.id AS document', 'a.id AS activity', 'a.title AS title', 'IDENTITY(a.category) AS category')
            ->leftJoin('s.document', 'd')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult();
    }
}
