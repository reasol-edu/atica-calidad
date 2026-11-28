<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\EducationalCentre;
use App\Entity\FormModel;
use App\Entity\FormSubmission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FormSubmission>
 */
class FormSubmissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FormSubmission::class);
    }

    /** @return list<FormSubmission> every cycle of a slot, the most recent first */
    public function findByActivitySlot(Activity $activity, string $slotKey): array
    {
        /** @var list<FormSubmission> $found */
        $found = $this->findBy(['activity' => $activity, 'slotKey' => $slotKey], ['cycleYear' => 'DESC']);

        return $found;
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

    /** @return list<FormSubmission> every submission of an activity in one academic-year cycle */
    public function findByActivityCycle(Activity $activity, int $cycleYear): array
    {
        /** @var list<FormSubmission> $found */
        $found = $this->findBy(['activity' => $activity, 'cycleYear' => $cycleYear]);

        return $found;
    }

    public function findBySlot(Activity $activity, string $slotKey, int $cycleYear): ?FormSubmission
    {
        return $this->findOneBy(['activity' => $activity, 'slotKey' => $slotKey, 'cycleYear' => $cycleYear]);
    }

    /**
     * The slot key of every form of the centre — drafts too — with its activity, as scalars: the key holds the profile, the element and
     * the combination it is for (ActivitySubmissionSlot::key()), what ListItemUsage reads to tell which a deletion would orphan.
     *
     * @return list<array{slotKey: string, document: mixed, activity: mixed, title: string, category: mixed}>
     */
    public function findSlotKeysByCentre(EducationalCentre $centre): array
    {
        /** @var list<array{slotKey: string, document: mixed, activity: mixed, title: string, category: mixed}> */
        return $this->createQueryBuilder('s')
            ->select('s.slotKey AS slotKey', 'IDENTITY(s.document) AS document', 'a.id AS activity', 'a.title AS title', 'IDENTITY(a.category) AS category')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult();
    }
}
