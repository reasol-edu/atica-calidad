<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Document;
use App\Entity\DocumentFileText;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Entity\TextIndexStatus;
use App\Search\TextNormalizer;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<Document>
 */
class DocumentRepository extends ServiceEntityRepository
{
    use TrashQueryTrait;

    /**
     * Leaves out a document being written that nobody has published yet (a DocumentDraft and no revision): it does not exist for anyone but
     * whoever may edit it, so no search, list or report may name it. The folder's own listing filters it per person instead
     * (App\Service\Writing\WrittenDocumentAccess).
     */
    private const string PUBLISHED = '(NOT EXISTS (SELECT 1 FROM App\Entity\DocumentDraft unpublished WHERE unpublished.document = d)'
        . ' OR EXISTS (SELECT 1 FROM App\Entity\DocumentRevision published WHERE published.document = d))';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /**
     * The folder's documents in position order, with their revisions and who uploaded them already
     * loaded: every caller reads them for each document, one lazy query apiece otherwise.
     *
     * @return list<Document>
     */
    public function findByFolder(Folder $folder): array
    {
        return $this->createQueryBuilder('d')
            ->leftJoin('d.revisions', 'r')->addSelect('r')
            ->leftJoin('r.uploadedBy', 'ub')->addSelect('ub')
            ->where('d.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->orderBy('d.position')
            // Stable tiebreak: without it, documents sharing a position (every document created
            // before positions were assigned on upload, all at 0) come back in an undefined
            // order that can differ between the render and a reorder action.
            ->addOrderBy('d.uploadedAt')
            ->addOrderBy('d.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every submission (document stamped with a cycle) of the centre's activities in the given
     * cycles, as light rows: its activity, cycle, when it was first uploaded and whether it has an
     * accepted revision, with the slot it was delivered for and its element (whose dates it follows) — what the compliance report
     * counts, without loading entities (or blobs).
     *
     * @param list<int> $cycleYears
     *
     * @return list<array{activityId: string, cycleYear: int, uploadedAt: \DateTimeImmutable, accepted: bool, element: ?string, slot: ?string}>
     */
    public function findSubmissionFiguresByCentreAndCycles(EducationalCentre $centre, array $cycleYears): array
    {
        /** @var list<array{activityId: \Symfony\Component\Uid\Uuid, cycleYear: int, uploadedAt: \DateTimeImmutable, accepted: mixed, element: ?\Symfony\Component\Uid\Uuid, slot: ?\Symfony\Component\Uid\Uuid}> $rows */
        $rows = $this->createQueryBuilder('d')
            ->select('a.id AS activityId', 'd.activityCycleYear AS cycleYear', 'd.uploadedAt AS uploadedAt', 'CASE WHEN d.activeRevision IS NULL THEN 0 ELSE 1 END AS accepted', 'e.id AS element', 's.id AS slot')
            ->join('d.folder', 'f')
            ->join('f.activity', 'a')
            ->leftJoin('d.activitySlot', 's')
            ->leftJoin('s.element', 'e')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->andWhere('d.activityCycleYear IN (:cycles)')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('cycles', $cycleYears)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $r): array => [
            'activityId' => $r['activityId']->toRfc4122(),
            'cycleYear'  => (int) $r['cycleYear'],
            'uploadedAt' => $r['uploadedAt'],
            'accepted'   => (bool) $r['accepted'],
            'element'    => $r['element']?->toRfc4122(),
            'slot'       => $r['slot']?->toRfc4122(),
        ], $rows);
    }

    /** @return list<int> every cycle year any submission or completion of the centre's activities is stamped with, newest first */
    public function findActivityCycleYearsByCentre(EducationalCentre $centre): array
    {
        /** @var list<int|string> $fromDocuments */
        $fromDocuments = $this->createQueryBuilder('d')
            ->select('DISTINCT d.activityCycleYear AS y')
            ->join('d.folder', 'f')
            ->join('f.activity', 'a')
            ->join('a.category', 'cat')
            ->where('cat.educationalCentre = :centre')
            ->andWhere('d.activityCycleYear IS NOT NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(static fn (int|string $y): int => (int) $y, $fromDocuments);
    }

    /**
     * The documents of an activity's folder stamped with one cycle year, revisions (and their
     * uploaders) already loaded — what ActivitySubmissionSlotBuilder::resolveSlot() indexes to
     * resolve every slot of the activity without a query each. Same order the single-slot lookup
     * (findOneByFolderProfileListItemNameAndFirstUploader) effectively used, made deterministic.
     *
     * @return list<Document>
     */
    public function findByFolderAndCycleYearWithRevisions(Folder $folder, int $activityCycleYear): array
    {
        return $this->createQueryBuilder('d')
            ->leftJoin('d.revisions', 'r')->addSelect('r')
            ->leftJoin('r.uploadedBy', 'ub')->addSelect('ub')
            ->leftJoin('d.activitySlot', 'slot')->addSelect('slot')
            ->where('d.folder = :folder')
            ->andWhere('d.activityCycleYear = :cycleYear')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->setParameter('cycleYear', $activityCycleYear)
            ->orderBy('d.uploadedAt')
            ->addOrderBy('d.id')
            ->getQuery()
            ->getResult();
    }

    /**
     * Every document of the centre's tree with its revisions and the active revision's uploader
     * already loaded (the master list reads them for each document), in the same order as
     * findByFolder — grouped by folder by the caller.
     *
     * @return list<Document>
     */
    public function findAllByCentreForMasterList(EducationalCentre $centre): array
    {
        return $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->leftJoin('d.revisions', 'r')->addSelect('r')
            ->leftJoin('d.activeRevision', 'ar')->addSelect('ar')
            ->leftJoin('ar.uploadedBy', 'ub')->addSelect('ub')
            ->where('s.educationalCentre = :centre')
            ->andWhere(self::PUBLISHED)
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('d.position')
            ->addOrderBy('d.uploadedAt')
            ->addOrderBy('d.id')
            ->getQuery()
            ->getResult();
    }

    /** Position for a document about to be added to $folder: it goes after every existing one. */
    public function nextPositionInFolder(Folder $folder): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->where('d.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findByIdAndFolder(string $id, Folder $folder): ?Document
    {
        $result = $this->createQueryBuilder('d')
            ->where('d.id = :id')
            ->andWhere('d.folder = :folder')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Document ? $result : null;
    }

    /** The document of $centre with $id, null for one of another centre or an id that is not a UUID (ids come from the browser). */
    public function findByIdAndCentre(string $id, EducationalCentre $centre): ?Document
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        $result = $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('d.id = :id')
            ->andWhere('s.educationalCentre = :centre')
            ->setParameter('id', $id, 'uuid')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Document ? $result : null;
    }

    /** Looked up by bare id; callers must verify ownership. */
    public function findById(string $id): ?Document
    {
        $result = $this->createQueryBuilder('d')
            ->where('d.id = :id')
            ->setParameter('id', $id, 'uuid')
            ->getQuery()
            ->getOneOrNullResult();

        return $result instanceof Document ? $result : null;
    }

    /**
     * Documents matching $query anywhere in the centre's tree — access filtering (folder
     * visibility, ancestor section visibility) is the caller's responsibility, same as
     * DocumentTreeAccessChecker is applied on top of findByFolder()/getVisibleFolders() elsewhere.
     * Matches the document's own name, its upload profile's name, or the active revision's
     * uploader's name — not just the document name — so searching "Tutor/a" or a teacher's name
     * also surfaces documents tagged/uploaded that way.
     *
     * @return list<Document>
     */
    public function searchByCentre(EducationalCentre $centre, string $query, int $limit = 30): array
    {
        return $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->leftJoin('d.uploadProfile', 'p')
            ->leftJoin('d.activeRevision', 'rev')
            ->leftJoin('rev.uploadedBy', 'u')
            ->where('s.educationalCentre = :centre')
            ->andWhere(self::PUBLISHED)
            ->andWhere(
                'UNACCENT(LOWER(d.name)) LIKE UNACCENT(LOWER(:query))'
                . ' OR UNACCENT(LOWER(p.name)) LIKE UNACCENT(LOWER(:query))'
                . ' OR UNACCENT(LOWER(u.name.firstName)) LIKE UNACCENT(LOWER(:query))'
                . ' OR UNACCENT(LOWER(u.name.lastName)) LIKE UNACCENT(LOWER(:query))'
            )
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('query', '%' . $query . '%')
            ->orderBy('d.name')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Documents of the centre whose active revision's text contains every one of $terms (folded: see TextNormalizer), by name.
     * Only the revision in force counts (a pending or superseded one is not a search target), and only a file whose text was
     * read. Obsolete folders are left out unless $includeObsolete. Paged because the caller filters candidates afterwards (who may
     * see them, which course they belong to) and may need more than the first page to fill its list.
     *
     * Starts from Document so the trash filter and the centre scope apply; the text itself is matched in SQL but never selected
     * here, and the file (a BLOB) is only joined, never hydrated.
     *
     * @param list<string> $terms
     *
     * @return list<Document>
     */
    public function searchContentByCentre(EducationalCentre $centre, array $terms, bool $includeObsolete, int $limit, int $offset = 0): array
    {
        if ($terms === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('d')
            ->addSelect('f', 'rev')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->join('d.activeRevision', 'rev')
            ->join('rev.file', 'file')
            ->join(DocumentFileText::class, 't', 'WITH', 't.file = file')
            ->where('s.educationalCentre = :centre')
            ->andWhere('t.status = :indexed')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('indexed', TextIndexStatus::Indexed);

        foreach ($terms as $i => $term) {
            $qb->andWhere(\sprintf("t.folded LIKE :term%d ESCAPE '!'", $i))->setParameter('term' . $i, TextNormalizer::likeContains($term));
        }
        if (!$includeObsolete) {
            $qb->andWhere('f.obsolete = false');
        }

        return $qb->orderBy('d.name')->addOrderBy('d.id')->setMaxResults($limit)->setFirstResult($offset)->getQuery()->getResult();
    }

    /**
     * The documents whose approved version is the newest in the centre, most recent first — plain
     * documents only: an activity's submissions are followed in Actividades, and a retired
     * (obsolete) folder is not news. Not filtered by what anyone may see: callers check that.
     *
     * @return list<Document>
     */
    public function findRecentlyRevisedByCentre(EducationalCentre $centre, int $limit = 30): array
    {
        return $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->join('d.activeRevision', 'rev')
            ->leftJoin('f.activity', 'act')
            ->where('s.educationalCentre = :centre')
            ->andWhere('act.id IS NULL')
            ->andWhere('f.obsolete = false')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('rev.revisedAt', SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Documents matching $query by their own name or their folder's name — for the activity
     * "related documents" picker, which the user explicitly wants searchable by either (unlike
     * searchByCentre(), which only matches the document's own name/uploader/profile and backs
     * unrelated global search UIs that shouldn't change behavior).
     *
     * @return Document[]
     */
    public function searchByCentreOrFolderName(EducationalCentre $centre, string $query, int $limit = 8): array
    {
        return $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere(self::PUBLISHED)
            ->andWhere('UNACCENT(LOWER(d.name)) LIKE UNACCENT(LOWER(:query)) OR UNACCENT(LOWER(f.name)) LIKE UNACCENT(LOWER(:query))')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('query', '%' . $query . '%')
            ->orderBy('d.name')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function nextPosition(Folder $folder): int
    {
        return (int) $this->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->where('d.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Whether any document was ever tagged, at upload time, with this exact list item as its
     * upload subprofile — used to decide whether a Responsabilidades › Catálogo del centro item can be safely
     * deleted (see SenecaListImporter) alongside SpecificProfileRepository::isListItemInUse() and
     * SpecificProfileAssignmentRepository::isListItemAssigned().
     */
    public function isListItemUsedByDocument(ListItem $item): bool
    {
        return $this->createQueryBuilder('d')
            ->select('1')
            ->where('d.uploadListItem = :item')
            ->setParameter('item', $item->getId(), 'uuid')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }

    /**
     * Resolves an activity submission slot (see ActivitySubmissionSlot) to its Document, if
     * anyone has already uploaded one — matched by identity, including NULL (a plain,
     * non-list-associated profile has $listItem === null, which must match exactly, not "any").
     * $firstUploader, when given (Individual submission scope), additionally requires the
     * document's own first (version 1) revision to have been uploaded by that exact teacher — two
     * different teachers submitting under the same profile/subprofile/name are two different
     * Documents, distinguished only by who created each one first.
     */
    public function findOneByFolderProfileListItemNameAndFirstUploader(
        Folder $folder,
        ?SpecificProfile $profile,
        ?ListItem $listItem,
        string $name,
        ?Teacher $firstUploader,
        int $activityCycleYear,
    ): ?Document {
        $qb = $this->createQueryBuilder('d')
            ->where('d.folder = :folder')
            ->andWhere('d.name = :name')
            ->andWhere('d.activityCycleYear = :cycleYear')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->setParameter('name', $name)
            ->setParameter('cycleYear', $activityCycleYear);

        if ($profile !== null) {
            $qb->andWhere('d.uploadProfile = :profile')->setParameter('profile', $profile->getId(), 'uuid');
        } else {
            $qb->andWhere('d.uploadProfile IS NULL');
        }

        if ($listItem !== null) {
            $qb->andWhere('d.uploadListItem = :listItem')->setParameter('listItem', $listItem->getId(), 'uuid');
        } else {
            $qb->andWhere('d.uploadListItem IS NULL');
        }

        if ($firstUploader !== null) {
            $qb->andWhere(
                'EXISTS ('
                . 'SELECT 1 FROM App\Entity\DocumentRevision r'
                . ' WHERE r.document = d AND r.version = 1 AND r.uploadedBy = :firstUploader'
                . ')'
            )->setParameter('firstUploader', $firstUploader->getId(), 'uuid');
        }

        $result = $qb->setMaxResults(1)->getQuery()->getOneOrNullResult();

        return $result instanceof Document ? $result : null;
    }

    /**
     * Documents of $centre whose next review is due on or before $until, soonest first — only in
     * folders that are neither obsolete nor backing an activity (the same scope as the document
     * master list). Folder and section are fetched along.
     *
     * @return list<Document>
     */
    public function findWithNextReviewUpTo(EducationalCentre $centre, \DateTimeImmutable $until): array
    {
        /** @var list<Document> $documents */
        $documents = $this->createQueryBuilder('d')
            ->addSelect('f', 's')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->leftJoin('f.activity', 'a')
            ->where('s.educationalCentre = :centre')
            ->andWhere(self::PUBLISHED)
            ->andWhere('d.nextReviewAt IS NOT NULL')
            ->andWhere('d.nextReviewAt <= :until')
            ->andWhere('f.obsolete = false')
            ->andWhere('a.id IS NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('until', $until, 'date_immutable')
            ->orderBy('d.nextReviewAt')
            ->addOrderBy('d.name')
            ->getQuery()
            ->getResult();

        return $documents;
    }

    /**
     * $folder's submissions for activity occurrence $activityCycleYear, with their revisions
     * fetched in the same query (their files stay lazy — no content is loaded): enough to tell
     * each one's state without a query per document.
     *
     * @return list<Document>
     */
    public function findSubmissionsWithRevisions(Folder $folder, int $activityCycleYear): array
    {
        /** @var list<Document> $documents */
        $documents = $this->createQueryBuilder('d')
            ->addSelect('r', 'slot')
            ->leftJoin('d.revisions', 'r')
            ->leftJoin('d.activitySlot', 'slot')
            ->where('d.folder = :folder')
            ->andWhere('d.activityCycleYear = :cycleYear')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->setParameter('cycleYear', $activityCycleYear)
            ->orderBy('d.position')
            // Ties broken as in the other listings: otherwise the order was the engine's (PostgreSQL's differs from SQLite's).
            ->addOrderBy('d.uploadedAt')
            ->addOrderBy('d.id')
            ->getQuery()
            ->getResult();

        return $documents;
    }

    /**
     * findSubmissionsWithRevisions() for many folders at once: the submissions of each folder stamped with any of its cycles, in the
     * same order, so a page of activity cards costs one query (per 300 folders) and not one per activity. The folders' cycles are
     * crossed (a folder may come with a cycle that was asked for another), so the caller keeps the pairs it needs.
     *
     * @param array<string, list<int>> $cyclesByFolder folder id (RFC 4122) => the cycle years wanted
     *
     * @return list<Document>
     */
    public function findSubmissionsWithRevisionsForFolders(array $cyclesByFolder): array
    {
        $documents = [];
        foreach (array_chunk($cyclesByFolder, 300, true) as $chunk) {
            $years = array_values(array_unique(array_merge(...array_values($chunk))));
            $qb = $this->createQueryBuilder('d')
                ->addSelect('r', 'slot')
                ->leftJoin('d.revisions', 'r')
                ->leftJoin('d.activitySlot', 'slot')
                ->andWhere('d.activityCycleYear IN (:cycleYears)')
                ->setParameter('cycleYears', $years)
                ->orderBy('d.position')
                ->addOrderBy('d.uploadedAt')
                ->addOrderBy('d.id');
            // One uuid parameter per folder, as PreloadsCollections does: the same on every database engine.
            $placeholders = [];
            foreach (array_keys($chunk) as $i => $folderId) {
                $placeholders[] = ':folder' . $i;
                $qb->setParameter('folder' . $i, Uuid::fromString((string) $folderId), 'uuid');
            }
            $found = $qb->andWhere('d.folder IN (' . implode(', ', $placeholders) . ')')->getQuery()->getResult();
            foreach ($found as $document) {
                $documents[] = $document;
            }
        }

        return $documents;
    }

    /**
     * For every document in $folder with an active revision: that revision's file id and original
     * filename, keyed by document id (RFC 4122). Read as plain columns so no DocumentFile gets
     * hydrated — that would load its whole content too (see DocumentFileRepository::writeContentTo()).
     *
     * @return array<string, array{fileId: Uuid, originalFilename: string}>
     */
    public function findActiveFilesInFolder(Folder $folder): array
    {
        $rows = $this->createQueryBuilder('d')
            ->select('d.id AS documentId', 'f.id AS fileId', 'f.originalFilename AS originalFilename')
            ->join('d.activeRevision', 'r')
            ->join('r.file', 'f')
            ->where('d.folder = :folder')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->getArrayResult();

        $files = [];
        foreach ($rows as $row) {
            if (is_array($row) && ($row['documentId'] ?? null) instanceof Uuid && ($row['fileId'] ?? null) instanceof Uuid && is_string($row['originalFilename'] ?? null)) {
                $files[$row['documentId']->toRfc4122()] = ['fileId' => $row['fileId'], 'originalFilename' => $row['originalFilename']];
            }
        }

        return $files;
    }

    /**
     * The activity cycles (first calendar year of each academic year) $folder holds submissions
     * for, most recent first.
     *
     * @return list<int>
     */
    public function findActivityCycleYearsInFolder(Folder $folder): array
    {
        $rows = $this->createQueryBuilder('d')
            ->select('DISTINCT d.activityCycleYear AS cycleYear')
            ->where('d.folder = :folder')
            ->andWhere('d.activityCycleYear IS NOT NULL')
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->orderBy('d.activityCycleYear', SortDirection::Descending)
            ->getQuery()
            ->getSingleColumnResult();

        $cycles = [];
        foreach ($rows as $cycle) {
            if (is_numeric($cycle)) {
                $cycles[] = (int) $cycle;
            }
        }

        return $cycles;
    }

    /**
     * Adopts every document already in $folder that isn't tied to any activity occurrence yet as a
     * submission of occurrence $activityCycleYear — for when a folder gets linked to an activity
     * after documents were uploaded to it. Returns how many were updated.
     */
    public function assignActivityCycleYearWhereMissing(Folder $folder, int $activityCycleYear): int
    {
        return $this->createQueryBuilder('d')
            ->update()
            ->set('d.activityCycleYear', ':cycleYear')
            ->where('d.folder = :folder')
            ->andWhere('d.activityCycleYear IS NULL')
            ->andWhere(self::PUBLISHED)
            ->setParameter('cycleYear', $activityCycleYear)
            ->setParameter('folder', $folder->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }

    /**
     * Documents that are activity submissions (their folder backs an Activity) matching $query —
     * used by the Actividades section's own search bar and by ⌘K's `documents` group (to decide
     * whether a hit should link to the activity instead of the document tree).
     *
     * @return list<Document>
     */
    public function searchActivitySubmissionsByCentre(EducationalCentre $centre, string $query, int $limit = 30): array
    {
        return $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.activity', 'a')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere(self::PUBLISHED)
            ->andWhere('UNACCENT(LOWER(d.name)) LIKE UNACCENT(LOWER(:query))')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->setParameter('query', '%' . $query . '%')
            ->orderBy('d.name')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * The centre's documents that have to be acknowledged as read: those with a version in force,
     * in a folder that requires it (Folder::requiresReadAcknowledgement()) and is neither obsolete
     * nor an activity's. By section, folder and position, as in the tree.
     *
     * @return list<Document>
     */
    public function findRequiringReadAcknowledgementByCentre(EducationalCentre $centre): array
    {
        return $this->createQueryBuilder('d')
            ->addSelect('f', 's', 'r', 'u')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->join('d.activeRevision', 'r')
            ->join('r.uploadedBy', 'u')
            ->leftJoin('f.activity', 'act')
            ->where('s.educationalCentre = :centre')
            ->andWhere('f.requiresReadAcknowledgement = true')
            ->andWhere('f.obsolete = false')
            ->andWhere('act.id IS NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('s.position')
            ->addOrderBy('f.position')
            ->addOrderBy('d.position')
            ->getQuery()
            ->getResult();
    }

    /**
     * The centre's documents in the trash, most recently deleted first.
     *
     * @return list<Document>
     */
    public function findTrashedByCentre(EducationalCentre $centre): array
    {
        return $this->withTrash(fn (): array => $this->createQueryBuilder('d')
            ->addSelect('f', 's')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('d.deletedAt IS NOT NULL')
            ->andWhere('s.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->orderBy('d.deletedAt', SortDirection::Descending)
            ->getQuery()
            ->getResult());
    }

    public function findTrashedByIdAndCentre(string $id, EducationalCentre $centre): ?Document
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->withTrash(function () use ($id, $centre): ?Document {
            $result = $this->createQueryBuilder('d')
                ->join('d.folder', 'f')
                ->join('f.documentSection', 's')
                ->where('d.id = :id')
                ->andWhere('d.deletedAt IS NOT NULL')
                ->andWhere('s.educationalCentre = :centre')
                ->setParameter('id', $id, 'uuid')
                ->setParameter('centre', $centre->getId(), 'uuid')
                ->getQuery()
                ->getOneOrNullResult();

            return $result instanceof Document ? $result : null;
        });
    }

    /** @return list<Document> the centre's documents deleted before $cutoff, for TrashService::purgeExpired() */
    public function findTrashedBefore(EducationalCentre $centre, \DateTimeImmutable $cutoff): array
    {
        return $this->withTrash(fn (): array => $this->createQueryBuilder('d')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('d.deletedAt < :cutoff')
            ->andWhere('s.educationalCentre = :centre')
            ->setParameter('cutoff', $cutoff)
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getResult());
    }

    /**
     * What every document of the centre that hangs from a list item or a profile says about them — the element or subprofile it was
     * uploaded under, the activity slot it was delivered for (ActivitySlotRepository::findReferencesByCentre() says what that names),
     * the profile — with where it is and the activity of its folder (if any), as scalars: what ListItemUsage reads to tell which of
     * them a deletion would leave without its element or its profile.
     *
     * @return list<array{id: mixed, name: string, item: mixed, slot: mixed, profile: mixed, folder: mixed, section: mixed, activity: mixed, title: ?string, category: mixed}>
     */
    public function findListItemAndProfileReferences(EducationalCentre $centre): array
    {
        /** @var list<array{id: mixed, name: string, item: mixed, slot: mixed, profile: mixed, folder: mixed, section: mixed, activity: mixed, title: ?string, category: mixed}> */
        return $this->createQueryBuilder('d')
            ->select('d.id AS id', 'd.name AS name', 'IDENTITY(d.uploadListItem) AS item', 'IDENTITY(d.activitySlot) AS slot', 'IDENTITY(d.uploadProfile) AS profile')
            ->addSelect('f.id AS folder', 'IDENTITY(f.documentSection) AS section', 'a.id AS activity', 'a.title AS title', 'IDENTITY(a.category) AS category')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->leftJoin('f.activity', 'a')
            ->where('s.educationalCentre = :centre')
            ->andWhere('d.uploadListItem IS NOT NULL OR d.activitySlot IS NOT NULL OR d.uploadProfile IS NOT NULL')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getScalarResult();
    }
}
