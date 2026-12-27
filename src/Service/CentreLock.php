<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\EducationalCentre;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Does something with a centre locked, so that two people cannot do it at the same time in it: working out the next free code (of a
 * finding, an action, an audit) and saving it. Whoever comes second waits and reads what the first one saved, instead of getting the
 * same code and failing on the unique constraint.
 */
final class CentreLock
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * What has to be seen by the next one must be flushed inside. An exception undoes what was saved but, unlike with
     * EntityManagerInterface::wrapInTransaction(), leaves the entity manager usable: a workflow step that cannot be taken is an answer,
     * not a failure.
     *
     * @template T
     *
     * @param \Closure(): T $do
     *
     * @return T
     */
    public function during(EducationalCentre $centre, \Closure $do): mixed
    {
        return $this->em->getConnection()->transactional(function () use ($centre, $do): mixed {
            // First of all: what is read before the lock would not see what someone else saves while waiting (MySQL).
            $this->em->lock($centre, LockMode::PESSIMISTIC_WRITE);

            return $do();
        });
    }
}
