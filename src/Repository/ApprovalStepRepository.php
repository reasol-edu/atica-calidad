<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\ApprovalStep;
use App\Entity\ApprovalStepState;
use App\Entity\Document;
use App\Entity\DocumentRevision;
use App\Entity\EducationalCentre;
use App\Entity\FormSubmissionRevision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApprovalStep>
 */
class ApprovalStepRepository extends ServiceEntityRepository
{
    use PreloadsCollections;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApprovalStep::class);
    }

    /**
     * Takes the step for whoever is about to do something with it: false when somebody did in between — of two at once only the first
     * gets true. The caller has a transaction open, so that the other waits for what this one does with it.
     */
    public function claim(ApprovalStep $step): bool
    {
        $claimed = $this->createQueryBuilder('s')->update()
            ->set('s.turn', 's.turn + 1')
            ->where('s.id = :id')->setParameter('id', $step->getId(), 'uuid')
            ->andWhere('s.turn = :turn')->setParameter('turn', $step->getTurn())
            ->andWhere('s.state = :pending')->setParameter('pending', ApprovalStepState::Pending->value)
            ->getQuery()
            ->execute() === 1;
        if ($claimed) {
            $step->takeTurn();
        }

        return $claimed;
    }

    /**
     * Loads the steps of $revisions, and who they ask, in a couple of queries.
     *
     * @param list<DocumentRevision> $revisions
     */
    public function preload(array $revisions): void
    {
        $this->preloadCollection(DocumentRevision::class, $revisions, 'steps', ['decidedBy']);
        $steps = [];
        foreach ($revisions as $revision) {
            array_push($steps, ...array_values($revision->getSteps()->toArray()));
        }
        $this->preloadCollection(ApprovalStep::class, $steps, 'profiles', ['specificProfile', 'listItem']);
    }

    /**
     * preload() for every revision of $documents.
     *
     * @param list<Document> $documents
     */
    public function preloadForDocuments(array $documents): void
    {
        $revisions = [];
        foreach ($documents as $document) {
            array_push($revisions, ...array_values($document->getRevisions()->toArray()));
        }
        $this->preload($revisions);
    }

    /**
     * The steps still to be decided in $centre (waiting their turn too), with who they ask.
     *
     * @return list<ApprovalStep>
     */
    public function findOpenByCentre(EducationalCentre $centre): array
    {
        /** @var list<ApprovalStep> */
        return $this->createQueryBuilder('s')
            ->addSelect('r', 'd', 'f', 'p', 'sp', 'li')
            ->join('s.revision', 'r')
            ->join('r.document', 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 'sec')
            ->leftJoin('s.profiles', 'p')
            ->leftJoin('p.specificProfile', 'sp')
            ->leftJoin('p.listItem', 'li')
            ->where('sec.educationalCentre = :centre')
            ->andWhere('r.pendingReview = true')
            ->andWhere('s.state IN (:open)')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('open', [ApprovalStepState::Pending->value, ApprovalStepState::Waiting->value])
            ->orderBy('r.revisedAt')
            ->addOrderBy('s.position')
            ->getQuery()
            ->getResult();
    }

    /**
     * The profiles of every step of the centre's delivered forms, with its activity, as scalars: a step keeps the profile that decided
     * (or has to decide) it, which deleting the profile would erase (set null) — for DeletionBlockers.
     *
     * @return list<array{profile: mixed, activity: mixed, title: string, category: mixed}>
     */
    public function findProfileReferences(EducationalCentre $centre): array
    {
        /** @var list<array{profile: mixed, activity: mixed, title: string, category: mixed}> */
        return $this->createQueryBuilder('st')
            ->select('IDENTITY(p.specificProfile) AS profile', 'a.id AS activity', 'a.title AS title', 'IDENTITY(a.category) AS category')
            ->join('st.profiles', 'p')
            ->join(FormSubmissionRevision::class, 'r', 'WITH', 'r.revision = st.revision')
            ->join('r.submission', 's')
            ->join('s.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->andWhere('p.specificProfile IS NOT NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult();
    }
}
