<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Model\SubstitutionItem;
use App\Repository\ListItemRepository;
use App\Repository\SpecificProfileAssignmentRepository;
use App\Repository\SpecificProfileRepository;
use App\Repository\TeacherRepository;
use App\Repository\TeacherSubstitutionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * When a teacher takes over from another (a leave, a change of post…), they get what the replaced teacher has in the centre:
 *
 *  - the **profile assignments** (a whole profile or one element of its list: a "subprofile"),
 *  - the **list items** they are associated with (the subjects, groups… they teach),
 *  - and the **open responsibilities**: the improvement actions not done, the active indicators, the analysis of the open findings
 *    and the audits not closed they answer for ({@see TeacherRepository::findOpenResponsibilities()}).
 *
 * The first two are a **copy**: the replaced teacher keeps theirs. What was added is recorded ({@see TeacherSubstitution}) and when the
 * substitution ends, exactly that is taken away from the substitute. The responsibilities have a single holder, so they are
 * **handed over** (moved to the substitute) and are not given back: whoever holds them stays accountable until someone reassigns them.
 * Centre-wide roles (administration, quality manager, internal auditor) are not inherited: they belong to the person, not to the post.
 *
 * A substitution belongs to one academic year: activating another ends those still open ({@see endAll()}, called by
 * {@see AcademicYearActivator}). Otherwise the substitute would keep the profiles and list items, which belong to the centre and not
 * to the year.
 *
 * No method flushes, and each reads from the database what a substitute has: flush between two calls that depend on each other.
 */
final class TeacherReplacement
{
    /** The keys under which each inherited thing is recorded: the prefix and the identifier of whatever it is. */
    public const string ASSIGNMENT = 'assignment:';
    public const string LIST_ITEM  = 'list:';

    private const array COUNTERS = [self::ASSIGNMENT => 'assignments', self::LIST_ITEM => 'lists'];

    public function __construct(
        private readonly SpecificProfileAssignmentRepository $assignments,
        private readonly ListItemRepository $listItems,
        private readonly SpecificProfileRepository $profiles,
        private readonly TeacherRepository $teachers,
        private readonly TeacherSubstitutionRepository $substitutions,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly ActivityLogger $activityLogger,
    ) {}

    /**
     * Starts $to's substitution of $from (both of the year) and copies what $from has. If $to was already replacing them, completes
     * what is missing (except what was taken away from them in the meantime, which is not given back) and, if a day is given, corrects
     * since when.
     *
     * @param \DateTimeImmutable|null $startsOn since when they replace them (default: today, or the day it already had)
     * @param bool                    $adopt    whether what both already had in common is also part of the substitution (it was copied
     *                                          by hand earlier): it will be taken away when it ends
     *
     * @return array{assignments: int, lists: int, responsibilities: int, withheld: int, since: \DateTimeImmutable} what was copied (not
     *         counting what $to already had) and handed over, how many things are not given back, and since when
     *
     * @throws TeacherReplacementException
     */
    public function start(Teacher $from, Teacher $to, AcademicYear $year, ?Teacher $actor = null, ?\DateTimeImmutable $startsOn = null, bool $adopt = false): array
    {
        if ($from === $to) {
            throw new TeacherReplacementException(TeacherReplacementException::SAME_TEACHER);
        }
        $today = $this->clock->now()->setTime(0, 0);
        if ($startsOn !== null && $startsOn > $today) {
            throw new TeacherReplacementException(TeacherReplacementException::FUTURE_START);
        }

        $substitution = $this->substitutions->findOpenByReplaced($year, $from);
        if ($substitution !== null && $substitution->getSubstitute() !== $to) {
            throw new TeacherReplacementException(TeacherReplacementException::ALREADY_REPLACED, $from, $substitution->getSubstitute());
        }
        // Whoever has someone replacing them right now cannot replace anybody (nor could a circle be closed).
        $own = $this->substitutions->findOpenByReplaced($year, $to);
        if ($own !== null) {
            throw new TeacherReplacementException(TeacherReplacementException::SUBSTITUTE_IS_REPLACED, $to, $own->getSubstitute());
        }

        if ($substitution === null) {
            $substitution = new TeacherSubstitution($year, $from, $to, $startsOn ?? $today, $actor);
            $this->em->persist($substitution);
        } elseif ($startsOn !== null) {
            $substitution->setStartsOn($startsOn);
        }

        $copied    = ['assignments' => 0, 'lists' => 0, 'responsibilities' => 0];
        $inherited = [];
        $withheld  = 0;
        $lost      = $substitution->getLost();
        foreach ($this->assignmentsOf($from, $year) as $key => $item) {
            if ($this->has($to, $item)) {
                if ($adopt) {
                    $inherited[] = $key;
                }
                continue;
            }
            if (isset($lost[$key])) {
                ++$withheld;
                continue;
            }
            $this->add($to, $item);
            $inherited[] = $key;
            ++$copied[self::COUNTERS[self::kindOf($key)]];
        }
        $substitution->addInherited($inherited);
        $copied['responsibilities'] = $this->handOverResponsibilities($from, $to, $year);

        $this->activityLogger->record('teacher.replacement_started', [
            'replaced'   => $from->getUsername(),
            'substitute' => $to->getUsername(),
            'since'      => $substitution->getStartsOn()->format('Y-m-d'),
        ] + $copied, $year->getEducationalCentre());

        return $copied + ['withheld' => $withheld, 'since' => $substitution->getStartsOn()];
    }

