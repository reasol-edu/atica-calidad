<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service;

use App\Entity\Activity;
use App\Entity\ActivityCategory;
use App\Entity\ActivitySlot;
use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\SpecificProfile;
use App\Model\ActivitySubmissionSlot;
use App\Service\ActivitySlots;
use App\Tests\Integration\RepositoryTestCase;

/**
 * The persisted identity of a slot (ActivitySlot): read without creating, created once by whoever records something for it — also
 * twice in the same request, before the flush —, with its parts as references and its combination in order.
 */
final class ActivitySlotsTest extends RepositoryTestCase
{
    private Activity $activity;

    private ActivitySubmissionSlot $slot;

    protected function setUp(): void
    {
        parent::setUp();

        $centre   = (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia');
        $maths    = (new ListItem())->setEducationalCentre($centre)->setName('Matemáticas')->setParent($subjects);
        $terms    = (new ListItem())->setEducationalCentre($centre)->setName('Evaluación');
        $first    = (new ListItem())->setEducationalCentre($centre)->setName('1ª')->setParent($terms);
        $profile  = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura');
        $category = (new ActivityCategory())->setEducationalCentre($centre)->setName('Evaluación');
        $this->activity = (new Activity())->setCategory($category)->setTitle('Revisión')->setStart(1, 9)->setEnd(30, 6);
        foreach ([$centre, $subjects, $maths, $terms, $first, $profile, $category, $this->activity] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->slot = new ActivitySubmissionSlot($profile, null, $maths, 'Revisión - Matemáticas · 1ª', null, null, [$first]);
    }

    private function slots(): ActivitySlots
    {
        /** @var ActivitySlots $slots */
        $slots = self::getContainer()->get(ActivitySlots::class);

        return $slots;
    }

    public function testReadingNeverCreatesAndRecordingCreatesOnce(): void
    {
        self::assertNull($this->slots()->find($this->activity, $this->slot, 2026), 'nothing recorded yet');

        $created = $this->slots()->findOrCreate($this->activity, $this->slot, 2026);
        self::assertSame($created, $this->slots()->findOrCreate($this->activity, $this->slot, 2026), 'twice before the flush: one row');
        self::assertSame($created, $this->slots()->find($this->activity, $this->slot, 2026));
        $this->em->flush();
        $this->em->clear();

        $found = $this->slots()->find($this->activity, $this->slot, 2026);
        self::assertInstanceOf(ActivitySlot::class, $found);
        self::assertSame($this->slot->key(), $found->getSlotKey());
        self::assertSame('Matemáticas', $found->getElement()?->getName(), 'the element is a reference, not a name');
        self::assertSame(['1ª'], array_map(static fn (ListItem $v): string => $v->getName(), $found->getValues()));
        self::assertNull($this->slots()->find($this->activity, $this->slot, 2027), 'another cycle is another slot');
        self::assertSame(1, $this->em->getRepository(ActivitySlot::class)->count([]));
    }

    public function testTwoFirstDeliveriesAtOnceShareTheRowTheFirstOneWrote(): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            // This request read the occurrence (nothing there)…
            self::assertNull($this->slots()->find($this->activity, $this->slot, 2026));
            // …another one wrote the slot meanwhile (its own service: it never saw what this one read)…
            $other = new ActivitySlots($this->em->getRepository(ActivitySlot::class), $this->em);
            $theirs = $other->findOrCreate($this->activity, $this->slot, 2026);

            // …and this one, inserting too, loses on the unique key — inside a transaction that must still be usable.
            $mine = $this->slots()->findOrCreate($this->activity, $this->slot, 2026);
            self::assertSame($theirs->getId()->toRfc4122(), $mine->getId()->toRfc4122());
            self::assertSame(1, $this->em->getRepository(ActivitySlot::class)->count([]));
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();

            throw $e;
        }
        self::assertTrue($this->em->isOpen());
    }
}
