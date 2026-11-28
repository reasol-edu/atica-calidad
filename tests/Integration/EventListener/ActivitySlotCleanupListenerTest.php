<?php

declare(strict_types=1);

namespace App\Tests\Integration\EventListener;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySlot;
use App\Entity\Document;
use App\Entity\DocumentSection;
use App\Entity\EducationalCentre;
use App\Entity\Folder;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Tests\Integration\RepositoryTestCase;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;

/**
 * A slot's references have no ON DELETE (ActivitySlot): what holds a delivery cannot be deleted. ActivitySlotCleanupListener clears
 * away, before an element, a profile, a teacher or a centre is removed, the slots that name it and hold nothing — and only those.
 */
final class ActivitySlotCleanupListenerTest extends RepositoryTestCase
{
    private EducationalCentre $centre;
    private ListItem $subject;
    private ListItem $value;
    private SpecificProfile $profile;
    private Teacher $teacher;
    private Activity $activity;
    private Folder $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->centre  = (new EducationalCentre())->setName('IES Prueba')->setCode('29000001')->setCity('Málaga');
        $root          = (new ListItem())->setEducationalCentre($this->centre)->setName('Materia');
        $this->subject = (new ListItem())->setEducationalCentre($this->centre)->setName('Física')->setParent($root);
        $dimension     = (new ListItem())->setEducationalCentre($this->centre)->setName('Evaluación');
        $this->value   = (new ListItem())->setEducationalCentre($this->centre)->setName('1ª')->setParent($dimension);
        $this->profile = (new SpecificProfile())->setEducationalCentre($this->centre)->setName('Docencia');
        $this->teacher = (new Teacher(new PersonName('Ana', 'Ruiz')))->setUsername('a.ruiz');
        $section       = (new DocumentSection())->setEducationalCentre($this->centre)->setName('Sección');
        $this->folder  = (new Folder())->setDocumentSection($section)->setName('Programaciones');
        $category      = (new ActivityCategory())->setEducationalCentre($this->centre)->setName('Docencia');
        $this->activity = (new Activity())->setCategory($category)->setTitle('Programación')->setStart(1, 9)->setEnd(30, 6)
            ->setFolder($this->folder)->setListItem($root);
        $this->persist($this->centre, $root, $this->subject, $dimension, $this->value, $this->profile, $this->teacher, $section, $this->folder, $category, $this->activity);
    }

    private function slot(?Teacher $teacher = null): ActivitySlot
    {
        $slot = new ActivitySlot($this->activity, 2026, $this->profile, null, $this->subject, $teacher, [$this->value], 'clave-' . bin2hex(random_bytes(4)));
        $this->persist($slot);

        return $slot;
    }

    private function deliver(ActivitySlot $slot): Document
    {
        $document = (new Document($this->folder, 'Programación de Física'))->setUploadProfile($this->profile, null)->setActivitySlot($slot);
        $this->persist($document);

        return $document;
    }

    private function slotCount(): int
    {
        return (int) $this->em->createQueryBuilder()->select('COUNT(s.id)')->from(ActivitySlot::class, 's')->getQuery()->getSingleScalarResult();
    }

    public function testAnElementWhoseOnlyDeliveryIsInTheTrashCanBeDeleted(): void
    {
        $document = $this->deliver($this->slot());
        $document->moveToTrash(new \DateTimeImmutable(), $this->teacher);
        $this->flush();
        $documentId = $document->getId();

        $this->em->remove($this->subject);
        $this->flush();
        $this->em->clear();

        self::assertSame(0, $this->slotCount());
        $this->em->getFilters()->disable('trash');
        $trashed = $this->em->find(Document::class, $documentId);
        self::assertNotNull($trashed, 'the document itself stays in the trash');
        self::assertNull($trashed->getActivitySlot(), 'restored, it comes back without its delivery');
    }

    public function testAValueOfTheCombinationIsReleasedToo(): void
    {
        $this->slot();

        $this->em->remove($this->value);
        $this->flush();

        self::assertSame(0, $this->slotCount());
    }

    public function testAnElementWithALiveDeliveryIsStillProtectedByTheForeignKey(): void
    {
        $this->deliver($this->slot());

        $this->em->remove($this->subject);
        try {
            $this->flush();
            self::fail('the slot of a live delivery must keep its element');
        } catch (ForeignKeyConstraintViolationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testAProfileAndATeacherAreReleasedFromEmptySlots(): void
    {
        $this->slot($this->teacher);

        $this->em->remove($this->teacher);
        $this->flush();
        self::assertSame(0, $this->slotCount());

        $this->slot();
        $this->em->remove($this->profile);
        $this->flush();
        self::assertSame(0, $this->slotCount());
    }

    public function testOnlyTheSlotsNamingWhatIsRemovedGo(): void
    {
        $other = (new ListItem())->setEducationalCentre($this->centre)->setName('Química')->setParent($this->subject->getParent());
        $this->persist($other);
        $this->slot();
        $kept = new ActivitySlot($this->activity, 2026, $this->profile, null, $other, null, [], 'clave-quimica');
        $this->persist($kept);

        $this->em->remove($this->value);
        $this->flush();

        self::assertSame(1, $this->slotCount());
    }

    public function testDeletingACentreTakesItsSlotsAndDeliveriesWithIt(): void
    {
        $this->deliver($this->slot($this->teacher));
        // A completion of a value of the centre's own list: the centre's lists and its activities go in the same cascade.
        $this->persist(new \App\Entity\ActivityCompletion($this->activity, $this->teacher, $this->profile, null, $this->teacher, 2026, $this->subject, [$this->value]));

        // And an activity in the trash, with a delivery and a completion of its own: TrashFilter must not hide them from the cleanup.
        $trashed = (new Activity())->setCategory($this->activity->getCategory())->setTitle('En la papelera')->setStart(1, 9)->setEnd(30, 6);
        $this->persist($trashed);
        $this->persist(new ActivitySlot($trashed, 2026, $this->profile, null, $this->subject, null, [$this->value], 'clave-papelera'));
        $this->persist(new \App\Entity\ActivityCompletion($trashed, $this->teacher, $this->profile, null, $this->teacher, 2026, $this->subject, [$this->value]));
        $trashed->moveToTrash(new \DateTimeImmutable(), $this->teacher);
        $this->flush();

        $centreId = $this->centre->getId();
        $this->em->remove($this->centre);
        $this->flush();
        $this->em->clear();

        self::assertSame(0, $this->slotCount());
        self::assertNull($this->em->find(EducationalCentre::class, $centreId));
    }
}