    /**
     * Corrects since when a teacher is being replaced, without touching what anybody has (also when their substitute is being replaced).
     *
     * @return TeacherSubstitution|null the corrected substitution (null: nobody replaces them)
     *
     * @throws TeacherReplacementException
     */
    public function changeStart(Teacher $replaced, AcademicYear $year, \DateTimeImmutable $startsOn): ?TeacherSubstitution
    {
        if ($startsOn > $this->clock->now()->setTime(0, 0)) {
            throw new TeacherReplacementException(TeacherReplacementException::FUTURE_START);
        }

        $substitution = $this->substitutions->findOpenByReplaced($year, $replaced)?->setStartsOn($startsOn);
        if ($substitution !== null) {
            $this->activityLogger->record('teacher.replacement_changed', [
                'replaced'   => $replaced->getUsername(),
                'substitute' => $substitution->getSubstitute()->getUsername(),
                'since'      => $substitution->getStartsOn()->format('Y-m-d'),
            ], $year->getEducationalCentre());
        }

        return $substitution;
    }

    /**
     * What the substitute of a substitution going on has, by where it comes from, and what they inherited and no longer have.
     *
     * @return array{inherited: list<SubstitutionItem>, own: list<SubstitutionItem>, others: list<SubstitutionItem>, lost: list<SubstitutionItem>}
     */
    public function breakdown(TeacherSubstitution $substitution): array
    {
        $year   = $substitution->getAcademicYear();
        $result = ['inherited' => [], 'own' => [], 'others' => [], 'lost' => []];

        /** @var array<string, Teacher> $others */
        $others = [];
        foreach ($this->substitutions->findOpenBySubstitute($year, $substitution->getSubstitute()) as $other) {
            if ($other !== $substitution) {
                $others += array_fill_keys($other->getInherited(), $other->getReplaced());
            }
        }

        $inherited = array_flip($substitution->getInherited());
        $current   = $this->assignmentsOf($substitution->getSubstitute(), $year);
        foreach ($current as $key => $item) {
            $source = match (true) {
                isset($inherited[$key]) => 'inherited',
                isset($others[$key])    => 'others',
                default                 => 'own',
            };
            $result[$source][] = new SubstitutionItem(
                $item instanceof SpecificProfileAssignment,
                $item instanceof SpecificProfileAssignment ? self::profileLabel($item->getSpecificProfile(), $item->getListItem()) : self::pathOf($item),
                $source === 'others' ? $others[$key] : null,
            );
        }
        $result['lost'] = $this->describeLost(array_diff_key($substitution->getLost(), $current), $year->getEducationalCentre());

        return $result;
    }

