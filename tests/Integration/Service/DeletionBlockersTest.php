<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivityCompletion;
use App\Entity\Document;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\SpecificProfileAssignment;
use App\Entity\Teacher;
use App\Service\DeletionBlockers;
use App\Service\ListItemUsage;
use App\Tests\Integration\RepositoryTestCase;

/**
 * What keeps a list item or a profile from being deleted, one kind at a time, on one centre: an activity «Revisión» split by
 * «Evaluación» and named after the subjects of «Materia» (with dates of its own for the 2ª), a delivered document (Matemáticas, 1ª)
 * and a «marcada como hecha» (Física, 1ª) under the profile «Jefatura», a profile «Docencia» taking its list from «Materia» with a
 * teacher assigned through Física, and a document uploaded under «Jefatura › Química» outside any activity. The 3ª, Latín and «Sin uso» are the
 * controls: nothing holds them.
 */
final class DeletionBlockersTest extends RepositoryTestCase
{
    private EducationalCentre $centre;

    /** @var array<string, ListItem> */
    private array $items = [];

    /** @var array<string, SpecificProfile> */
    private array $profiles = [];

    private Activity $activity;

    private Document $plainDocument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $this->em->persist($this->centre);

        foreach (['Materia' => ['Matemáticas', 'Física', 'Química', 'Latín'], 'Evaluación' => ['1ª', '2ª', '3ª']] as $listName => $values) {
            $list = $this->item($listName);
            foreach ($values as $value) {
                $this->item($value)->setParent($list);
            }
        }

        foreach (['Jefatura', 'Docencia', 'Sin uso'] as $name) {
            $this->profiles[$name] = (new SpecificProfile())->setEducationalCentre($this->centre)->setName($name);
            $this->em->persist($this->profiles[$name]);
        }
        $this->profiles['Docencia']->setListItem($this->items['Materia']);

        $teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz');
        $this->em->persist($teacher);
        $this->em->persist(new SpecificProfileAssignment($this->profiles['Docencia'], $this->items['Física'], $teacher));

        $section = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Sección');
        $folder  = (new Folder())->setDocumentSection($section)->setName('Revisiones');
        $other   = (new Folder())->setDocumentSection($section)->setName('Otros');
        $category = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Evaluación');
        $this->activity = (new Activity())->setCategory($category)->setTitle('Revisión')->setStart(1, 9)->setEnd(30, 6)
            ->setFolder($folder)->setListItem($this->items['Materia']);
        $this->activity->setDimensions([$this->items['Evaluación']], 0);
        $this->activity->setDeadlineOverride($this->items['2ª'], 1, 2, 28, 2);
        foreach ([$section, $folder, $other, $category, $this->activity] as $entity) {
            $this->em->persist($entity);
        }

        $slot      = new \App\Entity\ActivitySlot($this->activity, 2026, $this->profiles['Jefatura'], $this->items['Matemáticas'], null, null, [$this->items['1ª']], 'jefatura:matematicas:::1');
        $delivered = (new Document($folder, 'Revisión - Matemáticas - 1ª'))->setUploadProfile($this->profiles['Jefatura'], $this->items['Matemáticas'])
            ->setActivitySlot($slot);
        $this->em->persist($slot);
        $this->plainDocument = (new Document($other, 'Acta de Química'))->setUploadProfile($this->profiles['Jefatura'], $this->items['Química']);
        $this->em->persist($delivered);
        $this->em->persist($this->plainDocument);
        $this->em->persist(new ActivityCompletion($this->activity, null, $this->profiles['Jefatura'], $this->items['Física'], $teacher, 2026, $this->items['Física'], [$this->items['1ª']]));

