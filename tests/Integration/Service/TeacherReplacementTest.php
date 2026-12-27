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

        // Ending does not give them back: they have a single holder.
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

        $substitution = $this->em->getRepository(TeacherSubstitution::class)->findOneBy(['replaced' => $this->ana]);
        self::assertNotNull($substitution);
        $breakdown = $this->service()->breakdown($substitution);

        $labels = static fn (array $items): array => array_column($items, 'label');
        self::assertEqualsCanonicalizing(['Jefatura', 'Física'], $labels($breakdown['inherited']));
        self::assertSame([], $breakdown['own']);
        self::assertSame(['Matemáticas'], $labels($breakdown['others']));
        self::assertSame($this->carla, $breakdown['others'][0]->from);
        self::assertSame(['Coordinación › Física'], $labels($breakdown['lost']));
        self::assertNotNull($breakdown['lost'][0]->lostOn);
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

    public function testWhatIsTakenAwayByHandAndGivenAgainIsTheirOwn(): void
    {
        $this->service()->start($this->ana, $this->ben, $this->year);
        $this->reload();
        foreach ($this->head->getAssignments() as $assignment) {
            if ($assignment->getTeacher() === $this->ben) {
                $this->head->removeAssignment($assignment);
            }
        }
        $this->physics->removeTeacher($this->ben);
        $this->reload();
        $this->head->addAssignment($this->ben);
        $this->physics->addTeacher($this->ben);
        $this->reload();

        $this->service()->end($this->ana, $this->year);
        $this->reload();

        self::assertSame(['Jefatura'], $this->profilesOf($this->ben), 'the copy he kept goes, the one he was given stays');
        self::assertTrue($this->physics->hasTeacher($this->ben));
        self::assertFalse($this->maths->hasTeacher($this->ben));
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
}