    /**
     * Only the key of what was lost is known: the profile and the list item have to be looked up (if deleted since, it is left out).
     *
     * @param array<string, string> $lost the day, by key
     *
     * @return list<SubstitutionItem>
     */
    private function describeLost(array $lost, EducationalCentre $centre): array
    {
        if ($lost === []) {
            return [];
        }

        $items = [];
        foreach ($this->listItems->findAllByCentre($centre) as $item) {
            $items[$item->getId()->toRfc4122()] = $item;
        }
        $profiles = [];
        foreach ($this->profiles->findByCentre($centre) as $profile) {
            $profiles[$profile->getId()->toRfc4122()] = $profile;
        }

        $result = [];
        foreach ($lost as $key => $day) {
            $ids   = explode(':', substr($key, \strlen(self::kindOf($key))));
            $label = null;
            if (self::kindOf($key) === self::LIST_ITEM) {
                $label = isset($items[$ids[0]]) ? self::pathOf($items[$ids[0]]) : null;
            } elseif (isset($profiles[$ids[0]]) && (($ids[1] ?? '-') === '-' || isset($items[$ids[1]]))) {
                $label = self::profileLabel($profiles[$ids[0]], $items[$ids[1] ?? '-'] ?? null);
            }
            if ($label !== null) {
                $result[] = new SubstitutionItem(self::kindOf($key) === self::ASSIGNMENT, $label, lostOn: new \DateTimeImmutable($day));
            }
        }

        return $result;
    }

    private static function profileLabel(SpecificProfile $profile, ?ListItem $item): string
    {
        return $profile->getName() . ($item !== null ? ' › ' . $item->getName() : '');
    }

    /** «Materia › 1º ESO › Física»: with its list. */
    private static function pathOf(ListItem $item): string
    {
        $names = [];
        for ($node = $item; $node !== null; $node = $node->getParent()) {
            array_unshift($names, $node->getName());
        }

        return implode(' › ', $names);
    }

    /**
     * Ends every substitution going on in a centre: its active year is about to change.
     *
     * @return int how many there were
     */
    public function endAll(EducationalCentre $centre, ?Teacher $actor = null): int
    {
        $open = $this->substitutions->findOpenByCentre($centre);
        foreach ($open as $substitution) {
            $this->finish($substitution, $actor);
        }

        return \count($open);
    }

    /**
     * Ends the substitution going on for a teacher: what was added to the substitute is taken away.
     *
     * @return array{substitute: Teacher, removed: int}|null what was removed (null: nobody was replacing them)
     */
    public function end(Teacher $replaced, AcademicYear $year, ?Teacher $actor = null): ?array
    {
        $substitution = $this->substitutions->findOpenByReplaced($year, $replaced);

        return $substitution === null ? null : $this->finish($substitution, $actor);
    }

    /**
     * Ends every substitution a teacher is doing (they leave the year). If someone replaces them too, that person takes over directly
     * from whoever they were replacing and keeps what they had already inherited.
     *
     * @return array{replaced: list<Teacher>, heir: Teacher|null} whom they replaced and who replaces those people now (null: nobody)
     */
    public function endAllBy(Teacher $substitute, AcademicYear $year, ?Teacher $actor = null): array
    {
        $ending = $this->substitutions->findOpenBySubstitute($year, $substitute);
        $next   = $ending === [] ? null : $this->substitutions->findOpenByReplaced($year, $substitute);
        if ($next !== null) {
            $this->handOver($ending, $next, $actor);
        } else {
            foreach ($ending as $substitution) {
                $this->finish($substitution, $actor);
            }
        }

        return [
            'replaced' => array_map(static fn (TeacherSubstitution $s): Teacher => $s->getReplaced(), $ending),
            'heir'     => $next?->getSubstitute(),
        ];
    }

