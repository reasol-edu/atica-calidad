<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Makes an academic year the active one of its centre. The substitutions between teachers belong to one year: those still going on end
 * with the year that stops being the active one ({@see TeacherReplacement::endAll()}).
 */
final class AcademicYearActivator
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly EducationalCentreRepository $centres,
        private readonly TeacherReplacement $replacement,
    ) {}

    /**
     * With the year that stops being active locked, as when starting a substitution: none can start in it meanwhile.
     *
     * @return int|null how many substitutions ended (null: nothing was done, someone else activated another year in the meantime)
     */
    public function activate(EducationalCentre $centre, AcademicYear $year, ?Teacher $actor = null): ?int
    {
        return $this->em->wrapInTransaction(function () use ($centre, $year, $actor): ?int {
            $previous = $centre->getActiveAcademicYear();
            $ended    = 0;
            if ($previous !== null && $previous !== $year) {
                if (!$this->lockActive($centre, $previous)) {
                    return null;
                }
                $ended = $this->replacement->endAll($centre, $actor);
                $this->em->flush();
            }
            $centre->setActiveAcademicYear($year);

            return $ended;
        });
    }

    /**
     * Locks the year until the end of the transaction and checks that it is still the active one: a substitution started after another
     * one is activated would be left open for good.
     */
    public function lockActive(EducationalCentre $centre, AcademicYear $year): bool
    {
        $this->em->lock($year, LockMode::PESSIMISTIC_WRITE);

        return $this->centres->isActiveYear($centre, $year);
    }
}