        $this->em->flush();
    }

    private function item(string $name): ListItem
    {
        $this->items[$name] = (new ListItem())->setEducationalCentre($this->centre)->setName($name);
        $this->em->persist($this->items[$name]);

        return $this->items[$name];
    }

    private function blockers(): DeletionBlockers
    {
        /** @var DeletionBlockers $blockers */
        $blockers = self::getContainer()->get(DeletionBlockers::class);

        return $blockers;
    }

    /**
     * @param list<string> $names
     *
     * @return list<array{group: string, label: string, count: int, url: string}>
     */
    private function ofItems(array $names): array
    {
        return $this->blockers()->ofListItems($this->centre, array_map(fn (string $n): string => $this->items[$n]->getId()->toRfc4122(), $names));
    }

    /**
     * @param list<array{group: string, label: string, count: int, url: string}> $blockers
     *
     * @return list<string> «group: label (count)»
     */
    private static function summary(array $blockers): array
    {
        return array_map(static fn (array $b): string => \sprintf('%s: %s (%d)', $b['group'], $b['label'], $b['count']), $blockers);
    }

    public function testBlockingCoversEveryUseAndNothingElse(): void
    {
        /** @var ListItemUsage $usage */
        $usage    = self::getContainer()->get(ListItemUsage::class);
        $blocking = $usage->blocking($this->centre);

        foreach (['Materia', 'Evaluación', '1ª', '2ª', 'Matemáticas', 'Física', 'Química'] as $used) {
            self::assertArrayHasKey($this->items[$used]->getId()->toRfc4122(), $blocking, $used . ' is in use');
        }
        foreach (['3ª', 'Latín'] as $free) {
            self::assertArrayNotHasKey($this->items[$free]->getId()->toRfc4122(), $blocking, $free . ' is not');
            self::assertSame([], $this->ofItems([$free]));
        }
    }

    public function testAValueWithDeliveriesListsTheirActivityWithHowMany(): void
    {
        $blockers = $this->ofItems(['1ª']);

        self::assertSame(['deliveries: Revisión (2)'], self::summary($blockers), 'the document and the «marcada como hecha»');
        self::assertStringContainsString('activity=' . $this->activity->getId()->toRfc4122(), $blockers[0]['url']);
    }

    public function testAnActivityInTheTrashStillHoldsWhatWasDeliveredForItAndLinksToTheTrash(): void
    {
        $teacher = $this->em->getRepository(Teacher::class)->findOneBy(['username' => 'a.ruiz']);
        self::assertNotNull($teacher);
        self::getContainer()->get(\App\Service\TrashService::class)->trashActivity($this->activity, $teacher);

        $blockers = $this->ofItems(['1ª']);
        $trash    = array_values(array_filter($blockers, static fn (array $b): bool => $b['group'] === 'trash'));

        self::assertSame(['trash: Revisión (1)'], self::summary($trash), 'its «marcada como hecha» keeps the value until the activity is deleted for good');
        self::assertStringContainsString('/papelera', $trash[0]['url']);
        /** @var ListItemUsage $usage */
        $usage = self::getContainer()->get(ListItemUsage::class);
        self::assertArrayHasKey($this->items['1ª']->getId()->toRfc4122(), $usage->blocking($this->centre));
    }

    public function testAValueWithDatesOfItsOwnListsTheActivity(): void
    {
        self::assertSame(['activities: Revisión (1)'], self::summary($this->ofItems(['2ª'])));
    }

    public function testTheListAnActivityIsSplitByListsItOnceAsConfiguredAndOnceWithDeliveries(): void
    {
        self::assertSame(['activities: Revisión (1)', 'deliveries: Revisión (2)'], self::summary($this->ofItems(['Evaluación', '1ª', '2ª', '3ª'])));
    }

    public function testAnElementListsItsProfileTeachersAndDeliveries(): void
    {
        self::assertSame(['teachers: Ana Ruiz · Docencia › Física (1)', 'deliveries: Revisión (1)'], self::summary($this->ofItems(['Física'])));
        self::assertSame(
            ['profiles: Docencia (1)', 'teachers: Ana Ruiz · Docencia › Física (1)', 'activities: Revisión (1)', 'deliveries: Revisión (2)', 'documents: Acta de Química (1)'],
            self::summary($this->ofItems(['Materia', 'Matemáticas', 'Física', 'Química', 'Latín'])),
            'the whole list: its profile, its teacher, the activity named after it, its deliveries and the plain document',
        );
    }

    public function testADocumentOutsideAnyActivityIsLinkedInTheDocumentTree(): void
    {
        $blockers = $this->ofItems(['Química']);

        self::assertSame(['documents: Acta de Química (1)'], self::summary($blockers));
        self::assertStringContainsString('document=' . $this->plainDocument->getId()->toRfc4122(), $blockers[0]['url']);
    }

    public function testAProfileIsHeldByItsTeachersAndByWhatWasRecordedUnderIt(): void
    {
        self::assertSame(
            ['deliveries: Revisión (2)', 'documents: Acta de Química (1)'],
            self::summary($this->blockers()->ofProfile($this->profiles['Jefatura'])),
            'its delivered document and its «marcada como hecha» in the activity, and the document uploaded under it elsewhere',
        );
        self::assertSame(['teachers: Ana Ruiz › Física (1)'], self::summary($this->blockers()->ofProfile($this->profiles['Docencia'])));
        self::assertSame([], $this->blockers()->ofProfile($this->profiles['Sin uso']));
    }

    /**
     * What a profile answers for would be left without anyone: a model whose approval chain has a step it decides (a new delivery would
     * get a step nobody can decide) and an indicator (set null). Both hold the profile too, linked.
     */
    public function testAProfileIsHeldByWhatItAnswersFor(): void
    {
        $profileId = $this->profiles['Sin uso']->getId()->toRfc4122();
        $indicator = (new \App\Entity\Indicator($this->centre, 'Satisfacción de las familias', new \DateTimeImmutable()))->assignTo(null, $this->profiles['Sin uso']);
        $modelDoc  = new Document($this->plainDocument->getFolder(), 'Memoria del departamento');
        $model     = new \App\Entity\FormModel($modelDoc, ['version' => 1, 'sections' => [], 'approval' => [['name' => 'Visto bueno', 'profile' => $profileId]]]);
        foreach ([$indicator, $modelDoc, $model] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $blockers = $this->blockers()->ofProfile($this->profiles['Sin uso']);
        self::assertSame(['models: Memoria del departamento (1)', 'indicators: Satisfacción de las familias (1)'], self::summary($blockers));
        self::assertStringContainsString($model->getId()->toRfc4122(), $blockers[0]['url']);
        self::assertStringContainsString($indicator->getId()->toRfc4122(), $blockers[1]['url']);
    }
}
