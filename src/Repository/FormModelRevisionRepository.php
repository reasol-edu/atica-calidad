<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\DocumentRevision;
use App\Entity\FormModel;
use App\Entity\FormModelRevision;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use SortDirection;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<FormModelRevision>
 */
class FormModelRevisionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FormModelRevision::class);
    }

    public function findByRevision(DocumentRevision $revision): ?FormModelRevision
    {
        return $this->findOneBy(['revision' => $revision]);
    }

    /** The newest approved revision of a model, whatever is in force: what to go back to when it is a file uploaded as a version. */
    public function findLatestApproved(FormModel $model): ?FormModelRevision
    {
        /** @var list<FormModelRevision> $revisions */
        $revisions = $this->createQueryBuilder('r')
            ->join('r.revision', 'd')->addSelect('d')
            ->where('r.model = :model')
            ->setParameter('model', $model->getId(), 'uuid')
            ->orderBy('d.version', SortDirection::Descending)
            ->getQuery()
            ->getResult();

        return array_find($revisions, static fn (FormModelRevision $r): bool => $r->getRevision()->isApproved());
    }

    /** The last revision sent of a model (pending review or not): what the draft is compared with to know what is still to send. */
    public function findLatest(FormModel $model): ?FormModelRevision
    {
        /** @var FormModelRevision|null $found */
        $found = $this->createQueryBuilder('r')
            ->join('r.revision', 'dr')
            ->where('r.model = :model')
            ->setParameter('model', $model->getId(), 'uuid')
            ->orderBy('dr.version', SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $found;
    }

    /** Whether the document of the model is in the trash: the filter hides it, and it cannot even be read. */
    public function isInTrash(FormModel $model): bool
    {
        try {
            $model->getDocument()->getName();
        } catch (EntityNotFoundException) {
            return true;
        }

        return $model->getDocument()->isTrashed();
    }

    /**
     * The revision in force of a model: the one its document has approved and active. Null while none was approved — and when what is in
     * force is a file uploaded as a version, or the model is in the trash (neither is let any more, see FormModelUse).
     */
    public function findInForce(FormModel $model): ?FormModelRevision
    {
        $active = $this->isInTrash($model) ? null : $model->getDocument()->getActiveRevision();

        return $active === null ? null : $this->findByRevision($active);
    }

    /**
     * The revision in force of every model of a centre, in ONE query (what `findInForce()` costs per model, several queries each, for a
     * screen that walks all the activities).
     *
     * @return array<string, FormModelRevision> by the id of the model
     */
    public function findAllInForceByCentre(\App\Entity\EducationalCentre $centre): array
    {
        /** @var list<FormModelRevision> $found */
        $found = $this->createQueryBuilder('r')
            ->join('r.model', 'm')->addSelect('m')
            ->join('m.document', 'd')
            ->join('d.folder', 'f')
            ->join('f.documentSection', 's')
            ->where('s.educationalCentre = :centre')
            ->andWhere('r.revision = d.activeRevision')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getResult();

        $byModel = [];
        foreach ($found as $revision) {
            $byModel[$revision->getModel()->getId()->toRfc4122()] = $revision;
        }

        return $byModel;
    }

    public function findByIdAndModel(string $id, FormModel $model): ?FormModelRevision
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->findOneBy(['id' => Uuid::fromString($id), 'model' => $model]);
    }
}
