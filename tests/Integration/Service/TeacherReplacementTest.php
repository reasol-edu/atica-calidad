<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\AcademicYear;
use App\Entity\Audit;
use App\Entity\AuditProgram;
use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\ImprovementAction;
use App\Entity\ImprovementActionType;
use App\Entity\Indicator;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Entity\TeacherSubstitution;
use App\Repository\TeacherSubstitutionRepository;
use App\Service\TeacherReplacement;
use App\Service\TeacherReplacementException;
use App\Tests\Integration\RepositoryTestCase;

/**
 * A teacher takes over from another: profile assignments and list items are copied (and taken away again when it ends), the open
 * responsibilities are handed over, and centre-wide roles are never inherited.
 */
final class TeacherReplacementTest extends RepositoryTestCase
{
    private EducationalCentre $centre;
    private AcademicYear $year;
    private Teacher $ana;
    private Teacher $ben;
    private Teacher $carla;
    private SpecificProfile $head;
    private SpecificProfile $coordinator;
    private ListItem $physics;
    private ListItem $maths;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now    = new \DateTimeImmutable('2026-12-25');
        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year   = (new AcademicYear())->setName('2026-2027')->setEducationalCentre($this->centre);
        $this->centre->setActiveAcademicYear($this->year);
        foreach (['ana', 'ben', 'carla'] as $name) {
            $teacher = (new Teacher(new PersonName(ucfirst($name), 'Apellido')))->setUsername($name);
            $this->{$name} = $teacher;
            $this->year->addTeacher($teacher);
        }

        $this->head        = (new SpecificProfile())->setName('Jefatura')->setEducationalCentre($this->centre)->setPosition(0);
        $this->coordinator = (new SpecificProfile())->setName('Coordinación')->setEducationalCentre($this->centre)->setPosition(1);
        $this->physics     = (new ListItem())->setEducationalCentre($this->centre)->setName('Física');
        $this->maths       = (new ListItem())->setEducationalCentre($this->centre)->setName('Matemáticas');

        // Ana: the head profile, the coordinator profile for physics only, and she teaches physics and maths. She is also the centre's
        // quality manager (a centre-wide role).
        $this->head->addAssignment($this->ana);
        $this->coordinator->addAssignment($this->ana, $this->physics);
        $this->physics->addTeacher($this->ana);
        $this->maths->addTeacher($this->ana);
        $this->centre->addQualityManager($this->ana);

