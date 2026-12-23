<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySubmissionScope;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Service\ActivitySubmissionProgressCalculator;
use App\Tests\Integration\RepositoryTestCase;
use App\Tests\Support\RecordsDeliveries;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class ActivitySubmissionProgressCalculatorTest extends RepositoryTestCase
{
    use ClockSensitiveTrait;
    use RecordsDeliveries;

    private ActivitySubmissionProgressCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2025-10-10 10:00:00');

        /** @var ActivitySubmissionProgressCalculator $calculator */
        $calculator       = self::getContainer()->get(ActivitySubmissionProgressCalculator::class);
        $this->calculator = $calculator;
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName($username, 'Apellido')))->setUsername($username);
    }

    /** "pending", "rejected" or "approved"; $cycleYear null = stamped automatically (this year's). */
    private function submission(Folder $folder, SpecificProfile $profile, string $name, Teacher $uploader, string $state, ?int $cycleYear = null): Document
    {
        $document = (new Document($folder, $name))->setUploadProfile($profile)->setActivityCycleYear($cycleYear);
        $activity = $folder->getActivity();
        if ($activity !== null) {
            $this->deliverFor($document, $activity, null, $uploader, $cycleYear);
        }
        $file     = new DocumentFile(hash('sha256', $name . $state . $uploader->getUsername() . $cycleYear), 'x', 'application/pdf', 'x.pdf', 1);
        $revision = new DocumentRevision($document, 1, $file, $state !== 'approved', $uploader);
        $document->getRevisions()->add($revision);
        if ($state === 'approved') {
            $document->setActiveRevision($revision);
        } elseif ($state === 'rejected') {
            $revision->reject($uploader, null);
        }
        $this->persist($file, $document, $revision);

        return $document;
    }

    /** @return array{EducationalCentre, Folder, Activity, list<SpecificProfile>} a by-profile Oct 1–31 activity with one slot per profile */
    private function byProfileActivity(int $profiles): array
    {
        $centre   = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta');
        $list     = [];
        for ($i = 1; $i <= $profiles; ++$i) {
            $list[] = $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil ' . $i);
            $folder->addUploadProfile($profile);
        }
        $activity = (new Activity())->setCategory($category)->setTitle('Memoria')->setStart(1, 10)->setEnd(31, 10)
            ->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
        $this->persist($centre, $category, $section, $folder, $activity, ...$list);

        return [$centre, $folder, $activity, $list];
    }

    public function testOverdueCountsEachElementAgainstItsOwnDeadline(): void
    {
        self::mockTime('2025-11-05 10:00:00'); // past the activity's own Oct 31, before Química's Dec 31
        [$centre, , $activity] = $this->byProfileActivity(1);
        $root    = (new \App\Entity\ListItem())->setName('Materias')->setEducationalCentre($centre);
        $fisica  = (new \App\Entity\ListItem())->setName('Física')->setEducationalCentre($centre)->setParent($root);
        $quimica = (new \App\Entity\ListItem())->setName('Química')->setEducationalCentre($centre)->setParent($root);
        $activity->setListItem($root)->setDeadlineOverride($quimica, 1, 12, 31, 12);
        $this->persist($root, $fisica, $quimica);

        $progress = $this->calculator->forActivity($activity);

        self::assertNotNull($progress);
        self::assertSame(2, $progress->total);
        self::assertSame(1, $progress->overdue, 'only Física, whose own deadline (Oct 31) has passed, is overdue');
    }

    public function testCountsEachSlotByTheStateOfItsSubmission(): void
    {
        [, $folder, $activity, $profiles] = $this->byProfileActivity(5);
        $teacher = $this->teacher('docente');
        $this->persist($teacher);
        $this->submission($folder, $profiles[0], 'Perfil 1', $teacher, 'approved');
        $this->submission($folder, $profiles[1], 'Perfil 2', $teacher, 'pending');
        $this->submission($folder, $profiles[2], 'Perfil 3', $teacher, 'rejected');
        $this->submission($folder, $profiles[3], 'Perfil 4', $teacher, 'approved', cycleYear: 2024); // last year's: doesn't count
        // Perfil 5: nothing submitted.

        $progress = $this->calculator->forActivity($activity);

        self::assertNotNull($progress);
        self::assertSame(5, $progress->total);
        self::assertSame(3, $progress->delivered);
        self::assertSame(1, $progress->accepted);
        self::assertSame(1, $progress->inReview);
        self::assertSame(1, $progress->rejected);
        self::assertSame(60, $progress->deliveredPercentage());
    }

    /** Individual scope: several teachers submit under the same name — each slot pairs with its own teacher's document. */
    public function testAnIndividualSlotOnlyMatchesItsOwnTeachersSubmission(): void
    {
        [$centre, $folder, $activity, $profiles] = $this->byProfileActivity(1);
        $activity->setSubmissionScope(ActivitySubmissionScope::Individual);
        $ana  = $this->teacher('ana');
        $luis = $this->teacher('luis');
        $this->persist($ana, $luis, new SpecificProfileAssignment($profiles[0], null, $ana), new SpecificProfileAssignment($profiles[0], null, $luis));
        $this->submission($folder, $profiles[0], 'Perfil 1', $ana, 'approved');

        $progress = $this->calculator->forActivity($activity);

        self::assertNotNull($progress);
        self::assertSame(2, $progress->total);
        self::assertSame(1, $progress->delivered, 'Luis has not submitted, even though Ana\'s document carries the same name');
    }

    /**
     * Four activities of a centre, each with its own folder and one by-profile slot; the first is delivered and accepted, the second is
     * waiting for approval.
     *
     * @return list<Activity>
     */
    private function fourActivitiesWithFolders(): array
    {
        $centre   = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $section  = (new DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $teacher  = $this->teacher('docente');
        $this->persist($centre, $category, $section, $profile, $teacher);

        $activities = [];
        for ($i = 1; $i <= 4; ++$i) {
            $folder   = (new Folder())->setDocumentSection($section)->setName('Carpeta ' . $i);
            $folder->addUploadProfile($profile);
            $activity = (new Activity())->setCategory($category)->setTitle('Actividad ' . $i)->setStart(1, 10)->setEnd(31, 10)
                ->setFolder($folder)->setSubmissionScope(ActivitySubmissionScope::ByProfile);
            $this->persist($folder, $activity);
            if ($i <= 2) {
                $this->submission($folder, $profile, 'Perfil', $teacher, $i === 1 ? 'approved' : 'pending');
            }
            $activities[] = $activity;
        }

        return $activities;
    }

    private function documentQueries(): int
    {
        /** @var \Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');

        return \count(array_filter($holder->getData()['default'] ?? [], static fn (array $q): bool => preg_match('/FROM document d\d_/', (string) $q['sql']) === 1));
    }

    private function resetQueryLog(): void
    {
        /** @var \Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
    }

    public function testPreloadingTheActivitiesGivesTheSameProgressWithOneQueryForAllOfThem(): void
    {
        $activities = $this->fourActivitiesWithFolders();
        self::assertCount(4, $activities);

        $this->resetQueryLog();
        $alone = array_map(fn (Activity $a) => $this->calculator->forActivity($a), $activities);
        self::assertSame(4, $this->documentQueries(), 'without the preload every activity asks for its documents');

        $this->resetQueryLog();
        $this->calculator->preload($activities);
        self::assertSame(1, $this->documentQueries(), 'the four activities\' submissions come in one query');

        $this->resetQueryLog();
        $together = array_map(fn (Activity $a) => $this->calculator->forActivity($a), $activities);
        self::assertSame(0, $this->documentQueries(), 'reading them afterwards does not query again');

        self::assertEquals($alone, $together, 'the progress is the same with or without the preload');
        self::assertSame(1, $together[0]?->accepted);
        self::assertSame(1, $together[1]?->inReview);
        self::assertSame(0, $together[2]?->delivered);
    }

    public function testWhatWasPreloadedIsReadOnceAndThenTheDatabaseIsAskedAgain(): void
    {
        $activities = $this->fourActivitiesWithFolders();
        $this->calculator->preload($activities);

        $this->calculator->forActivity($activities[0]);
        $this->resetQueryLog();
        $this->calculator->forActivity($activities[0]);

        self::assertSame(1, $this->documentQueries(), 'a second read (after an action may have changed a delivery) is never served from the preload');
    }

    public function testForgettingDropsThePreload(): void
    {
        $activities = $this->fourActivitiesWithFolders();
        $this->calculator->preload($activities);
        $this->calculator->forget();

        $this->resetQueryLog();
        $this->calculator->forActivity($activities[0]);

        self::assertSame(1, $this->documentQueries());
    }

    public function testTheExpectedCountNeedsNoDocument(): void
    {
        $activities = $this->fourActivitiesWithFolders();

        $this->resetQueryLog();
        $expected = array_map(fn (Activity $a): ?int => $this->calculator->expectedSlots($a), $activities);

        self::assertSame(0, $this->documentQueries());
        self::assertSame(array_map(fn (Activity $a): ?int => $this->calculator->forActivity($a)?->total, $activities), $expected);
        self::assertSame([1, 1, 1, 1], $expected);
    }

    public function testAnActivityWithoutAFolderHasNoProgress(): void
    {
        $centre   = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Categoría');
        $activity = (new Activity())->setCategory($category)->setTitle('Sin carpeta')->setStart(1, 10)->setEnd(31, 10);
        $this->persist($centre, $category, $activity);

        self::assertNull($this->calculator->forActivity($activity));
    }
}
