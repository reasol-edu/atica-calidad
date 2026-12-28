<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component;

use App\Entity\AcademicYear;
use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivityCompletion;
use App\Entity\ActivitySubmissionScope;
use App\Entity\Document;
use App\Entity\DocumentFile;
use App\Entity\DocumentRevision;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Model\ActivityDashboardItem;
use App\Model\ActivityDeadlineOccurrence;
use App\Service\ActivityCompletionChecker;
use App\Service\ActivityComplianceReportBuilder;
use App\Service\ActivityObligationFinder;
use App\Service\ActivityPendingOwnersFinder;
use App\Service\ActivityStatusReportBuilder;
use App\Service\CalendarFeedBuilder;
use App\Service\DayDetailBuilder;
use App\Service\PendingActivityReminderFinder;
use App\Service\ReviewQueueBuilder;
use App\Tests\Integration\ControllerTestCase;
use App\Tests\Support\RecordsDeliveries;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * An individual delivery (each teacher their own) whose elements have dates of their own: each is due on its element's dates, in every
 * place that says or uses them. On 10 November: Óptica (October) is overdue, Ondas (November) open and Mecánica, with the
 * activity's dates (February), still to open.
 */
final class ElementDatesTest extends ControllerTestCase
{
    use ClockSensitiveTrait;
    use InteractsWithLiveComponents;
    use RecordsDeliveries;

    private EducationalCentre $centre;
    private AcademicYear $year;
    private Teacher $teacher;
    private Teacher $manager;
    private SpecificProfile $profile;
    private Folder $folder;
    private Activity $activity;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-10 10:00');

