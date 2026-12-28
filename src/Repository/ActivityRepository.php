<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivityDimension;
use App\Entity\ActivityListItemDeadline;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Activity>
 */
class ActivityRepository extends ServiceEntityRepository
{
    use PreloadsCollections;
    use TrashQueryTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Activity::class);
    }

    /**
     * The centre's activities in the trash, most recently deleted first.
     *
     * @return list<Activity>
     */
    public function findTrashedByCentre(EducationalCentre $centre): array
    {
        return $this->withTrash(fn (): array => $this->createQueryBuilder('a')
            ->addSelect('c')
            ->join('a.category', 'c')
            ->where('a.deletedAt IS NOT NULL')
            ->andWhere('c.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('a.deletedAt', SortDirection::Descending)
            ->getQuery()
            ->getResult());
    }

    public function findTrashedByIdAndCentre(string $id, EducationalCentre $centre): ?Activity
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->withTrash(function () use ($id, $centre): ?Activity {
            $result = $this->createQueryBuilder('a')
                ->join('a.category', 'c')
                ->where('a.id = :id')
                ->andWhere('a.deletedAt IS NOT NULL')
                ->andWhere('c.educationalCentre = :centre')
                ->setParameter('id', $id, 'uuid')
                ->setParameter('centre', $centre->getId(), 'uuid')
                ->getQuery()
                ->getOneOrNullResult();

            return $result instanceof Activity ? $result : null;
        });
    }

    /** @return list<Activity> the centre's activities deleted before $cutoff, for TrashService::purgeExpired() */
    public function findTrashedBefore(EducationalCentre $centre, \DateTimeImmutable $cutoff): array
    {
        return $this->withTrash(fn (): array => $this->createQueryBuilder('a')
            ->join('a.category', 'c')
            ->where('a.deletedAt < :cutoff')
            ->andWhere('c.educationalCentre = :centre')
            ->setParameter('cutoff', $cutoff)
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getResult());
    }

    /**
     * The centre's activities delivered by filling a model (hidden ones too: the list of models is for whoever manages them), by title,
     * with their category: what Gestión › Modelos de documento links each model to.
     *
     * @return list<Activity>
     */
    public function findUsingAFormModel(EducationalCentre $centre): array
    {
        /** @var list<Activity> $activities */
        $activities = $this->createQueryBuilder('a')
            ->join('a.category', 'c')->addSelect('c')
            ->where('c.educationalCentre = :centre')
            ->andWhere('a.formModel IS NOT NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('a.title')
            ->getQuery()
            ->getResult();

        return $activities;
    }

    /**
     * Fetch-joins relatedDocuments (and just enough of each one — its active revision and its
     * folder/section — to render a download link and a tree-location icon) so that rendering a
     * category's activity list doesn't re-query per activity per related document.
     *
     * Hidden activities (see Activity::isHidden()) are left out unless $includeHidden — pass it
     * only for whoever may edit activities.
     *
     * @return Activity[]
     */
    public function findByCategory(ActivityCategory $category, bool $includeHidden = false): array
    {
        $qb = $this->createQueryBuilder('a')
            ->leftJoin('a.relatedDocuments', 'rd')
            ->addSelect('rd')
            ->leftJoin('rd.activeRevision', 'rdr')
            ->addSelect('rdr')
            ->leftJoin('rd.folder', 'rdf')
            ->addSelect('rdf')
            ->leftJoin('rdf.documentSection', 'rdfs')
            ->addSelect('rdfs')
            ->where('a.category = :category')
            ->setParameter('category', $category->getId(), 'uuid')
            ->orderBy('a.position');
        if (!$includeHidden) {
            $qb->andWhere('a.hidden = false');
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @return list<Activity> every visible activity across every category of the centre, ordered by
     *         category then position. Hidden ones (see Activity::isHidden()) never count — every
     *         caller is an aggregate or a per-teacher listing: dashboard, calendar, reminders, reports.
     */
    public function findAllByCentre(EducationalCentre $centre, bool $includeHidden = false): array
    {
        // Category (and its parent, for the path) and folder come along: every caller reads them
        // for each activity (obligations, status rows), one lazy query apiece otherwise.
        $qb = $this->createQueryBuilder('a')
            ->join('a.category', 'c')->addSelect('c')
            ->leftJoin('c.parent', 'cp')->addSelect('cp')
            ->leftJoin('a.folder', 'f')->addSelect('f')
            ->where('c.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('c.position')
            ->addOrderBy('a.position');
        if (!$includeHidden) {
            $qb->andWhere('a.hidden = false');
        }

        /** @var list<Activity> $activities */
        $activities = $qb->getQuery()->getResult();
        $this->preloadRelations($activities);

        return $activities;
    }

    /**
     * Initializes, with one query per collection for the whole list, the profile and deadline
     * collections every caller of findAllByCentre() walks for each activity and its folder: lazily
     * that's one query per activity and collection, which grows with the centre's activities.
     *
     * @param list<Activity> $activities
     */
    private function preloadRelations(array $activities): void
    {
        $folders = [];
        foreach ($activities as $activity) {
            $folder = $activity->getFolder();
            if ($folder !== null) {
                $folders[$folder->getId()->toRfc4122()] = $folder;
            }
        }
        $folders = array_values($folders);

        $this->preloadCollection(Activity::class, $activities, 'profileRestrictions', ['specificProfile', 'listItem']);
        $this->preloadCollection(Activity::class, $activities, 'responsibleProfiles', ['specificProfile', 'listItem']);
        $this->preloadCollection(Activity::class, $activities, 'listItemDeadlines', ['listItem']);
        $this->preloadCollection(Activity::class, $activities, 'dimensions', ['list']);
        foreach (['uploadProfiles', 'responsibleProfiles', 'approvers', 'visibilityProfiles'] as $field) {
            $this->preloadCollection(Folder::class, $folders, $field, ['specificProfile', 'listItem']);
        }
        $this->preloadCollection(Folder::class, $folders, 'approvalSteps');
    }

    /** @return list<Activity> whose title matches $query anywhere in the centre's categories, ordered by title */
    public function searchByCentre(EducationalCentre $centre, string $query, int $limit = 30, bool $includeHidden = false): array
    {
        $qb = $this->createQueryBuilder('a')
            ->join('a.category', 'c')
            ->where('c.educationalCentre = :centre')
            ->andWhere('UNACCENT(LOWER(a.title)) LIKE UNACCENT(LOWER(:query))')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('query', '%' . $query . '%')
            ->orderBy('a.title')
            ->setMaxResults($limit);
        if (!$includeHidden) {
            $qb->andWhere('a.hidden = false');
        }

        return $qb->getQuery()->getResult();
    }

    /** Looked up by bare id (the category/centre isn't known ahead of time from the URL); callers must verify ownership. */
    public function findById(string $id): ?Activity
    {
        $result = $this->createQueryBuilder('a')
            ->where('a.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Activity ? $result : null;
    }

    /**
     * The activity of $centre with $id, null for one of another centre or an id that is not a UUID (ids come from the browser).
     * Hidden ones included: whether a hidden activity exists for the person asking is the caller's to decide.
     */
    public function findByIdAndCentre(string $id, EducationalCentre $centre): ?Activity
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $result = $this->createQueryBuilder('a')
            ->join('a.category', 'c')
            ->where('a.id = :id')
            ->andWhere('c.educationalCentre = :centre')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Activity ? $result : null;
    }

    public function findByIdAndCategory(string $id, ActivityCategory $category): ?Activity
    {
        $result = $this->createQueryBuilder('a')
            ->where('a.id = :id')
            ->andWhere('a.category = :category')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('category', $category->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Activity ? $result : null;
    }

    public function findByFolder(Folder $folder): ?Activity
    {
        $result = $this->createQueryBuilder('a')
            ->where('a.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Activity ? $result : null;
    }

    public function nextPosition(ActivityCategory $category): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->where('a.category = :category')
            ->setParameter('category', $category->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Every list item the centre's activities are configured with, which a deletion would silently take from them: the lists they
     * split their submissions by ('dimension', cascade: the activity loses the dimension and every key changes), the list of elements
     * they name their submissions after ('element', set null: the activity stops being split) and the values with dates of their own
     * ('deadline', cascade: those dates are lost). Scalar rows, three queries, for ListItemUsage.
     *
     * @return list<array{kind: 'dimension'|'element'|'deadline', item: mixed, activity: mixed, title: string, category: mixed}>
     */
    public function findListItemUses(EducationalCentre $centre): array
    {
        $em   = $this->getEntityManager();
        $rows = [];
        foreach ([
            'dimension' => 'SELECT IDENTITY(x.list) AS item, a.id AS activity, a.title AS title, IDENTITY(a.category) AS category FROM ' . ActivityDimension::class . ' x JOIN x.activity a JOIN a.category c WHERE c.educationalCentre = :centre',
            'element'   => 'SELECT IDENTITY(a.listItem) AS item, a.id AS activity, a.title AS title, IDENTITY(a.category) AS category FROM ' . Activity::class . ' a JOIN a.category c WHERE c.educationalCentre = :centre AND a.listItem IS NOT NULL',
            'deadline'  => 'SELECT IDENTITY(x.listItem) AS item, a.id AS activity, a.title AS title, IDENTITY(a.category) AS category FROM ' . ActivityListItemDeadline::class . ' x JOIN x.activity a JOIN a.category c WHERE c.educationalCentre = :centre',
        ] as $kind => $dql) {
            /** @var list<array{item: mixed, activity: mixed, title: string, category: mixed}> $found */
            $found = $em->createQuery($dql)->setParameter('centre', $centre->getId(), 'uuid')->getScalarResult();
            foreach ($found as $row) {
                $rows[] = ['kind' => $kind] + $row;
            }
        }

        return $rows;
    }
}
