<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Entity\ListItemTeacher;
use App\Entity\SpecificProfileAssignment;
use App\Entity\TeacherSubstitution;
use App\Repository\TeacherSubstitutionRepository;
use App\Service\TeacherReplacement;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Clock\ClockInterface;

/**
 * When a teacher loses a profile assignment or a list item (taken away by hand, by an import…), the substitutions they are doing
 * record it as lost: if it is given back to them later, it is on their own account and ending the substitution must not take
 * it away. Here and not in each of the many screens that take assignments away.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class InheritedAssignmentListener
{
    public function __construct(
        private readonly TeacherSubstitutionRepository $substitutions,
        private readonly ClockInterface $clock,
    ) {}

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em  = $args->getObjectManager();
        $uow = $em->getUnitOfWork();

        /** @var array<string, list<string>> $lost keys by teacher id */
        $lost    = [];
        $centres = [];
        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof SpecificProfileAssignment) {
                $item   = $entity;
                $centre = $entity->getSpecificProfile()->getEducationalCentre();
            } elseif ($entity instanceof ListItemTeacher) {
                $item   = $entity->getListItem();
                $centre = $item->getEducationalCentre();
            } else {
                continue;
            }
            $lost[$entity->getTeacher()->getId()->toRfc4122()][] = TeacherReplacement::keyOf($item);
            $centres[$centre->getId()->toRfc4122()]              = $centre;
        }

        foreach ($centres as $centre) {
            foreach ($this->substitutions->findOpenByCentre($centre) as $substitution) {
                $keys = $lost[$substitution->getSubstitute()->getId()->toRfc4122()] ?? [];
                if (array_intersect($keys, $substitution->getInherited()) !== []) {
                    $substitution->markLost($keys, $this->clock->now());
                    $uow->recomputeSingleEntityChangeSet($em->getClassMetadata(TeacherSubstitution::class), $substitution);
                }
            }
        }
    }
}