        $this->centre  = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->year    = (new AcademicYear())->setEducationalCentre($this->centre)->setName('2026-2027');
        $this->teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz')->setEmail('a@example.org');
        $this->manager = (new Teacher(new PersonName('Eva', 'Gil')))->setUsername('e.gil');
        $this->profile = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Docente');
        $reviewer      = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Jefatura');
        $section       = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Operación');
        $category      = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Programar');
        $this->folder  = (new Folder())->setDocumentSection($section)->setName('Memorias')->addUploadProfile($this->profile)->addReviewProfile($reviewer);
        $subjects      = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $items         = [];
        foreach (['Mecánica', 'Óptica', 'Ondas'] as $name) {
            $items[$name] = (new ListItem())->setEducationalCentre($this->centre)->setName($name)->setParent($subjects)->addProfileAssociation($this->profile);
        }
        $this->activity = (new Activity())->setCategory($category)->setTitle('Memoria')->setStart(1, 2)->setEnd(28, 2)
            ->setFolder($this->folder)->setListItem($subjects)->setSubmissionScope(ActivitySubmissionScope::Individual);
        $this->activity->setDeadlineOverride($items['Óptica'], 1, 10, 31, 10)->setDeadlineOverride($items['Ondas'], 1, 11, 30, 11);
        $this->persist(
            $this->centre, $this->year, $this->teacher, $this->manager, $this->profile, $reviewer, $section, $category, $this->folder, $subjects, ...array_values($items),
            ...[$this->activity, new SpecificProfileAssignment($this->profile, null, $this->teacher), new SpecificProfileAssignment($reviewer, null, $this->manager)],
        );
        $this->centre->setActiveAcademicYear($this->year);
        $this->year->getTeachers()->add($this->teacher);
        $this->year->getTeachers()->add($this->manager);
        $this->reload();
    }

    /** Everything read again, as another request would. */
    private function reload(): void
    {
        $this->em->flush();
        $this->em->clear();
        self::getContainer()->get('services_resetter')->reset();
        $this->centre   = $this->em->getRepository(EducationalCentre::class)->find($this->centre->getId()) ?? $this->centre;
        $this->year     = $this->em->getRepository(AcademicYear::class)->find($this->year->getId()) ?? $this->year;
        $this->teacher  = $this->em->getRepository(Teacher::class)->find($this->teacher->getId()) ?? $this->teacher;
        $this->manager  = $this->em->getRepository(Teacher::class)->find($this->manager->getId()) ?? $this->manager;
        $this->profile  = $this->em->getRepository(SpecificProfile::class)->find($this->profile->getId()) ?? $this->profile;
        $this->folder   = $this->em->getRepository(Folder::class)->find($this->folder->getId()) ?? $this->folder;
        $this->activity = $this->em->getRepository(Activity::class)->find($this->activity->getId()) ?? $this->activity;
    }

    /** @return list<ActivityDashboardItem> */
    private function obligations(): array
    {
        return self::getContainer()->get(ActivityObligationFinder::class)->forTeacher($this->teacher, $this->centre);
    }

    /**
     * @param list<ActivityDashboardItem> $items
     *
     * @return array<string, string> «status until» by element
     */
    private static function dates(array $items): array
    {
        $dates = [];
        foreach ($items as $item) {
            $dates[(string) $item->ownerLabel] = $item->status->value . ' ' . $item->deadline->format('d/m/Y');
        }
        ksort($dates);

        return $dates;
    }

    private function slotKey(string $element): string
    {
        foreach (self::getContainer()->get(ActivityCompletionChecker::class)->getAllSlots($this->activity) as $slot) {
            if ($slot->displayName === $element) {
                return $slot->key();
            }
        }
        self::fail($element);
    }

    private function deliver(string $element, string $when, bool $pending = false): Document
    {
        $document = (new Document($this->folder, $element))->setUploadProfile($this->profile);
        $file     = new DocumentFile(hash('sha256', $element), 'x', 'application/pdf', 'x.pdf', 1);
        $revision = new DocumentRevision($document, 1, $file, $pending, $this->teacher);
        $document->getRevisions()->add($revision);
        if (!$pending) {
            $document->setActiveRevision($revision);
        }
        (new \ReflectionProperty(Document::class, 'uploadedAt'))->setValue($document, new \DateTimeImmutable($when));
        $this->deliverFor($document, $this->activity, $element, $this->teacher);
        $this->persist($file, $document, $revision);
        $this->reload();

        return $document;
    }

    private function csrfToken(string $id): string
    {
        /** @var \Symfony\Component\HttpFoundation\RequestStack $requestStack */
        $requestStack = self::getContainer()->get('request_stack');
        $request      = $this->client->getRequest();
        $requestStack->push($request);
        try {
            $token = self::getContainer()->get('security.csrf.token_manager')->getToken($id)->getValue();
            $request->getSession()->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }

    private function browser(): string
    {
        $this->loginAs($this->teacher, $this->centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', [
            'centre' => $this->centre, 'initialCategoryId' => $this->activity->getCategory()->getId()->toRfc4122(), 'initialActivityId' => $this->activity->getId()->toRfc4122(),
        ], $this->client);

        $html = (string) $component->render();
        $this->reload();

        return $html;
    }

    public function testEachElementIsAnObligationWithItsDates(): void
    {
        $items = $this->obligations();
        self::assertSame(['Mecánica' => 'upcoming 28/02/2027', 'Ondas' => 'open 30/11/2026', 'Óptica' => 'overdue 31/10/2026'], self::dates($items));
        foreach ($items as $item) {
            // The link lands on the row of that element.
            self::assertSame($item->status->isActionable() ? $this->slotKey((string) $item->ownerLabel) : '', $item->slotKey);
        }
    }

    /** Without dates of their own it is one thing to do, as it always was; and so is a delivery that gathers several elements. */
    public function testOtherwiseItIsASingleOneWithTheDatesOfTheActivity(): void
    {
        $this->activity->setSplitByElement(false);
        $this->reload();
        self::assertSame(['' => 'upcoming 28/02/2027'], self::dates($this->obligations()));

        $this->activity->setSplitByElement(true)->clearListItemDeadlines();
        $this->reload();
        self::assertSame(['' => 'upcoming 28/02/2027'], self::dates($this->obligations()));
    }

    public function testTheRemindersGoByThem(): void
    {
        $reminder = self::getContainer()->get(PendingActivityReminderFinder::class)->forTeacher($this->teacher, $this->centre, 30);
        self::assertSame(['Óptica' => 'overdue 31/10/2026'], self::dates($reminder['overdue']));
        self::assertSame(['Ondas' => 'open 30/11/2026'], self::dates($reminder['dueSoon']));

        // «Recordar a pendientes» and the tracking of the activity.
        $pending = self::getContainer()->get(ActivityPendingOwnersFinder::class)->find($this->activity);
        self::assertCount(1, $pending);
        self::assertSame(['Ondas' => 'open 30/11/2026', 'Óptica' => 'overdue 31/10/2026'], self::dates($pending[0]['items']));
    }

    public function testTheCalendarAndItsFeedShowEachOnItsDates(): void
    {
        $on = function (string $day): array {
            $detail = self::getContainer()->get(DayDetailBuilder::class)->build($this->year, $this->centre, $this->teacher, false, new \DateTimeImmutable($day));

            return array_map(static fn (ActivityDeadlineOccurrence $o): string => $o->ownerLabel . ' ' . $o->startDate->format('d/m') . '-' . $o->endDate->format('d/m'), $detail->activityDeadlines);
        };
        self::assertSame(['Óptica 01/10-31/10'], $on('2026-10-20'));
        self::assertSame(['Ondas 01/11-30/11'], $on('2026-11-20'));
        self::assertSame(['Mecánica 01/02-28/02'], $on('2027-02-10'));

        $feed = self::getContainer()->get(CalendarFeedBuilder::class)->build($this->teacher, $this->centre);
        self::assertStringContainsString('Ondas', $feed);
        self::assertStringContainsString('20261130', $feed);

        $this->loginAs($this->teacher, $this->centre);
        $month = (string) $this->createLiveComponent('CalendarComponent', ['year' => 2026, 'month' => 11], $this->client)->render();
        self::assertStringContainsString('Ondas', $month);
        self::assertStringNotContainsString('Mecánica', $month);
    }

    public function testTheReviewQueueAndTheReportsGoByThem(): void
    {
        $this->deliver('Óptica', '2026-10-20 10:00');
        $this->deliver('Ondas', '2026-12-05 10:00', true);

        $queue = self::getContainer()->get(ReviewQueueBuilder::class)->build($this->manager, $this->centre);
        self::assertSame(['30/11/2026'], array_map(static fn ($i): ?string => $i->deadline?->format('d/m/Y'), $queue));

        // Óptica was on time and Ondas was not, though both came before the activity's own end.
        $row = self::getContainer()->get(ActivityComplianceReportBuilder::class)->build($this->centre, 2026)[0];
        self::assertSame([3, 2, 1, 1], [$row->current->expected, $row->current->delivered, $row->current->done, $row->current->onTime]);
    }

    public function testOnlyWhatIsPastItsOwnDatesIsOverdueInTheStatusReport(): void
    {
        $row = self::getContainer()->get(ActivityStatusReportBuilder::class)->build($this->centre)[0];
        self::assertSame([3, 1], [$row->expected, $row->overdue]);
    }

    /** With the dates enforced: the activity's own have not come, but the element's have. */
    public function testItIsDeliveredInItsOwnDates(): void
    {
        $this->activity->setStartDateEnforced(true)->setEndDateEnforced(true);
        $this->reload();
        $html = $this->browser();
        self::assertStringContainsString('Plazo: del 01/11 al 30/11', $html);
        self::assertStringContainsString('data-activity-submissions-target="submit"', $html, 'the button that sends them');

        $id    = $this->activity->getId()->toRfc4122();
        $files = $items = [];
        foreach (['Mecánica', 'Óptica', 'Ondas'] as $i => $name) {
            $path = (string) tempnam(sys_get_temp_dir(), 'dates');
            file_put_contents($path, $name);
            $files[$i] = new UploadedFile($path, 'x.txt', 'text/plain', null, true);
            $items[$i] = ['slotKey' => $this->slotKey($name)];
        }
        $this->client->request('POST', "/actividades/{$id}/entregas/subir", ['_token' => $this->csrfToken('activity_submission_upload_' . $id), 'items' => $items], ['files' => $files]);
        $this->reload();
        self::assertSame(['Ondas'], array_map(static fn (Document $d): string => $d->getName(), $this->em->getRepository(Document::class)->findAll()));
    }

    public function testEachElementIsMarkedAsDoneOnItsOwn(): void
    {
        $this->activity->setAutoComplete(false);
        $this->reload();
        $html = $this->browser();
        self::assertSame(3, substr_count($html, 'data-live-action-param="askMarkCompleted"'));

        $leaf = static fn (array $items, string $name): string => array_find($items, static fn (ActivityDashboardItem $i): bool => $i->ownerLabel === $name)->leafId ?? '';
        $args = ['activityId' => $this->activity->getId()->toRfc4122(), 'leafId' => $leaf($this->obligations(), 'Ondas')];
        $this->loginAs($this->teacher, $this->centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $this->centre], $this->client);
        $component->call('markCompleted', $args);
        $this->reload();
        self::assertSame(['Mecánica' => 'upcoming 28/02/2027', 'Ondas' => 'completed 30/11/2026', 'Óptica' => 'overdue 31/10/2026'], self::dates($this->obligations()));

        $this->loginAs($this->teacher, $this->centre);
        $component = $this->createLiveComponent('ActivityBrowserComponent', ['centre' => $this->centre], $this->client);
        $component->call('unmarkCompleted', $args);
        $this->reload();
        self::assertSame('open 30/11/2026', self::dates($this->obligations())['Ondas']);
    }

    /** What was marked before the elements had dates — or when they stop having them — is still done. */
    public function testWhatWasDoneStaysDone(): void
    {
        $this->activity->setAutoComplete(false);
        $this->persist(new ActivityCompletion($this->activity, $this->teacher, null, null, $this->teacher, 2026));
        $this->reload();
        self::assertSame(['completed'], array_values(array_unique(array_map(static fn (ActivityDashboardItem $i): string => $i->status->value, $this->obligations()))));

        $this->em->createQuery('DELETE FROM ' . ActivityCompletion::class . ' c')->execute();
        $this->reload();
        $leaves = $this->activity->getListItem()?->getChildren()->toArray() ?? [];
        foreach (\array_slice(array_values($leaves), 0, 2) as $leaf) {
            $this->persist(new ActivityCompletion($this->activity, $this->teacher, null, null, $this->teacher, 2026, $leaf));
        }
        $this->activity->clearListItemDeadlines();
        $this->reload();
        self::assertSame(['' => 'upcoming 28/02/2027'], self::dates($this->obligations()), 'one is missing');

        $last = array_values($this->activity->getListItem()?->getChildren()->toArray() ?? [])[2];
        $this->persist(new ActivityCompletion($this->activity, $this->teacher, null, null, $this->teacher, 2026, $last));
        $this->reload();
        self::assertSame(['' => 'completed 28/02/2027'], self::dates($this->obligations()));
        self::assertTrue(self::getContainer()->get(ActivityCompletionChecker::class)->unmarkCompleted($this->activity, $this->teacher, null, null));
        $this->reload();
        self::assertSame(['' => 'upcoming 28/02/2027'], self::dates($this->obligations()));
    }
}