        $this->persist($this->centre, $this->year, $this->ana, $this->ben, $this->carla, $this->head, $this->coordinator, $this->physics, $this->maths);
    }

    private function service(): TeacherReplacement
    {
        /** @var TeacherReplacement $service */
        $service = self::getContainer()->get(TeacherReplacement::class);

        return $service;
    }

    /** The service in a clean state, as in a new request: what a later flush wrote is read back from the database. */
    private function reload(): void
    {
        $this->em->flush();
        $this->em->clear();
        $this->centre      = $this->find(EducationalCentre::class, $this->centre);
        $this->year        = $this->find(AcademicYear::class, $this->year);
        $this->ana         = $this->find(Teacher::class, $this->ana);
        $this->ben         = $this->find(Teacher::class, $this->ben);
        $this->carla       = $this->find(Teacher::class, $this->carla);
        $this->head        = $this->find(SpecificProfile::class, $this->head);
        $this->coordinator = $this->find(SpecificProfile::class, $this->coordinator);
        $this->physics     = $this->find(ListItem::class, $this->physics);
        $this->maths       = $this->find(ListItem::class, $this->maths);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function find(string $class, object $entity): object
    {
        /** @var object{getId(): \Symfony\Component\Uid\Uuid} $entity */
        $found = $this->em->find($class, $entity->getId());
        self::assertNotNull($found);

        return $found;
    }

    /** @return list<string> */
    private function profilesOf(Teacher $teacher): array
    {
        $names = [];
        foreach ([$this->head, $this->coordinator] as $profile) {
            foreach ($profile->getAssignments() as $assignment) {
                if ($assignment->getTeacher() === $teacher) {
                    $names[] = $profile->getName() . ($assignment->getListItem() !== null ? '/' . $assignment->getListItem()->getName() : '');
                }
            }
        }
        sort($names);

        return $names;
    }

    public function testTheSubstituteGetsACopyOfTheProfilesAndTheListItems(): void
    {
        $copied = $this->service()->start($this->ana, $this->ben, $this->year, $this->carla);
        $this->reload();

        self::assertSame([2, 2, 0], [$copied['assignments'], $copied['lists'], $copied['responsibilities']]);
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ben));
        self::assertTrue($this->physics->hasTeacher($this->ben));
        self::assertTrue($this->maths->hasTeacher($this->ben));
        // A copy: the replaced teacher keeps hers.
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ana));
        self::assertTrue($this->physics->hasTeacher($this->ana));
    }

    public function testCentreWideRolesAreNotInherited(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();

        self::assertTrue($this->centre->getQualityManagers()->contains($this->ana));
        self::assertFalse($this->centre->getQualityManagers()->contains($this->ben));
    }

    public function testWhatTheSubstituteAlreadyHadIsNotCountedNorRemovedWhenItEnds(): void
    {
        $this->maths->addTeacher($this->ben);
        $this->persist($this->maths);

        $copied = $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        self::assertSame(1, $copied['lists'], 'maths was already his');

        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertTrue($this->maths->hasTeacher($this->ben), 'his own association stays');
        self::assertFalse($this->physics->hasTeacher($this->ben), 'what was copied goes away');
        self::assertSame([], $this->profilesOf($this->ben));
    }

    public function testAdoptingMakesWhatTheyHadInCommonPartOfTheSubstitution(): void
    {
        $this->maths->addTeacher($this->ben);
        $this->persist($this->maths);

        $this->service()->start($this->ana, $this->ben, $this->year, null, null, true);
        $this->reload();
        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertFalse($this->maths->hasTeacher($this->ben), 'it was adopted: it goes too');
        self::assertTrue($this->maths->hasTeacher($this->ana));
    }

    public function testEndingTakesAwayExactlyWhatWasAddedAndReportsIt(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();

        $ended = $this->service()->end($this->ana, $this->year, $this->carla);
        $this->reload();

        self::assertNotNull($ended);
        self::assertSame($this->ben->getId()->toRfc4122(), $ended['substitute']->getId()->toRfc4122());
        self::assertSame(4, $ended['removed']);
        self::assertSame([], $this->profilesOf($this->ben));
        self::assertFalse($this->physics->hasTeacher($this->ben));
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ana));

        $substitution = $this->em->getRepository(TeacherSubstitution::class)->findOneBy([]);
        self::assertNotNull($substitution);
        self::assertFalse($substitution->isOpen());
        self::assertSame($this->carla->getId()->toRfc4122(), $substitution->getEndedBy()?->getId()->toRfc4122());
        self::assertNull($this->service()->end($this->ana, $this->year), 'nobody replaces her any more');
    }

    public function testStartingAgainCompletesWhatIsMissing(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $this->coordinator->addAssignment($this->ana, $this->maths);
        $this->persist($this->coordinator);

        $copied = $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();

        self::assertSame(1, $copied['assignments']);
        self::assertSame(1, $this->em->getRepository(TeacherSubstitution::class)->count([]), 'the same substitution, not a second one');
        self::assertContains('Coordinación/Matemáticas', $this->profilesOf($this->ben));
    }

    public function testOpenResponsibilitiesAreHandedOverNotCopied(): void
    {
        $indicator = (new Indicator($this->centre, 'Satisfacción', $this->now))->assignTo($this->ana, null);
        $retired   = (new Indicator($this->centre, 'Antiguo', $this->now))->assignTo($this->ana, null);
        $retired->setActive(false);
        $open = (new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Abierta', $this->carla, $this->now))->assignTo($this->ana, null);
        $done = (new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Hecha', $this->carla, $this->now))->assignTo($this->ana, null);
        $done->complete($this->carla, $this->now, null);
        $finding = new Finding($this->centre, 'Ficha', 'Descripción', $this->carla, $this->now);
        $finding->setAnalysisResponsible($this->ana);

        $program = new AuditProgram($this->centre, $this->year);
        $asLead  = new Audit($program, 'AI-1', 'Como jefa', $this->now, $this->now);
        $asLead->setLeadAuditor($this->ana);
        $asMember = new Audit($program, 'AI-2', 'Como miembro', $this->now, $this->now);
        $asMember->setLeadAuditor($this->carla)->setAuditors([$this->ana]);
        $this->persist($indicator, $retired, $open, $done, $finding, $program, $asLead, $asMember);

        $copied = $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->em->refresh($indicator);

        self::assertSame(5, $copied['responsibilities'], 'indicator, action, analysis and the two audits; not the retired indicator nor the done action');
        self::assertSame($this->ben, $indicator->getResponsibleTeacher());
        self::assertSame($this->ana, $retired->getResponsibleTeacher());
        self::assertSame($this->ben, $open->getResponsibleTeacher());
        self::assertSame($this->ana, $done->getResponsibleTeacher());
        self::assertSame($this->ben, $finding->getAnalysisResponsible());
        self::assertSame($this->ben, $asLead->getLeadAuditor());
        self::assertSame($this->carla, $asMember->getLeadAuditor());
        self::assertSame([$this->ben], $asMember->getAuditors()->toArray(), 'she leaves the team and he joins once');

        // Without deciding anything, ending does not give them back.
        $this->service()->end($this->ana, $this->year);
        $this->em->flush();
        self::assertSame($this->ben, $indicator->getResponsibleTeacher());
    }

    public function testTheSubstituteAlreadyInTheAuditTeamIsNotAddedTwice(): void
    {
        $program = new AuditProgram($this->centre, $this->year);
        $audit   = new Audit($program, 'AI-1', 'Auditoría', $this->now, $this->now);
        $audit->setLeadAuditor($this->carla)->setAuditors([$this->ana, $this->ben]);
        $this->persist($program, $audit);

        $this->service()->start($this->ana, $this->ben, $this->year);

        self::assertSame([$this->ben], $audit->getAuditors()->toArray());
    }

    public function testItRefusesWhatCannotBe(): void
    {
        $expect = function (string $key, callable $do): void {
            try {
                $do();
                self::fail('Expected ' . $key);
            } catch (TeacherReplacementException $e) {
                self::assertSame($key, $e->getMessage());
            }
        };

        $expect(TeacherReplacementException::SAME_TEACHER, fn () => $this->service()->start($this->ana, $this->ana, $this->year));
        $expect(TeacherReplacementException::FUTURE_START, fn () => $this->service()->start($this->ana, $this->ben, $this->year, null, new \DateTimeImmutable('+2 days')));

        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $expect(TeacherReplacementException::ALREADY_REPLACED, fn () => $this->service()->start($this->ana, $this->carla, $this->year));
        // Ana has Ben replacing her: she cannot replace anybody.
        $expect(TeacherReplacementException::SUBSTITUTE_IS_REPLACED, fn () => $this->service()->start($this->carla, $this->ana, $this->year));
    }

    public function testWhoReplacesTwoPeopleKeepsWhatTheOtherSubstitutionStillNeeds(): void
    {
        // Carla also has the head profile: Ben replaces both Ana and Carla.
        $this->head->addAssignment($this->carla);
        $this->persist($this->head);
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->service()->start($this->carla, $this->ben, $this->year);
        $this->reload();

        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertContains('Jefatura', $this->profilesOf($this->ben), 'Carla\'s substitution still needs the head profile');
        self::assertNotContains('Coordinación/Física', $this->profilesOf($this->ben));
    }

    public function testEndingOneKeepsWhatTheOtherRecordsEvenIfItsReplacedTeacherLostIt(): void
    {
        $this->physics->addTeacher($this->carla);
        $this->em->flush();
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->service()->start($this->carla, $this->ben, $this->year, adopt: true);
        $this->em->flush();
        $this->physics->removeTeacher($this->carla);
        $this->em->flush();

        $this->service()->end($this->ana, $this->year);
        $this->reload();
        self::assertTrue($this->physics->hasTeacher($this->ben));

        $this->service()->end($this->carla, $this->year);
        $this->reload();
        self::assertFalse($this->physics->hasTeacher($this->ben), 'it goes with the one that records it');
    }

    public function testEndingAllUndoesTheWholeChain(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $this->service()->start($this->ben, $this->carla, $this->year);
        $this->reload();

        self::assertSame(2, $this->service()->endAll($this->centre));
        $this->reload();

        self::assertSame([], $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]));
        self::assertSame([], $this->profilesOf($this->ben));
        self::assertSame([], $this->profilesOf($this->carla));
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ana));
        self::assertSame(0, $this->service()->endAll($this->centre));
    }

    public function testTheBreakdownTellsWhatComesFromEachSubstitution(): void
    {
        $this->maths->addTeacher($this->carla);
        $this->maths->removeTeacher($this->ana);
        $this->em->flush();
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->service()->start($this->carla, $this->ben, $this->year);
        $this->em->flush();
        foreach ($this->coordinator->getAssignments() as $assignment) {
            if ($assignment->getTeacher() === $this->ben) {
                $this->coordinator->removeAssignment($assignment);
            }
        }
        $this->reload();

        $breakdown = $this->service()->breakdown($this->ana, $this->year);

        $labels = static fn (array $items): array => array_column($items, 'label');
        self::assertEqualsCanonicalizing(['Jefatura', 'Física'], $labels($breakdown['inherited']));
        self::assertSame([], $breakdown['own']);
        self::assertSame(['Matemáticas'], $labels($breakdown['others']));
        self::assertSame($this->carla, $breakdown['others'][0]->from);
        self::assertSame(['Coordinación › Física'], $labels($breakdown['lost']));
    }

    public function testWhatIsGivenAgainAfterACascadeIsTheirOwn(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $this->service()->start($this->ben, $this->carla, $this->year);
        $this->reload();

        // Ana is back: Ben and, through him, Carla lose the head profile. Then Carla is appointed on her own account.
        $this->service()->end($this->ana, $this->year);
        $this->reload();
        self::assertSame([], $this->profilesOf($this->carla));
        $this->head->addAssignment($this->carla);
        $this->em->flush();

        $this->service()->end($this->ben, $this->year);
        $this->reload();
        self::assertSame(['Jefatura'], $this->profilesOf($this->carla));
    }

    public function testWhatIsTakenAwayByHandIsNotGivenBackAndIfGivenAgainItGoesAtTheEnd(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $this->physics->removeTeacher($this->ben);
        $this->maths->removeTeacher($this->ben);
        $this->reload();

        self::assertSame([0, 2], array_values(array_intersect_key($this->service()->start($this->ana, $this->ben, $this->year), ['lists' => 1, 'withheld' => 1])));
        $this->physics->addTeacher($this->ben);
        $this->reload();
        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertFalse($this->physics->hasTeacher($this->ben), 'it was given for the substitution, whoever gave it again');
    }

    public function testStartingAgainWithADayCorrectsSinceWhenAndWithoutItKeepsIt(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year, null, new \DateTimeImmutable('2026-01-20'));
        $this->reload();
        self::assertSame('2026-01-20', $this->service()->start($this->ana, $this->ben, $this->year)['since']->format('Y-m-d'));
        $this->reload();
        self::assertSame('2026-01-10', $this->service()->start($this->ana, $this->ben, $this->year, null, new \DateTimeImmutable('2026-01-10'))['since']->format('Y-m-d'));
        $this->reload();
        self::assertSame('2026-01-10', $this->em->getRepository(TeacherSubstitution::class)->findOneBy([])?->getStartsOn()->format('Y-m-d'));
    }

    public function testWhoLeavesPassesTheirSubstitutionOnToTheirOwnSubstitute(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $this->service()->start($this->ben, $this->carla, $this->year);
        $this->reload();
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->carla), 'Carla replaces Ben, who has what Ana had');

        $result = $this->service()->endAllBy($this->ben, $this->year);
        $this->reload();

        self::assertSame([$this->ana->getId()->toRfc4122()], array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $result['replaced']));
        self::assertSame($this->carla->getId()->toRfc4122(), $result['heir']?->getId()->toRfc4122());
        $open = $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]);
        self::assertCount(1, $open, 'only Carla replacing Ana is left');
        self::assertSame($this->ana->getId()->toRfc4122(), $open[0]->getReplaced()->getId()->toRfc4122());
        self::assertSame($this->carla->getId()->toRfc4122(), $open[0]->getSubstitute()->getId()->toRfc4122());
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->carla), 'she keeps what she inherited');
        self::assertSame([], $this->profilesOf($this->ben), 'he leaves with nothing of Ana\'s');
    }

    public function testWhoLeavesWithNobodyReplacingThemEndsWhatTheyWereReplacing(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();

        $result = $this->service()->endAllBy($this->ben, $this->year);
        $this->reload();

        self::assertCount(1, $result['replaced']);
        self::assertNull($result['heir']);
        self::assertSame([], $this->profilesOf($this->ben));
        self::assertSame([], $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]));
    }

    /** Ana < Ben, and Carla replaces Ben. */
    private function chain(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year, null, $this->daysAgo(20));
        $this->reload();
        $this->service()->start($this->ben, $this->carla, $this->year, null, $this->daysAgo(10));
        $this->reload();
    }

    private function daysAgo(int $days): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today -' . $days . ' days');
    }

    /** @return list<string> «holder<substitute» of those going on */
    private function open(): array
    {
        $open = array_map(
            static fn (TeacherSubstitution $s): string => $s->getReplaced()->getUsername() . '<' . $s->getSubstitute()->getUsername(),
            $this->em->getRepository(TeacherSubstitution::class)->findBy(['endedOn' => null]),
        );
        sort($open);

        return $open;
    }

    private function idOf(Teacher $teacher): string
    {
        return $teacher->getId()->toRfc4122();
    }

    public function testAChainIsAStackOnThePostOfTheFirstOne(): void
    {
        $this->chain();

        self::assertSame(['ana<ben', 'ana<carla'], $this->open(), 'Ben had nothing of his own: his is not a post');
        $stacks = self::getContainer()->get(TeacherSubstitutionRepository::class)->findOpenStacks($this->year);
        self::assertSame($this->ben, $stacks->over($this->ana)[0]->getSubstitute());
        self::assertSame($this->carla, $stacks->over($this->ben)[0]->getSubstitute());
        self::assertSame($this->ben, $stacks->below($stacks->by($this->carla)[0]));
        self::assertCount(2, $stacks->above($this->ana));
        self::assertSame(2, $stacks->count());
    }

    public function testWhenTheOneInTheMiddleComesBackOnlyWhoArrivedLaterLeaves(): void
    {
        $this->chain();

        $this->service()->end($this->ben, $this->year);
        $this->reload();

        self::assertSame(['ana<ben'], $this->open());
        self::assertSame([], $this->profilesOf($this->carla));
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ben));
    }

    public function testWhenTheFirstComesBackEveryoneLeaves(): void
    {
        $this->chain();

        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertSame([], $this->open());
        self::assertSame([], $this->profilesOf($this->ben));
        self::assertSame([], $this->profilesOf($this->carla));
        self::assertSame(['Coordinación/Física', 'Jefatura'], $this->profilesOf($this->ana));
    }

    public function testWhatTheMiddleOneHadOfTheirOwnIsAnotherPost(): void
    {
        $chemistry = (new ListItem())->setEducationalCentre($this->centre)->setName('Química');
        $chemistry->addTeacher($this->ben);
        $this->persist($chemistry);
        $this->chain();
        $chemistry = $this->find(ListItem::class, $chemistry);
        self::assertSame(['ana<ben', 'ana<carla', 'ben<carla'], $this->open());

        // Ben leaves the year: Carla goes on in both posts.
        $result = $this->service()->endAllBy($this->ben, $this->year);
        $this->em->flush();
        self::assertSame([$this->ana], $result['replaced']);
        self::assertSame(['ana<carla', 'ben<carla'], $this->open());

        // Each one ends on its own.
        $this->service()->end($this->ana, $this->year);
        $this->em->flush();
        self::assertSame(['ben<carla'], $this->open());
        self::assertSame([], $this->profilesOf($this->carla));
        self::assertTrue($chemistry->hasTeacher($this->carla));
        $this->service()->end($this->ben, $this->year);
        $this->em->flush();
        self::assertFalse($chemistry->hasTeacher($this->carla));
    }

    public function testTheDayOfTheReturnIsRecorded(): void
    {
        $this->chain();
        foreach ([[new \DateTimeImmutable('today +1 day'), TeacherReplacementException::FUTURE_END], [$this->daysAgo(21), TeacherReplacementException::END_BEFORE_START]] as [$day, $error]) {
            try {
                $this->service()->end($this->ana, $this->year, null, $day);
                self::fail('Expected ' . $error);
            } catch (TeacherReplacementException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }

        // Carla arrived when Ana was already back: she never covered her.
        $this->service()->end($this->ana, $this->year, null, $this->daysAgo(15));
        $this->reload();

        foreach ($this->em->getRepository(TeacherSubstitution::class)->findAll() as $substitution) {
            self::assertSame($this->daysAgo(15)->format('Y-m-d'), $substitution->getEndedOn()?->format('Y-m-d'));
        }
    }

    public function testWhatWasGivenMeanwhileCanPassToWhoeverComesBackAndWhatWasLostBeDropped(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        $chemistry = (new ListItem())->setEducationalCentre($this->centre)->setName('Química');
        $biology   = (new ListItem())->setEducationalCentre($this->centre)->setName('Biología');
        $chemistry->addTeacher($this->ben);
        $biology->addTeacher($this->ben);
        $this->maths->removeTeacher($this->ben);
        $this->persist($chemistry, $biology);

        $ending = $this->service()->ending($this->ana, $this->year);
        $given  = [TeacherReplacement::keyOf($chemistry), TeacherReplacement::keyOf($biology)];
        $maths  = TeacherReplacement::keyOf($this->maths);
        self::assertEqualsCanonicalizing($given, array_keys($ending->gained));
        self::assertEqualsCanonicalizing($given, array_keys($ending->proposed));
        self::assertSame([$maths], array_keys($ending->lost));
        self::assertSame([$this->ben], $ending->leaving);

        // What is not offered is not attended to (physics is hers and nobody took it away).
        $result = $this->service()->end($this->ana, $this->year, null, null, [$given[0], 'list:nada'], [$maths, TeacherReplacement::keyOf($this->physics)]);
        $this->em->flush();

        self::assertSame([1, 1, []], [$result['passed'] ?? null, $result['dropped'] ?? null, $result['left'] ?? null]);
        self::assertTrue($chemistry->hasTeacher($this->ana));
        self::assertFalse($chemistry->hasTeacher($this->ben));
        self::assertTrue($biology->hasTeacher($this->ben), 'not marked: he keeps it');
        self::assertFalse($this->maths->hasTeacher($this->ana));
        self::assertTrue($this->physics->hasTeacher($this->ana));
    }

    public function testTheResponsibilitiesHandedOverComeBackThroughTheWholeStack(): void
    {
        $hers  = (new Indicator($this->centre, 'Satisfacción', $this->now))->assignTo($this->ana, null);
        $his   = (new Indicator($this->centre, 'Abandono', $this->now))->assignTo($this->ben, null);
        $audit = new Audit($program = new AuditProgram($this->centre, $this->year), 'AI-1', 'Auditoría', $this->now, $this->now);
        $audit->setLeadAuditor($this->ana);
        $this->persist($hers, $his, $program, $audit);
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->service()->start($this->ben, $this->carla, $this->year);
        $this->em->flush();
        self::assertSame([$this->carla, $this->carla, $this->carla], [$hers->getResponsibleTeacher(), $his->getResponsibleTeacher(), $audit->getLeadAuditor()]);

        // Ana comes back with Carla still covering Ben: only what was Ana's is offered.
        $ending = $this->service()->ending($this->ana, $this->year);
        $keys   = [TeacherReplacement::INDICATOR . $hers->getId()->toRfc4122(), TeacherReplacement::AUDIT . $audit->getId()->toRfc4122()];
        self::assertEqualsCanonicalizing($keys, array_keys($ending->proposed));
        self::assertEqualsCanonicalizing(['Satisfacción', 'AI-1 · Auditoría'], array_column($ending->gained, 'label'));
        self::assertSame([$this->ben], $ending->leavers, 'Carla has another substitution going on');

        $this->service()->end($this->ana, $this->year, null, null, $keys);
        $this->em->flush();
        self::assertSame([$this->ana, $this->carla, $this->ana], [$hers->getResponsibleTeacher(), $his->getResponsibleTeacher(), $audit->getLeadAuditor()]);

        $this->service()->end($this->ben, $this->year, null, null, array_keys($this->service()->ending($this->ben, $this->year)->proposed));
        $this->em->flush();
        self::assertSame($this->ben, $his->getResponsibleTeacher());
    }

    public function testAnAuditBothWereInStaysWithTheSubstitute(): void
    {
        $audit = new Audit($program = new AuditProgram($this->centre, $this->year), 'AI-1', 'Auditoría', $this->now, $this->now);
        $audit->setLeadAuditor($this->ana)->setAuditors([$this->ben]);
        $this->persist($program, $audit);
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();

        self::assertSame([], $this->service()->ending($this->ana, $this->year)->gained);
    }

    public function testTheWholeStackLeavesTheYearButWhoeverStillAnswersForSomethingStays(): void
    {
        $indicator = (new Indicator($this->centre, 'Satisfacción', $this->now))->assignTo($this->ana, null);
        $this->persist($indicator);
        $this->chain();
        $indicator = $this->find(Indicator::class, $indicator);
        $ending    = $this->service()->ending($this->ana, $this->year);
        self::assertSame([$this->ben, $this->carla], $ending->leaving);

        $result = $this->service()->end($this->ana, $this->year, leavers: array_map($this->idOf(...), $ending->leaving));
        $this->em->flush();

        self::assertSame([[$this->ben], [$this->carla]], [$result['left'] ?? null, $result['staying'] ?? null]);
        self::assertSame($this->carla, $indicator->getResponsibleTeacher());
        self::assertFalse($this->year->getTeachers()->contains($this->ben));
        self::assertTrue($this->year->getTeachers()->contains($this->carla));
        self::assertTrue($this->ben->isActive(), 'the account is kept');
    }

    public function testWhoIsNotOfferedOrNotProposedToLeaveTheYear(): void
    {
        $this->maths->addTeacher($this->ben);
        $this->em->flush();
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $ending = $this->service()->ending($this->ana, $this->year);
        self::assertSame([[$this->ben], []], [$ending->leavers, $ending->leaving], 'maths is his');
        self::assertSame([], $this->service()->ending($this->ana, $this->year, $this->ben)->leavers, 'nobody removes themselves');

        $this->centre->addQualityManager($this->ben);
        $this->em->flush();
        self::assertSame([], $this->service()->ending($this->ana, $this->year)->leavers, 'quality manager');
        $this->centre->removeQualityManager($this->ben);

        $this->service()->start($this->carla, $this->ben, $this->year);
        $this->em->flush();
        self::assertSame([], $this->service()->ending($this->ana, $this->year)->leavers, 'he still replaces Carla');
    }

    public function testInAnEarlierSubstitutionItIsNotKnownWhatWasGivenMeanwhile(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->em->flush();
        $this->em->createQuery('UPDATE ' . TeacherSubstitution::class . ' s SET s.own = NULL')->execute();
        $this->reload();
        $chemistry = (new ListItem())->setEducationalCentre($this->centre)->setName('Química');
        $chemistry->addTeacher($this->ben);
        $this->persist($chemistry);

        $ending = $this->service()->ending($this->ana, $this->year);
        self::assertSame([[], [$this->ben], []], [$ending->gained, $ending->leavers, $ending->leaving]);
    }
}
