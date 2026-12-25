<?php

declare(strict_types=1);

namespace App\Tests\Integration\Security\Voter;

use App\Entity\EducationalCentre;
use App\Entity\Finding;
use App\Entity\ImprovementAction;
use App\Entity\ImprovementActionType;
use App\Entity\Indicator;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Security\Voter\QualityVoter;
use App\Tests\Integration\RepositoryTestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Who can analyse, see and work on findings, actions and indicators: each door is tried with someone who belongs to it and with
 * someone who does not, so a rule that opens too much or too little shows.
 */
final class QualityVoterTest extends RepositoryTestCase
{
    private EducationalCentre $centre;
    private Teacher $manager;
    private Teacher $reporter;
    private Teacher $analyst;
    private Teacher $actionOwner;
    private Teacher $holder;
    private Teacher $stranger;
    private SpecificProfile $profile;
    private Finding $finding;
    private ImprovementAction $action;

    protected function setUp(): void
    {
        parent::setUp();
        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        foreach (['manager', 'reporter', 'analyst', 'actionOwner', 'holder', 'stranger'] as $name) {
            $this->{$name} = (new Teacher(new PersonName($name, 'Apellido')))->setUsername($name);
        }
        $this->centre->addQualityManager($this->manager);
        $this->profile = (new SpecificProfile())->setName('Jefatura')->setEducationalCentre($this->centre)->setPosition(0);
        $this->profile->addAssignment($this->holder);

        $now           = new \DateTimeImmutable('2026-12-25');
        $this->finding = new Finding($this->centre, 'Hallazgo', 'Descripción', $this->reporter, $now);
        $this->finding->setAnalysisResponsible($this->analyst);
        $this->action = new ImprovementAction($this->centre, $this->finding, ImprovementActionType::Corrective, 'Acción', $this->manager, $now);
        $this->action->assignTo($this->actionOwner, null);

        $this->persist($this->centre, ...[$this->manager, $this->reporter, $this->analyst, $this->actionOwner, $this->holder, $this->stranger], ...[$this->profile, $this->finding, $this->action]);
    }

    private function can(Teacher $teacher, string $attribute, object $subject): bool
    {
        /** @var QualityVoter $voter */
        $voter = self::getContainer()->get(QualityVoter::class);

        return $voter->vote(new UsernamePasswordToken($teacher, 'main', []), $subject, [$attribute]) === VoterInterface::ACCESS_GRANTED;
    }

    public function testOnlyTheManagerAndTheAnalystAnalyseAFinding(): void
    {
        self::assertTrue($this->can($this->manager, QualityVoter::FINDING_ANALYZE, $this->finding));
        self::assertTrue($this->can($this->analyst, QualityVoter::FINDING_ANALYZE, $this->finding));
        self::assertFalse($this->can($this->stranger, QualityVoter::FINDING_ANALYZE, $this->finding));
        self::assertFalse($this->can($this->reporter, QualityVoter::FINDING_ANALYZE, $this->finding), 'reporting it is not analysing it');
    }

    public function testAFindingIsSeenByThoseWhoReportedAnalyseOrWorkOnIt(): void
    {
        foreach ([$this->manager, $this->reporter, $this->analyst, $this->actionOwner] as $teacher) {
            self::assertTrue($this->can($teacher, QualityVoter::FINDING_VIEW, $this->finding), $teacher->getUsername());
        }
        self::assertFalse($this->can($this->stranger, QualityVoter::FINDING_VIEW, $this->finding));
        self::assertFalse($this->can($this->holder, QualityVoter::FINDING_VIEW, $this->finding), 'a profile nobody gave the action to');
    }

    public function testAnActionIsWorkedByTheManagerAndItsResponsibleAndSeenByWhoSeesItsFinding(): void
    {
        self::assertTrue($this->can($this->manager, QualityVoter::ACTION_WORK, $this->action));
        self::assertTrue($this->can($this->actionOwner, QualityVoter::ACTION_WORK, $this->action));
        self::assertFalse($this->can($this->reporter, QualityVoter::ACTION_WORK, $this->action));
        self::assertFalse($this->can($this->stranger, QualityVoter::ACTION_WORK, $this->action));

        // Seeing the action follows seeing its finding: the reporter and the analyst do, a stranger does not.
        self::assertTrue($this->can($this->reporter, QualityVoter::ACTION_VIEW, $this->action));
        self::assertTrue($this->can($this->analyst, QualityVoter::ACTION_VIEW, $this->action));
        self::assertFalse($this->can($this->stranger, QualityVoter::ACTION_VIEW, $this->action));
    }

    public function testAnActionWithoutFindingIsOnlySeenByWhoWorksOnItOrSeesAll(): void
    {
        $alone = new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Suelta', $this->manager, new \DateTimeImmutable('2026-12-25'));
        $alone->assignTo($this->actionOwner, null);
        $this->persist($alone);

        self::assertTrue($this->can($this->actionOwner, QualityVoter::ACTION_VIEW, $alone));
        self::assertTrue($this->can($this->manager, QualityVoter::ACTION_VIEW, $alone));
        self::assertFalse($this->can($this->reporter, QualityVoter::ACTION_VIEW, $alone));
    }

    public function testWhoHoldsTheResponsibleProfileIsTheResponsible(): void
    {
        $alone = new ImprovementAction($this->centre, null, ImprovementActionType::Improvement, 'Del perfil', $this->manager, new \DateTimeImmutable('2026-12-25'));
        $alone->assignTo(null, $this->profile);
        $indicator = new Indicator($this->centre, 'Indicador', new \DateTimeImmutable('2026-12-25'));
        $indicator->assignTo(null, $this->profile);
        $this->persist($alone, $indicator);

        self::assertTrue($this->can($this->holder, QualityVoter::ACTION_WORK, $alone));
        self::assertFalse($this->can($this->stranger, QualityVoter::ACTION_WORK, $alone));
        self::assertTrue($this->can($this->holder, QualityVoter::INDICATOR_RECORD, $indicator));
        self::assertTrue($this->can($this->holder, QualityVoter::INDICATOR_VIEW, $indicator));
        self::assertFalse($this->can($this->stranger, QualityVoter::INDICATOR_RECORD, $indicator));
        self::assertFalse($this->can($this->stranger, QualityVoter::INDICATOR_VIEW, $indicator));
    }
}
