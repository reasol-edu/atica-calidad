<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\ActivityCompletion;
use App\Entity\ActivitySlot;
use App\Entity\ActivitySlotValue;
use App\Entity\Document;
use App\Entity\EducationalCentre;
use App\Entity\FormSubmission;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Uid\Uuid;

/**
 * Nothing may be deleted from under a slot (ActivitySlot: its references have no ON DELETE): what a delivery holds is not deletable,
 * and DeletionBlockers says why. But a slot can be left with nothing recorded for it — its document deleted, or only in the trash —,
 * and then it must not keep its element, its profile or its teacher from being deleted for no visible reason. So, whenever one of them
 * is removed (on every path: the screens, the imports), the slots that name it and hold nothing are deleted first. A document in the
 * trash loses its slot (it was deleted as far as the screens go; restored, it comes back without its delivery, as it would without
 * its element). A slot with a form, a draft too, is never touched: the removal then fails on the foreign key, as it must.
 *
 * Deleting a centre deletes all its slots and its «marcadas como hechas» first: the centre's lists and its activities both go in the
 * same cascade, and the database (PostgreSQL and InnoDB alike) refuses to delete a list item a slot value or a completion value still
 * names before the cascade reaches them. That runs at once, outside the flush: the caller must delete the centre in a transaction
 * (EducationalCentreController::delete()), or a failed flush would leave the centre without its forms.
 */
#[AsDoctrineListener(event: Events::preRemove)]
final class ActivitySlotCleanupListener
{
    public function preRemove(PreRemoveEventArgs $args): void
    {
        $entity = $args->getObject();
        $em     = $args->getObjectManager();

        match (true) {
            $entity instanceof ListItem        => $this->removeUnused($em, static fn (QueryBuilder $q): QueryBuilder => $q
                ->andWhere('s.listItem = :ref OR s.element = :ref OR EXISTS (SELECT 1 FROM ' . ActivitySlotValue::class . ' v WHERE v.slot = s AND v.listItem = :ref)')
                ->setParameter('ref', $entity->getId(), 'uuid')),
            $entity instanceof SpecificProfile => $this->removeUnused($em, static fn (QueryBuilder $q): QueryBuilder => $q
                ->andWhere('s.profile = :ref')->setParameter('ref', $entity->getId(), 'uuid')),
            $entity instanceof Teacher         => $this->removeUnused($em, static fn (QueryBuilder $q): QueryBuilder => $q
                ->andWhere('s.teacher = :ref')->setParameter('ref', $entity->getId(), 'uuid')),
            $entity instanceof EducationalCentre => $this->removeOfCentre($em, $entity),
            default                            => null,
        };
    }

    /**
     * Removed through the entity manager, not a bulk DELETE: they go in the same flush (and transaction) as what names them, before it
     * (the ORM deletes what references an entity first; their values go with them, cascade remove), and what the request already
     * loaded stays consistent. A document in the trash that pointed to one keeps it as null (ON DELETE SET NULL).
     *
     * @param \Closure(QueryBuilder): QueryBuilder $naming restricts the slots to the ones naming what is removed
     */
    private function removeUnused(EntityManagerInterface $em, \Closure $naming): void
    {
        $query = $em->createQueryBuilder()->select('s')->from(ActivitySlot::class, 's')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . FormSubmission::class . ' f WHERE f.activitySlot = s)')
            ->andWhere('NOT EXISTS (SELECT 1 FROM ' . Document::class . ' d WHERE d.activitySlot = s AND d.deletedAt IS NULL)');
        /** @var list<ActivitySlot> $unused */
        $unused = $naming($query)->getQuery()->getResult();
        foreach ($unused as $slot) {
            $em->remove($slot);
        }
    }

    /**
     * A bulk DELETE, at once (before the flush that deletes the centre): everything of the centre goes, documents and forms included,
     * so nothing loaded needs to stay consistent — and the ORM could not order these deletions before the centre's own cascade, which
     * the database does.
     */
    private function removeOfCentre(EntityManagerInterface $em, EducationalCentre $centre): void
    {
        // The activities in the trash too (TrashFilter would hide them, and their slots and completions would be left in the way).
        $filters = $em->getFilters();
        $enabled = $filters->isEnabled(\App\Doctrine\TrashFilter::NAME);
        if ($enabled) {
            $filters->disable(\App\Doctrine\TrashFilter::NAME);
        }
        try {
            $this->deleteOfCentre($em, $centre);
        } finally {
            if ($enabled) {
                $filters->enable(\App\Doctrine\TrashFilter::NAME);
            }
        }
    }

    private function deleteOfCentre(EntityManagerInterface $em, EducationalCentre $centre): void
    {
        $ids = $em->createQueryBuilder()->select('s.id')->from(ActivitySlot::class, 's')
            ->join('s.activity', 'a')
            ->join('a.category', 'c')
            ->where('c.educationalCentre = :centre')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->getSingleColumnResult();
        // One by one, with the id's own type (text or bytes, per engine); the values go with each (ON DELETE CASCADE).
        $delete = $em->createQueryBuilder()->delete(ActivitySlot::class, 's')->where('s.id = :id')->getQuery();
        foreach (array_keys(\App\Repository\IdSet::of($ids)) as $id) {
            $delete->setParameter('id', Uuid::fromString($id), 'uuid')->execute();
        }
        // The «marcadas como hechas» too, for the same reason: their values (ActivityCompletionValue) name the centre's list items
        // with no ON DELETE either; their values go with them.
        $em->createQueryBuilder()->delete(ActivityCompletion::class, 'x')
            ->where('x.activity IN (SELECT a.id FROM ' . \App\Entity\Activity::class . ' a JOIN a.category c WHERE c.educationalCentre = :centre)')
            ->setParameter('centre', $centre->getId(), 'uuid')
            ->getQuery()
            ->execute();
    }
}