    /**
     * Takes a teacher out of a chain: their substitute ($next) takes over, from today, the substitutions they were doing ($ending).
     *
     * $next ends too, unless the teacher had something of their own: then their substitute keeps covering it, and it ends separately.
     *
     * @param list<TeacherSubstitution> $ending
     */
    private function handOver(array $ending, TeacherSubstitution $next, ?Teacher $actor): void
    {
        $year   = $next->getAcademicYear();
        $leaver = $next->getReplaced();
        $heir   = $next->getSubstitute();
        $own    = array_keys($this->assignmentsOf($leaver, $year));

        $handedOver = [];
        foreach ($ending as $substitution) {
            $replaced = $substitution->getReplaced();
            // What the replaced teacher has and the heir got through the leaving teacher, even if they already had it of their own.
            $covered = [...$substitution->getInherited(), ...array_keys($this->assignmentsOf($replaced, $year))];
            $keys    = array_values(array_intersect($next->getInherited(), $covered));

            $direct = new TeacherSubstitution($year, $replaced, $heir, $this->clock->now(), $actor);
            $this->em->persist($direct->addInherited($keys));
            $handedOver = [...$handedOver, ...$keys];

            $this->finish($substitution, $actor, cascade: false);
            $own = array_diff($own, $substitution->getInherited());
        }

        if ($own === []) {
            $next->end($this->clock->now(), $actor);
            $this->withdraw($heir, array_values(array_diff($next->getInherited(), $handedOver)), $next, $year);
            $this->logEnd($next, 0);
        }
    }

    /**
     * @param bool $cascade whether what is taken away is taken from whoever replaces the substitute too
     *
     * @return array{substitute: Teacher, removed: int}
     */
    private function finish(TeacherSubstitution $substitution, ?Teacher $actor, bool $cascade = true): array
    {
        $year       = $substitution->getAcademicYear();
        $substitute = $substitution->getSubstitute();
        // A date before the start cannot be: both are today at the most.
        $substitution->end($this->clock->now(), $actor);

        $removed = $this->withdraw($substitute, $substitution->getInherited(), $substitution, $year, $cascade);
        $this->logEnd($substitution, $removed);

        return ['substitute' => $substitute, 'removed' => $removed];
    }

    private function logEnd(TeacherSubstitution $substitution, int $removed): void
    {
        $this->activityLogger->record('teacher.replacement_ended', [
            'replaced'   => $substitution->getReplaced()->getUsername(),
            'substitute' => $substitution->getSubstitute()->getUsername(),
            'removed'    => $removed,
        ], $substitution->getAcademicYear()->getEducationalCentre());
    }

    /**
     * Takes away from a teacher what they inherited in a substitution, except what another one still going on makes theirs. If someone
     * replaces them too, who inherited it in turn, it is taken from them as well (with $cascade).
     *
     * @param list<string> $keys
     *
     * @return int what was removed
     */
    private function withdraw(Teacher $teacher, array $keys, TeacherSubstitution $ended, AcademicYear $year, bool $cascade = true): int
    {
        foreach ($this->substitutions->findOpenBySubstitute($year, $teacher) as $other) {
            if ($other === $ended) {
                continue;
            }
            // Also what the other one already records, even if its replaced teacher has lost it: it is taken away when that one ends.
            $stillNeeded = array_values(array_intersect($keys, [
                ...$other->getInherited(),
                ...array_keys($this->assignmentsOf($other->getReplaced(), $year)),
            ]));
            $other->addInherited($stillNeeded);
            $keys = array_values(array_diff($keys, $stillNeeded));
        }

        $removed = 0;
        foreach (array_intersect_key($this->assignmentsOf($teacher, $year), array_flip($keys)) as $item) {
            $this->remove($teacher, $item);
            ++$removed;
        }

        $next = $cascade ? $this->substitutions->findOpenByReplaced($year, $teacher) : null;
        if ($next !== null) {
            $passedOn = array_values(array_intersect($keys, $next->getInherited()));
            $this->withdraw($next->getSubstitute(), $passedOn, $next, $year);
            // No longer theirs through this substitution: if they are given it later on their own account, ending it must not take it.
            $next->markLost($passedOn, $this->clock->now());
        }

        return $removed;
    }

