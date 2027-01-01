<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\AcademicYear;
use App\Entity\Audit;
use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\ImprovementAction;
use App\Entity\Indicator;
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
 * **handed over** (moved to the substitute); they are recorded too, and when the teacher comes back they are offered back.
 * Centre-wide roles (administration, quality manager, internal auditor) are not inherited: they belong to the person, not to the post.
 *
 * If someone replaces the substitute too, the posts are stacked ({@see SubstitutionStacks}): whoever arrives occupies all those of the
 * previous one.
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
    public const string INDICATOR  = 'indicator:';
    public const string ACTION     = 'action:';
    public const string FINDING    = 'finding:';
    public const string AUDIT      = 'audit:';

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

        $stacks = $this->substitutions->findOpenStacks($year);
        /** @var array<string, TeacherSubstitution> $rows by id of the holder of the post */
        $rows = [];
        foreach ($stacks->over($from) as $substitution) {
            if ($substitution->getSubstitute() !== $to) {
                throw new TeacherReplacementException(TeacherReplacementException::ALREADY_REPLACED, $from, $substitution->getSubstitute());
            }
            $rows[$substitution->getReplaced()->getId()->toRfc4122()] = $substitution;
        }
        // Whoever has someone replacing them right now cannot replace anybody (nor could a circle be closed).
        $over = $stacks->over($to)[0] ?? null;
        if ($over !== null) {
            throw new TeacherReplacementException(TeacherReplacementException::SUBSTITUTE_IS_REPLACED, $to, $over->getSubstitute());
        }

        $since = $startsOn ?? (array_values($rows)[0] ?? null)?->getStartsOn() ?? $today;
        if ($startsOn !== null) {
            foreach ($rows as $substitution) {
                $substitution->setStartsOn($startsOn);
            }
        }

        $items            = $this->assignmentsOf($from, $year);
        $responsibilities = $this->responsibilitiesOf($from, $year);
        // Before copying anything.
        $own      = array_keys([...$this->assignmentsOf($to, $year), ...$this->responsibilitiesOf($to, $year)]);
        $copied   = ['assignments' => 0, 'lists' => 0, 'responsibilities' => \count($responsibilities)];
        $withheld = 0;
        foreach ($this->byPost($from, array_keys([...$items, ...$responsibilities]), $stacks) as [$holder, $keys]) {
            $substitution = $rows[$holder->getId()->toRfc4122()] ?? null;
            if ($substitution === null) {
                $substitution = new TeacherSubstitution($year, $holder, $to, $since, $actor)->setOwn($own);
                $this->em->persist($substitution);
            }
            $inherited = [];
            foreach ($keys as $key) {
                if (isset($responsibilities[$key])) {
                    $this->handOver($responsibilities[$key], $from, $to);
                    // An audit whose team both were in is still the substitute's own when the other one comes back.
                    if (!\in_array($key, $own, true)) {
                        $inherited[] = $key;
                    }
                } elseif ($this->has($to, $items[$key])) {
                    if ($adopt) {
                        $inherited[] = $key;
                    }
                } elseif ($substitution->hasInherited($key)) {
                    // They had it and it was taken away in the meantime: it is not given back.
                    ++$withheld;
                } else {
                    $this->add($to, $items[$key]);
                    $inherited[] = $key;
                    ++$copied[$items[$key] instanceof ListItem ? 'lists' : 'assignments'];
                }
            }
            $substitution->addInherited($inherited);
        }

        $this->activityLogger->record('teacher.replacement_started', [
            'replaced'   => $from->getUsername(),
            'substitute' => $to->getUsername(),
            'since'      => $since->format('Y-m-d'),
        ] + $copied, $year->getEducationalCentre());

        return $copied + ['withheld' => $withheld, 'since' => $since];
    }

    /**
     * Shares out what a teacher has among the posts they occupy: that of each holder they replace and their own, which only counts if
     * they have something on their own account (or if they replace nobody). Whoever replaces them occupies them all. What they were given
     * while replacing a single person is also of that post.
     *
     * @param list<string> $keys
     *
     * @return list<array{0: Teacher, 1: list<string>}>
     */
    private function byPost(Teacher $teacher, array $keys, SubstitutionStacks $stacks): array
    {
        $result = [];
        $by     = $stacks->by($teacher);
        foreach ($by as $substitution) {
            $own      = $substitution->getOwn();
            $gained   = \count($by) === 1 && $own !== null ? array_diff($keys, $own) : [];
            $rest     = array_values(array_diff($keys, $substitution->getInherited(), $gained));
            $result[] = [$substitution->getReplaced(), array_values(array_diff($keys, $rest))];
            $keys     = $rest;
        }
        if ($keys !== [] || $result === []) {
            $result[] = [$teacher, $keys];
        }

        return $result;
    }

    /**
     * Corrects since when a teacher is being replaced, without touching what anybody has (also when their substitute is being replaced).
     *
     * @return Teacher|null who replaces them (null: nobody)
     *
     * @throws TeacherReplacementException
     */
    public function changeStart(Teacher $replaced, AcademicYear $year, \DateTimeImmutable $startsOn): ?Teacher
    {
        if ($startsOn > $this->clock->now()->setTime(0, 0)) {
            throw new TeacherReplacementException(TeacherReplacementException::FUTURE_START);
        }

        $substitute = null;
        foreach ($this->substitutions->findOpenStacks($year)->over($replaced) as $substitution) {
            $substitute = $substitution->setStartsOn($startsOn)->getSubstitute();
        }
        if ($substitute !== null) {
            $this->activityLogger->record('teacher.replacement_changed', [
                'replaced'   => $replaced->getUsername(),
                'substitute' => $substitute->getUsername(),
                'since'      => $startsOn->format('Y-m-d'),
            ], $year->getEducationalCentre());
        }

        return $substitute;
    }

    /**
     * The profiles and list items of whoever replaces a teacher now, by where they come from, and what they inherited and no longer have.
     *
     * @return array{inherited: list<SubstitutionItem>, own: list<SubstitutionItem>, others: list<SubstitutionItem>, lost: list<SubstitutionItem>}
     */
    public function breakdown(Teacher $replaced, AcademicYear $year): array
    {
        $result = ['inherited' => [], 'own' => [], 'others' => [], 'lost' => []];
        $stacks = $this->substitutions->findOpenStacks($year);
        $over   = $stacks->over($replaced);
        if ($over === []) {
            return $result;
        }

        $substitute = $over[0]->getSubstitute();
        $inherited  = [];
        /** @var array<string, Teacher> $others */
        $others = [];
        foreach ($stacks->by($substitute) as $substitution) {
            if (\in_array($substitution, $over, true)) {
                $inherited += array_fill_keys($substitution->getInherited(), true);
            } else {
                $others += array_fill_keys($substitution->getInherited(), $stacks->below($substitution));
            }
        }

        $current = $this->assignmentsOf($substitute, $year);
        foreach ($current as $key => $item) {
            $source = match (true) {
                isset($inherited[$key]) => 'inherited',
                isset($others[$key])    => 'others',
                default                 => 'own',
            };
            $result[$source][] = self::describe($key, $item, $source === 'others' ? $others[$key] : null);
        }
        $result['lost'] = $this->describeLost(array_keys(array_diff_key($inherited, $current)), $year->getEducationalCentre());

        return $result;
    }

    /**
     * Only the key of what was lost is known: the profile and the list item have to be looked up (if deleted since, it is left out).
     *
     * @param list<string> $lost
     *
     * @return list<SubstitutionItem>
     */
    private function describeLost(array $lost, EducationalCentre $centre): array
    {
        $lost = array_filter($lost, static fn (string $key): bool => \in_array(self::kindOf($key), [self::ASSIGNMENT, self::LIST_ITEM], true));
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
        foreach ($lost as $key) {
            $ids   = explode(':', substr($key, \strlen(self::kindOf($key))));
            $label = null;
            if (self::kindOf($key) === self::LIST_ITEM) {
                $label = isset($items[$ids[0]]) ? self::pathOf($items[$ids[0]]) : null;
            } elseif (isset($profiles[$ids[0]]) && (($ids[1] ?? '-') === '-' || isset($items[$ids[1]]))) {
                $label = self::profileLabel($profiles[$ids[0]], $items[$ids[1] ?? '-'] ?? null);
            }
            if ($label !== null) {
                $result[] = new SubstitutionItem($key, rtrim(self::kindOf($key), ':'), $label);
            }
        }

        return $result;
    }

    private static function describe(string $key, SpecificProfileAssignment|ListItem|Indicator|ImprovementAction|Finding|Audit $item, ?Teacher $from = null): SubstitutionItem
    {
        $withCode = static fn (?string $code, string $text): string => $code !== null && $code !== '' ? $code . ' · ' . $text : $text;

        return new SubstitutionItem($key, rtrim(self::kindOf($key), ':'), match (true) {
            $item instanceof SpecificProfileAssignment => self::profileLabel($item->getSpecificProfile(), $item->getListItem()),
            $item instanceof ListItem                  => self::pathOf($item),
            $item instanceof Indicator                 => $item->getName(),
            $item instanceof ImprovementAction         => $withCode($item->getCode(), $item->getDescription()),
            default                                    => $withCode($item->getCode(), $item->getTitle()),
        }, $from);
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

    /** What there is to decide if a teacher comes back ({@see end()}). $actor is whoever is doing it, who does not remove themselves. */
    public function ending(Teacher $replaced, AcademicYear $year, ?Teacher $actor = null): SubstitutionEnding
    {
        $stacks = $this->substitutions->findOpenStacks($year);
        $gained = $proposed = $lost = $leavers = $leaving = [];
        $theirs = $this->assignmentsOf($replaced, $year);
        $ending = [];
        foreach ($stacks->above($replaced) as $substitution) {
            $ending[$substitution->getSubstitute()->getId()->toRfc4122()][] = $substitution;
        }
        foreach ($ending as $rows) {
            $teacher          = $rows[0]->getSubstitute();
            $current          = $this->assignmentsOf($teacher, $year);
            $responsibilities = $this->responsibilitiesOf($teacher, $year);
            $by               = $stacks->by($teacher);
            $handedOver       = array_intersect_key($responsibilities, self::inheritedIn($rows));
            $rest             = array_diff_key([...$current, ...$responsibilities], self::inheritedIn($by));
            $own              = $rows[0]->getOwn();
            // Null: it is from before it was recorded, and it is not known what was given to them in the meantime.
            $new     = $own === null ? [] : array_diff_key($rest, array_flip($own));
            $nothing = \count($by) === \count($rows) && \count($rest) === \count($new);
            foreach ([...$handedOver, ...$new] as $key => $item) {
                $gained[$key] ??= self::describe($key, $item, $teacher);
                if ($nothing || isset($handedOver[$key])) {
                    $proposed[$key] = true;
                }
            }
            foreach (array_diff_key(array_intersect_key($theirs, self::inheritedIn($rows)), $current) as $key => $item) {
                $lost[$key] ??= self::describe($key, $item, $teacher);
            }
            if (\count($by) === \count($rows) && $teacher !== $actor && $year->getTeachers()->contains($teacher) && !self::hasCentreRole($teacher, $year->getEducationalCentre())) {
                $leavers[] = $teacher;
                if ($nothing) {
                    $leaving[] = $teacher;
                }
            }
        }

        return new SubstitutionEnding($gained, $proposed, $lost, $leavers, $leaving);
    }

    /**
     * @param list<TeacherSubstitution> $substitutions
     *
     * @return array<string, true> the keys of what was given in any of them
     */
    private static function inheritedIn(array $substitutions): array
    {
        $result = [];
        foreach ($substitutions as $substitution) {
            $result += array_fill_keys($substitution->getInherited(), true);
        }

        return $result;
    }

    /** The roles that belong to the person and not to the post: they are neither inherited nor lost with the substitution. */
    private static function hasCentreRole(Teacher $teacher, EducationalCentre $centre): bool
    {
        return $centre->getAdmins()->contains($teacher) || $centre->getQualityManagers()->contains($teacher) || $centre->getInternalAuditors()->contains($teacher);
    }

    /**
     * A teacher comes back: the substitutions of everyone who arrived after them end, and what was added to those people is taken away.
     *
     * Of the decisions, only what {@see ending()} offers is attended to.
     *
     * @param \DateTimeImmutable|null $day     the day they come back (default: today)
     * @param list<string>            $pass    keys of the responsibilities and of what was given during the substitution that go to
     *                                         whoever comes back
     * @param list<string>            $drop    keys of what was taken away from the substitutes that whoever comes back will not have either
     * @param list<string>            $leavers ids (RFC 4122) of the substitutes who leave the year
     *
     * @return array{substitute: Teacher, removed: int, passed: int, dropped: int, left: list<Teacher>, staying: list<Teacher>}|null who was
     *         replacing them, what was taken away from the substitutes and what was decided; `staying`, those who were to leave the year
     *         and do not because they still answer for something (null: nobody was replacing them)
     *
     * @throws TeacherReplacementException
     */
    public function end(
        Teacher $replaced,
        AcademicYear $year,
        ?Teacher $actor = null,
        ?\DateTimeImmutable $day = null,
        array $pass = [],
        array $drop = [],
        array $leavers = [],
    ): ?array {
        $stacks = $this->substitutions->findOpenStacks($year);
        $over   = $stacks->over($replaced)[0] ?? null;
        if ($over === null) {
            return null;
        }
        $today = $this->clock->now()->setTime(0, 0);
        $day ??= $today;
        if ($day > $today) {
            throw new TeacherReplacementException(TeacherReplacementException::FUTURE_END);
        }
        if ($day < $over->getStartsOn()) {
            throw new TeacherReplacementException(TeacherReplacementException::END_BEFORE_START, $replaced, $over->getSubstitute());
        }

        $decisions = $this->ending($replaced, $year, $actor);
        $pass      = array_intersect_key($decisions->gained, array_flip($pass));
        $left      = $staying = [];
        foreach ($decisions->leavers as $teacher) {
            if (\in_array($teacher->getId()->toRfc4122(), $leavers, true)) {
                // Whoever still answers for something stays in the year: otherwise nobody would take care of it.
                if (array_diff_key($this->responsibilitiesOf($teacher, $year), $pass) === []) {
                    $left[] = $teacher;
                } else {
                    $staying[] = $teacher;
                }
            }
        }

        $ending  = $stacks->above($replaced);
        $visited = [];
        foreach ($ending as $substitution) {
            $teacher = $substitution->getSubstitute();
            $current = $this->assignmentsOf($teacher, $year);
            $own     = $substitution->getOwn();
            if ($own !== null) {
                // It counts as inherited: it is taken away from them when it ends.
                $taken = \in_array($teacher, $left, true) ? $decisions->gained : $pass;
                $substitution->addInherited(array_values(array_diff(array_keys(array_intersect_key($current, $taken)), $own)));
            }
            foreach (array_intersect_key($current, $pass) as $item) {
                if (!$this->has($replaced, $item)) {
                    $this->add($replaced, $item);
                }
            }
            if (!\in_array($teacher, $visited, true)) {
                $visited[] = $teacher;
                foreach (array_intersect_key($this->responsibilitiesOf($teacher, $year), $pass) as $responsibility) {
                    $this->handOver($responsibility, $teacher, $replaced);
                }
            }
        }

        $removed = $this->finish($ending, $stacks, $year, $actor, $day);

        $dropped = array_intersect_key($this->assignmentsOf($replaced, $year), $decisions->lost, array_flip($drop));
        foreach ($dropped as $item) {
            $this->remove($replaced, $item);
        }
        foreach ($left as $teacher) {
            $year->removeTeacher($teacher);
        }

        $result = ['passed' => \count($pass), 'dropped' => \count($dropped)];
        $this->activityLogger->record('teacher.returned', [
            'teacher' => $replaced->getUsername(),
            'day'     => $day->format('Y-m-d'),
            'left'    => array_map(static fn (Teacher $t): string => $t->getUsername(), $left),
        ] + $result, $year->getEducationalCentre());

        return ['substitute' => $over->getSubstitute(), 'removed' => $removed] + $result + ['left' => $left, 'staying' => $staying];
    }

    /**
     * Ends every substitution going on in a centre (its active year is about to change) or only those of one of its years (it is about to
     * be deleted).
     *
     * @return int how many there were
     */
    public function endAll(EducationalCentre $centre, ?Teacher $actor = null, ?AcademicYear $only = null): int
    {
        $open = $this->substitutions->findOpenByCentre($centre);
        if ($only !== null) {
            $open = array_values(array_filter($open, static fn (TeacherSubstitution $s): bool => $s->getAcademicYear() === $only));
        }
        if ($open === []) {
            return 0;
        }
        $stacks = SubstitutionStacks::open($open);
        $count  = $stacks->count();
        $this->finish($open, $stacks, $open[0]->getAcademicYear(), $actor);

        return $count;
    }

    /**
     * Ends every substitution a teacher is doing (they leave the year). If someone replaces them too, that person stays in the same posts,
     * now replacing directly whoever they were replacing.
     *
     * @return array{replaced: list<Teacher>, heir: Teacher|null} whom they replaced and who replaces those people now (null: nobody)
     */
    public function endAllBy(Teacher $substitute, AcademicYear $year, ?Teacher $actor = null): array
    {
        $stacks   = $this->substitutions->findOpenStacks($year);
        $ending   = $stacks->by($substitute);
        $replaced = [];
        foreach ($ending as $substitution) {
            $teacher                                   = $stacks->below($substitution);
            $replaced[$teacher->getId()->toRfc4122()] = $teacher;
        }
        $heir = $ending === [] ? null : ($stacks->over($substitute)[0] ?? null)?->getSubstitute();
        $this->finish($ending, $stacks, $year, $actor);

        return ['replaced' => array_values($replaced), 'heir' => $heir];
    }

    /**
     * @param list<TeacherSubstitution> $ending
     * @param SubstitutionStacks        $stacks as they were before ending them
     *
     * @return int what was taken away
     */
    private function finish(array $ending, SubstitutionStacks $stacks, AcademicYear $year, ?Teacher $actor, ?\DateTimeImmutable $day = null): int
    {
        // All of them are closed first: that way none of them counts as a reason for keeping something.
        foreach ($ending as $substitution) {
            $substitution->end($day ?? $this->clock->now(), $actor);
        }

        $total = 0;
        /** @var array<string, array{replaced: string, substitute: string, removed: int}> $log whoever occupied several posts of the same teacher, once */
        $log = [];
        foreach ($ending as $substitution) {
            $removed    = $this->withdraw($substitution, $year);
            $replaced   = $stacks->below($substitution)->getUsername();
            $substitute = $substitution->getSubstitute()->getUsername();
            $total     += $removed;

            $log[$replaced . '|' . $substitute] ??= ['replaced' => $replaced, 'substitute' => $substitute, 'removed' => 0];
            $log[$replaced . '|' . $substitute]['removed'] += $removed;
        }
        foreach ($log as $entry) {
            $this->activityLogger->record('teacher.replacement_ended', $entry, $year->getEducationalCentre());
        }

        return $total;
    }

    /**
     * Takes away from a teacher what they inherited in a substitution already closed, except what another one still going on makes theirs.
     *
     * @return int what was removed
     */
    private function withdraw(TeacherSubstitution $ended, AcademicYear $year): int
    {
        $teacher = $ended->getSubstitute();
        $keys    = $ended->getInherited();
        foreach ($this->substitutions->findOpenStacks($year)->by($teacher) as $other) {
            // Also what the other one already records, even if its replaced teacher has lost it: it is taken away when that one ends.
            $stillNeeded = array_values(array_intersect($keys, [
                ...$other->getInherited(),
                ...array_keys($this->assignmentsOf($other->getReplaced(), $year)),
            ]));
            $other->addInherited($stillNeeded);
            $keys = array_values(array_diff($keys, $stillNeeded));
        }

        $removing = array_intersect_key($this->assignmentsOf($teacher, $year), array_flip($keys));
        foreach ($removing as $item) {
            $this->remove($teacher, $item);
        }

        return \count($removing);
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

    /**
     * What a teacher answers for in the year, by key: it has a single holder, so it is not copied.
     *
     * @return array<string, Indicator|ImprovementAction|Finding|Audit>
     */
    private function responsibilitiesOf(Teacher $teacher, AcademicYear $year): array
    {
        $held   = $this->teachers->findOpenResponsibilities($year, $teacher);
        $result = [];
        foreach ([self::INDICATOR => $held['indicators'], self::ACTION => $held['actions'], self::FINDING => $held['findings'], self::AUDIT => $held['audits']] as $kind => $items) {
            foreach ($items as $item) {
                $result[$kind . $item->getId()->toRfc4122()] = $item;
            }
        }

        return $result;
    }

    /** The prefix of a key. */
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

    /** Moves something $from answers for to $to. */
    private function handOver(Indicator|ImprovementAction|Finding|Audit $item, Teacher $from, Teacher $to): void
    {
        if ($item instanceof Finding) {
            $item->setAnalysisResponsible($to);

            return;
        }
        if (!$item instanceof Audit) {
            $item->assignTo($to, null);

            return;
        }

        $lead = $item->getLeadAuditor();
        if ($lead !== null && $lead->getId()->equals($from->getId())) {
            $item->setLeadAuditor($to);
        }
        // The team without whoever hands it over, and with the other one once (not twice, not as lead and as member).
        $team = array_filter($item->getAuditors()->toArray(), static fn (Teacher $t): bool => !$t->getId()->equals($from->getId()) && !$t->getId()->equals($to->getId()));
        if ($item->getLeadAuditor() === null || !$item->getLeadAuditor()->getId()->equals($to->getId())) {
            $team[] = $to;
        }
        $item->setAuditors(array_values($team));
    }
}