    /**
     * What a teacher has in the centre of the year that a substitute inherits, by key.
     *
     * @return array<string, SpecificProfileAssignment|ListItem>
     */
    private function assignmentsOf(Teacher $teacher, AcademicYear $year): array
    {
        $centre = $year->getEducationalCentre();
        $result = [];
        foreach ($this->assignments->findByTeacherInCentre($teacher, $centre) as $assignment) {
            $result[self::keyOf($assignment)] = $assignment;
        }
        foreach ($this->listItems->findWithTeacherInCentre($teacher, $centre) as $item) {
            $result[self::keyOf($item)] = $item;
        }

        return $result;
    }

    /** The key under which a substitution records that the substitute was given this. */
    public static function keyOf(SpecificProfileAssignment|ListItem $item): string
    {
        return $item instanceof ListItem
            ? self::LIST_ITEM . $item->getId()->toRfc4122()
            : self::ASSIGNMENT . $item->getSpecificProfile()->getId()->toRfc4122() . ':' . ($item->getListItem()?->getId()->toRfc4122() ?? '-');
    }

    private static function kindOf(string $key): string
    {
        return substr($key, 0, (int) strpos($key, ':') + 1);
    }

    /** Whether the teacher already has that very thing (in memory: it may be a new one not saved yet). */
    private function has(Teacher $teacher, SpecificProfileAssignment|ListItem $item): bool
    {
        return $item instanceof ListItem
            ? $item->hasTeacher($teacher)
            : $item->getSpecificProfile()->hasAssignment($teacher, $item->getListItem());
    }

    private function add(Teacher $teacher, SpecificProfileAssignment|ListItem $item): void
    {
        if ($item instanceof ListItem) {
            $item->addTeacher($teacher);
        } else {
            $item->getSpecificProfile()->addAssignment($teacher, $item->getListItem());
        }
    }

    /** @param SpecificProfileAssignment|ListItem $item the teacher's own */
    private function remove(Teacher $teacher, SpecificProfileAssignment|ListItem $item): void
    {
        if ($item instanceof ListItem) {
            $item->removeTeacher($teacher);
        } else {
            $item->getSpecificProfile()->removeAssignment($item);
        }
    }

    /**
     * Moves what $from answers for to $to: it has a single holder, so it is not copied.
     *
     * @return int how many things were handed over
     */
    private function handOverResponsibilities(Teacher $from, Teacher $to, AcademicYear $year): int
    {
        $held  = $this->teachers->findOpenResponsibilities($year, $from);
        $moved = 0;

        foreach ($held['indicators'] as $indicator) {
            $indicator->assignTo($to, null);
            ++$moved;
        }
        foreach ($held['actions'] as $action) {
            $action->assignTo($to, null);
            ++$moved;
        }
        foreach ($held['findings'] as $finding) {
            $finding->setAnalysisResponsible($to);
            ++$moved;
        }
        foreach ($held['audits'] as $audit) {
            $lead = $audit->getLeadAuditor();
            if ($lead !== null && $lead->getId()->equals($from->getId())) {
                $audit->setLeadAuditor($to);
            }
            // The team without the replaced teacher, and with the substitute once (not twice, not as lead and as member).
            $team = array_filter($audit->getAuditors()->toArray(), static fn (Teacher $t): bool => !$t->getId()->equals($from->getId()) && !$t->getId()->equals($to->getId()));
            if ($audit->getLeadAuditor() === null || !$audit->getLeadAuditor()->getId()->equals($to->getId())) {
                $team[] = $to;
            }
            $audit->setAuditors(array_values($team));
            ++$moved;
        }

        return $moved;
    }
}
