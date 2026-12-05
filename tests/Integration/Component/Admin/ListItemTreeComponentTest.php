<?php

declare(strict_types=1);

namespace App\Tests\Integration\Component\Admin;

use App\Entity\EducationalCentre;
use App\Entity\ListItem;
use App\Entity\PersonName;
use App\Entity\SpecificProfile;
use App\Entity\Teacher;
use App\Repository\ListItemRepository;
use App\Tests\Integration\ControllerTestCase;
use App\Twig\Components\Admin\ListItemBulkBarComponent;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class ListItemTreeComponentTest extends ControllerTestCase
{
    use InteractsWithLiveComponents;

    private function centre(): EducationalCentre
    {
        return (new EducationalCentre())->setCode('12345678')->setName('Centro')->setCity('Ciudad');
    }

    private function teacher(string $username): Teacher
    {
        return (new Teacher(new PersonName('Nombre', $username)))->setUsername($username);
    }

    private function admin(string $username = 'director'): Teacher
    {
        $teacher = $this->teacher($username);

        return $teacher;
    }

    public function testMountDeniesAccessWithoutResponsibilitiesPermission(): void
    {
        $centre  = $this->centre();
        $teacher = $this->teacher('docente');
        $this->persist($centre, $teacher);

        $this->loginAs($teacher, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);

        $this->expectException(AccessDeniedException::class);
        $component->render();
    }

    public function testAddItemCreatesARootItemAndSelectsIt(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->set('addName', 'Departamentos')->call('addItem');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        $roots = $items->findRootsByCentre($centre);
        self::assertCount(1, $roots);
        self::assertSame('Departamentos', $roots[0]->getName());
    }

    public function testAddItemRejectsAnEmptyName(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->set('addName', '   ')->call('addItem');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertCount(0, $items->findRootsByCentre($centre));
    }

    public function testSaveDetailRenamesAndTogglesActive(): void
    {
        $centre = $this->centre();
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Original');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->set('editName', 'Renombrado')->set('editActive', false)->call('saveDetail');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items    = self::getContainer()->get(ListItemRepository::class);
        $reloaded = $items->findByIdAndCentre($itemId, $centre);
        self::assertNotNull($reloaded);
        self::assertSame('Renombrado', $reloaded->getName());
        self::assertFalse($reloaded->isActive());
    }

    /** Deleting a branch deletes the whole subtree in one go — no need to clear out children by hand first. */
    public function testDeleteSelectedRemovesAnItemAndItsWholeSubtree(): void
    {
        $centre     = $this->centre();
        $parent     = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $child      = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $grandchild = (new ListItem())->setEducationalCentre($centre)->setName('Nieto');
        $child->setParent($parent);
        $grandchild->setParent($child);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $child, $grandchild, $admin);
        $parentId     = $parent->getId()->toRfc4122();
        $childId      = $child->getId()->toRfc4122();
        $grandchildId = $grandchild->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $parentId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNull($items->findByIdAndCentre($parentId, $centre));
        self::assertNull($items->findByIdAndCentre($childId, $centre), 'children must be deleted along with their parent');
        self::assertNull($items->findByIdAndCentre($grandchildId, $centre), 'the whole subtree, not just direct children, must be deleted');
    }

    /** A profile's own root list-item (profile.listItem) is "in use" — deleting it would orphan the profile's whole subprofile source. */
    public function testDeleteSelectedBlockedWhenItIsAProfilesRootListItem(): void
    {
        $centre  = $this->centre();
        $item    = (new ListItem())->setEducationalCentre($centre)->setName('En uso');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil')->setListItem($item);
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $profile, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($itemId, $centre), "a list item backing a profile's list association must never be deletable");
    }

    /**
     * The same protection must reach into the subtree: deleting a branch is blocked as soon as ANY
     * descendant is still in use, not just the item that was actually selected — otherwise deleting
     * the branch would silently orphan whatever descendant was in use.
     */
    public function testDeleteSelectedBlockedWhenADescendantIsAProfilesRootListItem(): void
    {
        $centre  = $this->centre();
        $parent  = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $child   = (new ListItem())->setEducationalCentre($centre)->setName('En uso');
        $child->setParent($parent);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil')->setListItem($child);
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $child, $profile, $admin);
        $parentId = $parent->getId()->toRfc4122();
        $childId  = $child->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $parentId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($parentId, $centre), 'a branch with an in-use descendant must never be deletable');
        self::assertNotNull($items->findByIdAndCentre($childId, $centre));
    }

    /** An item a teacher is directly assigned to (via SpecificProfileAssignment) must also be protected. */
    public function testDeleteSelectedBlockedWhenAssignedToATeacher(): void
    {
        $centre    = $this->centre();
        $subprofile = (new ListItem())->setEducationalCentre($centre)->setName('Subprofile');
        $profile   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura')->setListItem($subprofile);
        $teacher   = $this->teacher('docente');
        $assignment = new \App\Entity\SpecificProfileAssignment($profile, $subprofile, $teacher);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $subprofile, $profile, $teacher, $assignment, $admin);
        $subprofileId = $subprofile->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $subprofileId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($subprofileId, $centre), 'a list item assigned to a teacher must never be deletable');
    }

    /** Same subtree-wide protection as for a profile's root list-item, but for a teacher assignment. */
    public function testDeleteSelectedBlockedWhenADescendantIsAssignedToATeacher(): void
    {
        $centre     = $this->centre();
        $parent     = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $subprofile = (new ListItem())->setEducationalCentre($centre)->setName('Subprofile');
        $subprofile->setParent($parent);
        $profile    = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura')->setListItem($subprofile);
        $teacher    = $this->teacher('docente');
        $assignment = new \App\Entity\SpecificProfileAssignment($profile, $subprofile, $teacher);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $subprofile, $profile, $teacher, $assignment, $admin);
        $parentId = $parent->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $parentId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($parentId, $centre), 'a branch with a descendant assigned to a teacher must never be deletable');
    }

    /**
     * Inside a list (a `root`), the render after a delete reads the tree again: the repository's per-request copy must be forgotten,
     * or it still holds the removed items, whose id Doctrine has unset (500 «$id must not be accessed before initialization»).
     */
    public function testDeleteInsideAListRendersAfterwards(): void
    {
        $centre   = $this->centre();
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materias');
        $maths    = (new ListItem())->setEducationalCentre($centre)->setName('Matemáticas')->setParent($subjects);
        $physics  = (new ListItem())->setEducationalCentre($centre)->setName('Física')->setParent($subjects);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $subjects, $maths, $physics, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $subjects], $this->client);
        $component->call('selectItem', ['id' => $maths->getId()->toRfc4122()]);
        $component->call('deleteSelected');

        $html = $component->render()->toString();
        self::assertStringNotContainsString('Matemáticas', $html);
        self::assertStringContainsString('Física', $html);
    }

    /**
     * A value an activity has dates of its own for cannot be deleted (the dates would go with it, silently): the screen says what is in
     * the way, with a link to the activity, and «Cerrar» puts it away. A value nothing holds is deleted as before.
     */
    public function testDeleteIsRefusedWithWhatIsInTheWayAndALinkToIt(): void
    {
        $centre   = $this->centre();
        $terms    = (new ListItem())->setEducationalCentre($centre)->setName('Evaluación');
        $second   = (new ListItem())->setEducationalCentre($centre)->setName('2ª')->setParent($terms);
        $third    = (new ListItem())->setEducationalCentre($centre)->setName('3ª')->setParent($terms);
        $category = (new \App\Entity\ActivityCategory())->setEducationalCentre($centre)->setName('Evaluación');
        $activity = (new \App\Entity\Activity())->setCategory($category)->setTitle('Revisión de la programación')->setStart(1, 9)->setEnd(30, 6);
        $activity->setDeadlineOverride($second, 1, 2, 28, 2);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $terms, $second, $third, $category, $activity, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $terms], $this->client);
        $component->call('selectItem', ['id' => $second->getId()->toRfc4122()]);
        $component->call('deleteSelected');

        $blockers = $component->render()->crawler()->filter('[data-testid="deletion-blockers"]');
        self::assertCount(1, $blockers);
        self::assertStringContainsString('Revisión de la programación', $blockers->text());
        self::assertStringContainsString('activity=' . $activity->getId()->toRfc4122(), (string) $blockers->filter('a')->attr('href'));

        $component->call('cancelDelete');
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="deletion-blockers"]'), '«Cerrar» puts it away');

        $component->call('selectItem', ['id' => $third->getId()->toRfc4122()]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($second->getId()->toRfc4122(), $centre), 'the value with dates of its own is still there');
        self::assertNull($items->findByIdAndCentre($third->getId()->toRfc4122(), $centre), 'the free one is deleted');
    }

    public function testDeleteSelectedRemovesALeafItem(): void
    {
        $centre = $this->centre();
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('A borrar');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->call('deleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNull($items->findByIdAndCentre($itemId, $centre));
    }

    public function testSaveAssociationLinksTheItemToAProfile(): void
    {
        $centre  = $this->centre();
        $item    = (new ListItem())->setEducationalCentre($centre)->setName('Item');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $profile, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->set('associationKeys', ['p:' . $profile->getId()->toRfc4122()])->call('saveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items    = self::getContainer()->get(ListItemRepository::class);
        $reloaded = $items->findByIdAndCentre($itemId, $centre);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->getProfileAssociations());
        self::assertSame($profile->getId()->toRfc4122(), $reloaded->getProfileAssociations()->first()->getSpecificProfile()->getId()->toRfc4122());
    }

    public function testSaveAssociationKeepsSeveralProfilesAndReplacesWhatTheItemHad(): void
    {
        $centre = $this->centre();
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Item');
        $a      = (new SpecificProfile())->setEducationalCentre($centre)->setName('A');
        $b      = (new SpecificProfile())->setEducationalCentre($centre)->setName('B');
        $c      = (new SpecificProfile())->setEducationalCentre($centre)->setName('C');
        $item->setAssociation($a);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $a, $b, $c, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        self::assertSame(['p:' . $a->getId()->toRfc4122()], $this->props($component)['associationKeys'], 'the panel opens with the item\'s own associations');
        $component->set('associationKeys', ['p:' . $b->getId()->toRfc4122(), 'p:' . $c->getId()->toRfc4122()])->call('saveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        $names = array_map(
            static fn (\App\Entity\ListItemProfile $x): string => $x->getSpecificProfile()->getName(),
            $items->findByIdAndCentre($itemId, $centre)?->getProfileAssociations()->toArray() ?? [],
        );
        sort($names);
        self::assertSame(['B', 'C'], $names);
    }

    public function testAnElementIsAssociatedWithElementsOfTheListsItsListDeclaresNotWithAProfileThatHasAList(): void
    {
        $centre = $this->centre();
        $root   = (new ListItem())->setEducationalCentre($centre)->setName('Departamento');
        $fp     = (new ListItem())->setEducationalCentre($centre)->setName('FP')->setParent($root);
        $infor  = (new ListItem())->setEducationalCentre($centre)->setName('Informática')->setParent($fp);
        $jefe   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura')->setListItem($root);
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Programación');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $root, $fp, $infor, $jefe, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);

        // «Departamento» is not associated with this list yet: an element of it is not an option.
        $component->set('associationKeys', ['l:' . $fp->getId()->toRfc4122(), 'p:' . $jefe->getId()->toRfc4122()])->call('saveAssociation');
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertFalse($items->findByIdAndCentre($itemId, $centre)?->isAssociated(), 'neither an undeclared list nor a profile that has a list');

        $component->set('linkedListIds', [$root->getId()->toRfc4122()])->call('saveLinkedLists');
        $component->set('associationKeys', ['l:' . $fp->getId()->toRfc4122()])->call('saveAssociation');
        $this->em->clear();
        $reloaded = $items->findByIdAndCentre($itemId, $centre);
        self::assertNotNull($reloaded);
        self::assertSame([$fp->getId()->toRfc4122()], array_map(static fn (ListItem $l): string => $l->getId()->toRfc4122(), $reloaded->getLinks()), 'an intermediate node');
        self::assertStringContainsString('FP › Informática', $component->render()->toString(), 'the options are the nodes of the associated list, with their path');
    }

    public function testTakingAwayAnAssociatedListAsksFirstAndThenRemovesItsAssociations(): void
    {
        $centre   = $this->centre();
        $depts    = (new ListItem())->setEducationalCentre($centre)->setName('Departamento');
        $infor    = (new ListItem())->setEducationalCentre($centre)->setName('Informática')->setParent($depts);
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia')->addLinkedList($depts);
        $subject  = (new ListItem())->setEducationalCentre($centre)->setName('Programación')->setParent($subjects)->addLink($infor);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $depts, $infor, $subjects, $subject, $admin);
        $subjectId = $subject->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $subjects], $this->client);
        $component->call('selectItem', ['id' => $subjects->getId()->toRfc4122()]);
        self::assertSame([$depts->getId()->toRfc4122()], $this->props($component)['linkedListIds']);

        $component->set('linkedListIds', [])->call('saveLinkedLists');
        self::assertSame(1, $this->props($component)['linkedListsConfirmCount'], 'one association would go: it asks');
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertCount(1, $items->findByIdAndCentre($subjectId, $centre)?->getLinks() ?? []);

        $component->call('saveLinkedLists');
        $this->em->clear();
        $items->reset();
        self::assertSame([], $items->findByIdAndCentre($subjectId, $centre)?->getLinks());
        self::assertSame([], $items->findByIdAndCentre($subjects->getId()->toRfc4122(), $centre)?->getLinkedLists());
    }

    public function testTakingAwayAListAnActivitySplitsByAsksFirstEvenWithoutAssociations(): void
    {
        $centre   = $this->centre();
        $evals    = (new ListItem())->setEducationalCentre($centre)->setName('Evaluación');
        $first    = (new ListItem())->setEducationalCentre($centre)->setName('1ª')->setParent($evals);
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia')->addLinkedList($evals);
        $subject  = (new ListItem())->setEducationalCentre($centre)->setName('Programación')->setParent($subjects);
        $category = (new \App\Entity\ActivityCategory())->setEducationalCentre($centre)->setName('Programaciones');
        $section  = (new \App\Entity\DocumentSection())->setEducationalCentre($centre)->setName('Sección');
        $folder   = (new \App\Entity\Folder())->setDocumentSection($section)->setName('Revisiones');
        $activity = (new \App\Entity\Activity())->setCategory($category)->setTitle('Revisión de la programación')->setStart(1, 10)->setEnd(31, 10)->setFolder($folder)
            ->setListItem($subjects)->setDimensions([$evals], 0);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $evals, $first, $subjects, $subject, $category, $section, $folder, $activity, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $subjects], $this->client);
        $component->call('selectItem', ['id' => $subjects->getId()->toRfc4122()]);

        // No element is associated with an evaluation yet, but the activity would ask every subject for every one.
        $component->set('linkedListIds', [])->call('saveLinkedLists');
        self::assertSame(['Revisión de la programación'], $this->props($component)['linkedListsConfirmActivities']);
        self::assertStringContainsString('«Revisión de la programación» se reparte por esa lista', $component->render()->toString());
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertCount(1, $items->findByIdAndCentre($subjects->getId()->toRfc4122(), $centre)?->getLinkedLists() ?? [], 'nothing changed yet');

        $component->call('saveLinkedLists');
        $this->em->clear();
        $items->reset();
        self::assertSame([], $items->findByIdAndCentre($subjects->getId()->toRfc4122(), $centre)?->getLinkedLists());
    }

    public function testMarkByNameChecksEveryLeafWithThatNameUnderTheBranchAndTheCounterFiltersTheMissingOnes(): void
    {
        $centre   = $this->centre();
        $depts    = (new ListItem())->setEducationalCentre($centre)->setName('Departamento');
        $fol      = (new ListItem())->setEducationalCentre($centre)->setName('FOL')->setParent($depts);
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia')->addLinkedList($depts);
        $dam      = (new ListItem())->setEducationalCentre($centre)->setName('1º DAM')->setParent($subjects);
        $daw      = (new ListItem())->setEducationalCentre($centre)->setName('1º DAW')->setParent($subjects);
        $ipeDam   = (new ListItem())->setEducationalCentre($centre)->setName('Itinerario Personal para la Empleabilidad I')->setParent($dam);
        $ipeDaw   = (new ListItem())->setEducationalCentre($centre)->setName('itinerario personal para la empleabilidad i')->setParent($daw);
        $prog     = (new ListItem())->setEducationalCentre($centre)->setName('Programación')->setParent($dam);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $depts, $fol, $subjects, $dam, $daw, $ipeDam, $ipeDaw, $prog, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $subjects], $this->client);
        self::assertStringNotContainsString('sin Departamento', $component->render()->toString(), 'no leaf has one yet: the list does not need the counter');

        $bar = $this->bar($centre, [], $subjects);
        $bar->set('markName', 'Itinerario Personal para la Empleabilidad I')->call('markByName');
        $checked = $this->props($bar)['selectedIds'];
        self::assertIsArray($checked);
        sort($checked);
        $expected = [$ipeDam->getId()->toRfc4122(), $ipeDaw->getId()->toRfc4122()];
        sort($expected);
        self::assertSame($expected, $checked, 'case and accents aside, in every course');
        $this->assertComponentEmitEvent($bar, ListItemBulkBarComponent::EVENT_SELECT)->withData(['ids' => $this->props($bar)['selectedIds']]);

        $this->bar($centre, $expected, $subjects)->set('bulkAssociationKeys', ['l:' . $fol->getId()->toRfc4122()])->call('bulkSaveAssociation');
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $subjects], $this->client);
        $html      = $component->render()->toString();
        self::assertStringContainsString('1 sin Departamento', $html, 'most leaves have one now: the counter shows the one left, «Programación»');

        $component->call('toggleOnlyWithoutLink', ['listId' => $depts->getId()->toRfc4122()]);
        $tree = implode('|', $component->render()->crawler()->filter('.js-list-item-node')->each(static fn ($node) => trim($node->text())));
        self::assertStringContainsString('Programación', $tree);
        self::assertStringNotContainsString('Itinerario Personal', $tree, 'the filter shows only what has no department');
    }

    /**
     * «Marcar por nombre» replaces what is checked (the leaves of an earlier search, often out of sight, used to stay checked and get
     * the next «Asignar» too); «Búsqueda parcial» marks the leaves whose name contains the text. After «Asignar», the profile picker
     * comes back empty, so the profiles just assigned are not sent again with the next ones.
     */
    public function testMarkByNameReplacesTheCheckedOnesAndCanMatchPartially(): void
    {
        $centre   = $this->centre();
        $depts    = (new ListItem())->setEducationalCentre($centre)->setName('Departamento');
        $fol      = (new ListItem())->setEducationalCentre($centre)->setName('FOL')->setParent($depts);
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia')->addLinkedList($depts);
        $dam      = (new ListItem())->setEducationalCentre($centre)->setName('1º DAM')->setParent($subjects);
        $ipe1     = (new ListItem())->setEducationalCentre($centre)->setName('Itinerario Personal para la Empleabilidad I')->setParent($dam);
        $ipe2     = (new ListItem())->setEducationalCentre($centre)->setName('Itinerario Personal para la Empleabilidad II')->setParent($dam);
        $prog     = (new ListItem())->setEducationalCentre($centre)->setName('Programación')->setParent($dam);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $depts, $fol, $subjects, $dam, $ipe1, $ipe2, $prog, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [], $subjects);

        $component->set('markName', 'Programación')->call('markByName');
        $component->set('markName', 'empleabilidad')->call('markByName');
        self::assertSame([], $this->props($component)['selectedIds'], 'not an exact name: nothing marked, and «Programación» no longer either');

        $component->set('markPartial', true)->call('markByName');
        $checked = $this->props($component)['selectedIds'];
        self::assertIsArray($checked);
        sort($checked);
        $expected = [$ipe1->getId()->toRfc4122(), $ipe2->getId()->toRfc4122()];
        sort($expected);
        self::assertSame($expected, $checked, 'partial: both «Empleabilidad», case and accents aside');

        $component = $this->bar($centre, $expected, $subjects);
        self::assertStringContainsString('id="bulk-association-picker-0"', $component->render()->toString());
        $component->set('bulkAssociationKeys', ['l:' . $fol->getId()->toRfc4122()])->call('bulkSaveAssociation');
        self::assertStringContainsString('id="bulk-association-picker-1"', $component->render()->toString(), 'a fresh, empty picker after «Asignar»');
        $this->assertComponentEmitEvent($component, ListItemBulkBarComponent::EVENT_DONE);
    }

    /**
     * The tree holds the selection and the bar acts on it: «Marcar por nombre» replaces it (EVENT_SELECT) and an action empties it
     * (EVENT_DONE) — what the tree does when the bar tells it.
     */
    public function testTheTreeFollowsWhatTheBarTellsIt(): void
    {
        $centre = $this->centre();
        $list   = (new ListItem())->setEducationalCentre($centre)->setName('Materia');
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Física')->setParent($list);
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $list, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $tree = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $list], $this->client);
        $tree->call('toggleBulkSelectMode');
        $tree->call('replaceBulkSelection', ['ids' => [$itemId, 42]]);
        self::assertSame([$itemId], $this->props($tree)['bulkSelectedIds'], 'only ids are kept');
        self::assertCount(1, $tree->render()->crawler()->filter('[data-testid="bulk-bar"]'), 'the bar is drawn inside the tree in bulk mode');

        $tree->call('afterBulkAction');
        self::assertSame([], $this->props($tree)['bulkSelectedIds']);
    }

    public function testHowManyAreCheckedStaysInTheHeaderAndCanBeUncheckedWithoutLeavingTheMode(): void
    {
        $centre = $this->centre();
        $list   = (new ListItem())->setEducationalCentre($centre)->setName('Materia');
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Física')->setParent($list);
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $list, $item, $admin);

        $this->loginAs($admin, $centre);
        $tree = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre, 'root' => $list], $this->client);
        $tree->call('toggleBulkSelectMode');
        $tree->call('replaceBulkSelection', ['ids' => [$item->getId()->toRfc4122()]]);
        self::assertStringContainsString('1 marcado', $tree->render()->crawler()->filter('[data-testid="bulk-checked-chip"]')->first()->text());

        $tree->call('uncheckAll');
        self::assertSame([], $this->props($tree)['bulkSelectedIds']);
        self::assertTrue((bool) $this->props($tree)['bulkSelectMode'], 'still selecting');
        $crawler = $tree->render()->crawler();
        self::assertStringContainsString('Ninguno marcado', $crawler->filter('[data-testid="bulk-checked-chip"]')->first()->text());
        self::assertCount(0, $crawler->filter('[data-testid="bulk-uncheck-all"]'));
    }

    public function testBulkReplaceChangesOnlyTheAssociationsOfTheSameList(): void
    {
        $centre   = $this->centre();
        $depts    = (new ListItem())->setEducationalCentre($centre)->setName('Departamento');
        $infor    = (new ListItem())->setEducationalCentre($centre)->setName('Informática')->setParent($depts);
        $fol      = (new ListItem())->setEducationalCentre($centre)->setName('FOL')->setParent($depts);
        $evals    = (new ListItem())->setEducationalCentre($centre)->setName('Evaluación');
        $first    = (new ListItem())->setEducationalCentre($centre)->setName('1ª')->setParent($evals);
        $subjects = (new ListItem())->setEducationalCentre($centre)->setName('Materia')->addLinkedList($depts)->addLinkedList($evals);
        $subject  = (new ListItem())->setEducationalCentre($centre)->setName('IPE')->setParent($subjects)->addLink($infor)->addLink($first);
        $admin    = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $depts, $infor, $fol, $evals, $first, $subjects, $subject, $admin);
        $subjectId = $subject->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$subjectId], $subjects)->set('bulkAssociationMode', 'replace')
            ->set('bulkAssociationKeys', ['l:' . $fol->getId()->toRfc4122()])->call('bulkSaveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        $names = array_map(static fn (ListItem $l): string => $l->getName(), $items->findByIdAndCentre($subjectId, $centre)?->getLinks() ?? []);
        sort($names);
        self::assertSame(['1ª', 'FOL'], $names, 'Informática is replaced, the evaluation stays');

        $this->bar($centre, [$subjectId], $subjects)->set('bulkAssociationMode', 'remove')
            ->set('bulkAssociationKeys', ['l:' . $first->getId()->toRfc4122()])->call('bulkSaveAssociation');
        $this->em->clear();
        $items->reset();
        self::assertSame(['FOL'], array_map(static fn (ListItem $l): string => $l->getName(), $items->findByIdAndCentre($subjectId, $centre)?->getLinks() ?? []));
    }

    public function testSaveAssociationWithAnEmptyKeyClearsIt(): void
    {
        $centre  = $this->centre();
        $item    = (new ListItem())->setEducationalCentre($centre)->setName('Item');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $item->setAssociation($profile);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $profile, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->set('associationKeys', [])->call('saveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items    = self::getContainer()->get(ListItemRepository::class);
        $reloaded = $items->findByIdAndCentre($itemId, $centre);
        self::assertNotNull($reloaded);
        self::assertFalse($reloaded->isAssociated());
    }

    // ── Bulk association ─────────────────────────────────────────────────────

    public function testToggleBulkSelectModeClearsAnyExistingSelectionAndChecks(): void
    {
        $centre = $this->centre();
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Item');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $itemId]);
        $component->set('bulkSelectedIds', [$itemId])->call('toggleBulkSelectMode');

        self::assertTrue((bool) $this->props($component)['bulkSelectMode']);
        self::assertSame('', $this->stringProp($component, 'selectedId'), 'entering bulk mode closes the single-item detail panel');
        self::assertSame([], $this->props($component)['bulkSelectedIds'], 'toggling starts the selection fresh');
    }

    public function testBulkSaveAssociationAssignsTheSameProfileToEveryCheckedItem(): void
    {
        $centre  = $this->centre();
        $itemA   = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $itemB   = (new ListItem())->setEducationalCentre($centre)->setName('Química');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de Ciencias');
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $itemA, $itemB, $profile, $admin);
        $idA = $itemA->getId()->toRfc4122();
        $idB = $itemB->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$idA, $idB])
            ->set('bulkAssociationKeys', ['p:' . $profile->getId()->toRfc4122()])
            ->call('bulkSaveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items          = self::getContainer()->get(ListItemRepository::class);
        $reloadedA      = $items->findByIdAndCentre($idA, $centre);
        $reloadedB      = $items->findByIdAndCentre($idB, $centre);
        self::assertNotNull($reloadedA);
        self::assertNotNull($reloadedB);
        self::assertCount(1, $reloadedA->getProfileAssociations());
        self::assertCount(1, $reloadedB->getProfileAssociations());
        self::assertSame($profile->getId()->toRfc4122(), $reloadedA->getProfileAssociations()->first()->getSpecificProfile()->getId()->toRfc4122());
        self::assertSame($profile->getId()->toRfc4122(), $reloadedB->getProfileAssociations()->first()->getSpecificProfile()->getId()->toRfc4122());
    }

    public function testBulkSaveAssociationAddsToWhatEachItemAlreadyHas(): void
    {
        $centre = $this->centre();
        $a      = (new SpecificProfile())->setEducationalCentre($centre)->setName('A');
        $b      = (new SpecificProfile())->setEducationalCentre($centre)->setName('B');
        $item1  = (new ListItem())->setEducationalCentre($centre)->setName('Uno');
        $item1->setAssociation($a);
        $item2  = (new ListItem())->setEducationalCentre($centre)->setName('Dos');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item1, $item2, $a, $b, $admin);
        $id1 = $item1->getId()->toRfc4122();
        $id2 = $item2->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$id1, $id2])->set('bulkAssociationKeys', ['p:' . $b->getId()->toRfc4122()])->call('bulkSaveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        $count = static fn (?ListItem $i): int => $i === null ? -1 : $i->getProfileAssociations()->count();
        self::assertSame(2, $count($items->findByIdAndCentre($id1, $centre)), 'A (already there) and B');
        self::assertSame(1, $count($items->findByIdAndCentre($id2, $centre)));
    }

    public function testBulkClearAssociationsRemovesEveryCheckedItemsAssociations(): void
    {
        $centre  = $this->centre();
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $itemA   = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $itemA->setAssociation($profile);
        $itemB = (new ListItem())->setEducationalCentre($centre)->setName('Química');
        $itemB->setAssociation($profile);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $itemA, $itemB, $profile, $admin);
        $idA = $itemA->getId()->toRfc4122();
        $idB = $itemB->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$idA, $idB])->call('bulkClearAssociations');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertFalse($items->findByIdAndCentre($idA, $centre)?->isAssociated());
        self::assertFalse($items->findByIdAndCentre($idB, $centre)?->isAssociated());
    }

    public function testBulkSaveAssociationIsANoOpWithNothingChecked(): void
    {
        $centre  = $this->centre();
        $item    = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $item, $profile, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre)->set('bulkAssociationKeys', ['p:' . $profile->getId()->toRfc4122()])->call('bulkSaveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertFalse($items->findByIdAndCentre($itemId, $centre)?->isAssociated());
    }

    // ── Bulk delete ─────────────────────────────────────────────────────────

    public function testAskBulkDeleteIsANoOpWithNothingChecked(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre);
        $component->call('askBulkDelete');

        self::assertFalse((bool) $this->props($component)['confirmingBulkDelete']);
    }

    public function testBulkDeleteSelectedRemovesEveryCheckedItemAndItsWholeSubtree(): void
    {
        $centre = $this->centre();
        $itemA  = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $itemB  = (new ListItem())->setEducationalCentre($centre)->setName('Química');
        $childB = (new ListItem())->setEducationalCentre($centre)->setName('Orgánica');
        $childB->setParent($itemB);
        $untouched = (new ListItem())->setEducationalCentre($centre)->setName('Sin tocar');
        $admin     = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $itemA, $itemB, $childB, $untouched, $admin);
        $idA         = $itemA->getId()->toRfc4122();
        $idB         = $itemB->getId()->toRfc4122();
        $childBId    = $childB->getId()->toRfc4122();
        $untouchedId = $untouched->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$idA, $idB]);
        $component->call('askBulkDelete');
        $component->call('bulkDeleteSelected');
        $this->assertComponentEmitEvent($component, ListItemBulkBarComponent::EVENT_DONE);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNull($items->findByIdAndCentre($idA, $centre));
        self::assertNull($items->findByIdAndCentre($idB, $centre));
        self::assertNull($items->findByIdAndCentre($childBId, $centre), "a checked item's own children must be deleted too");
        self::assertNotNull($items->findByIdAndCentre($untouchedId, $centre), 'an item never checked must survive');
    }

    /** Checking a branch and one of its own descendants must not attempt to delete the same row twice. */
    public function testBulkDeleteSelectedHandlesABranchAndItsOwnDescendantBeingBothChecked(): void
    {
        $centre = $this->centre();
        $parent = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $child  = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $child->setParent($parent);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $child, $admin);
        $parentId = $parent->getId()->toRfc4122();
        $childId  = $child->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$parentId, $childId])->call('bulkDeleteSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNull($items->findByIdAndCentre($parentId, $centre));
        self::assertNull($items->findByIdAndCentre($childId, $centre));
    }

    /** Blocked as a whole, with nothing removed, if ANY checked item (or one of its descendants) is still in use. */
    public function testBulkDeleteSelectedBlockedWhenAnyCheckedItemOrDescendantIsInUse(): void
    {
        $centre    = $this->centre();
        $free      = (new ListItem())->setEducationalCentre($centre)->setName('Libre');
        $branch    = (new ListItem())->setEducationalCentre($centre)->setName('Rama');
        $inUse     = (new ListItem())->setEducationalCentre($centre)->setName('En uso');
        $inUse->setParent($branch);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil')->setListItem($inUse);
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $free, $branch, $inUse, $profile, $admin);
        $freeId   = $free->getId()->toRfc4122();
        $branchId = $branch->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$freeId, $branchId]);
        $component->call('bulkDeleteSelected');

        self::assertArrayHasKey('bulkDelete', $this->props($component)['errors']);
        self::assertStringContainsString('Perfil', $component->render()->crawler()->filter('[data-testid="deletion-blockers"]')->text(), 'what is in the way is listed');
        $this->assertComponentNotEmitEvent($component, ListItemBulkBarComponent::EVENT_DONE);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertNotNull($items->findByIdAndCentre($freeId, $centre), 'nothing must be deleted when any part of the selection is blocked');
        self::assertNotNull($items->findByIdAndCentre($branchId, $centre));
    }

    // ── Bulk move ────────────────────────────────────────────────────────────

    public function testBulkMoveSelectedReparentsEveryCheckedItemUnderTheChosenTarget(): void
    {
        $centre = $this->centre();
        $target = (new ListItem())->setEducationalCentre($centre)->setName('Destino');
        $itemA  = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $itemB  = (new ListItem())->setEducationalCentre($centre)->setName('Química');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $target, $itemA, $itemB, $admin);
        $targetId = $target->getId()->toRfc4122();
        $idA      = $itemA->getId()->toRfc4122();
        $idB      = $itemB->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$idA, $idB])
            ->set('bulkMoveTargetId', $targetId)
            ->call('bulkMoveSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items     = self::getContainer()->get(ListItemRepository::class);
        $reloadedA = $items->findByIdAndCentre($idA, $centre);
        $reloadedB = $items->findByIdAndCentre($idB, $centre);
        self::assertNotNull($reloadedA);
        self::assertNotNull($reloadedB);
        self::assertNotNull($reloadedA->getParent());
        self::assertNotNull($reloadedB->getParent());
        self::assertSame($targetId, $reloadedA->getParent()->getId()->toRfc4122());
        self::assertSame($targetId, $reloadedB->getParent()->getId()->toRfc4122());
    }

    public function testBulkMoveSelectedWithAnEmptyTargetMovesToRootLevel(): void
    {
        $centre = $this->centre();
        $parent = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $item   = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $item->setParent($parent);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $item, $admin);
        $itemId = $item->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$itemId])->call('bulkMoveSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items    = self::getContainer()->get(ListItemRepository::class);
        $reloaded = $items->findByIdAndCentre($itemId, $centre);
        self::assertNotNull($reloaded);
        self::assertNull($reloaded->getParent());
    }

    /** The associations accumulate down a branch, so moving it under a parent with other ones asks to confirm; under one with the same ones, it does not. */
    public function testBulkMoveAsksForConfirmationWhenTheBranchWouldInheritOtherAssociations(): void
    {
        $centre  = $this->centre();
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura');
        $withAssoc = (new ListItem())->setEducationalCentre($centre)->setName('Con asociación');
        $withAssoc->addProfileAssociation($profile);
        $plain  = (new ListItem())->setEducationalCentre($centre)->setName('Sin asociación');
        $branch = (new ListItem())->setEducationalCentre($centre)->setName('Rama')->setParent($plain);
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $profile, $withAssoc, $plain, $branch, $admin);
        $branchId = $branch->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$branchId]);
        $component->set('bulkMoveTargetId', $withAssoc->getId()->toRfc4122())->call('bulkMoveSelected');

        self::assertNotSame('', $this->props($component)['bulkMoveConfirmKey'], 'the branch would inherit the association: confirmation requested');
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertSame($plain->getId()->toRfc4122(), $items->findByIdAndCentre($branchId, $centre)?->getParent()?->getId()->toRfc4122(), 'nothing moved yet');

        $component->call('confirmBulkMove');
        $this->em->clear();
        self::assertSame($withAssoc->getId()->toRfc4122(), $items->findByIdAndCentre($branchId, $centre)?->getParent()?->getId()->toRfc4122());
    }

    /** The panel shows the own associations in the picker and, apart, what is inherited grouped by element, flagging an own one that is redundant. */
    public function testThePanelListsTheInheritedAssociationsAndFlagsARedundantOwn(): void
    {
        $centre  = $this->centre();
        $a       = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $b       = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil B');
        $root    = (new ListItem())->setEducationalCentre($centre)->setName('Raíz');
        $root->addProfileAssociation($a);
        $leaf = (new ListItem())->setEducationalCentre($centre)->setName('Hoja')->setParent($root);
        $leaf->addProfileAssociation($b);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $a, $b, $root, $leaf, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $leaf->getId()->toRfc4122()]);
        $crawler = $component->render()->crawler();

        self::assertStringContainsString('Además, de «Raíz»: Perfil A', $crawler->filter('[data-testid="association-inherited"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="association-redundant"]'));
    }

    public function testThePanelSaysWhenAnOwnSubprofileIsCoveredByAnInheritedIntermediateOne(): void
    {
        $centre = $this->centre();
        $anchor = (new ListItem())->setEducationalCentre($centre)->setName('Departamentos');
        $area   = (new ListItem())->setEducationalCentre($centre)->setName('Área')->setParent($anchor);
        $dept   = (new ListItem())->setEducationalCentre($centre)->setName('Informática')->setParent($area);
        $jefe   = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura')->setListItem($anchor);
        $root   = (new ListItem())->setEducationalCentre($centre)->setName('Raíz');
        $root->addProfileAssociation($jefe, $area);
        $leaf = (new ListItem())->setEducationalCentre($centre)->setName('Hoja')->setParent($root);
        $leaf->addProfileAssociation($jefe, $dept);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $anchor, $area, $dept, $jefe, $root, $leaf, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $leaf->getId()->toRfc4122()]);
        $text = $component->render()->crawler()->filter('[data-testid="association-redundant"]')->text();

        self::assertStringContainsString('Ya la cubre «Departamentos › Área» de «Raíz»', $text);
        self::assertStringContainsString('«Departamentos › Área › Informática» sobra', $text);
    }

    /** A branch whose nodes already have the associations that would change as their own: moving it asks nothing. */
    public function testBulkMoveDoesNotAskWhenTheBranchAlreadyHasWhatItWouldInheritOrLose(): void
    {
        $centre = $this->centre();
        $a      = (new SpecificProfile())->setEducationalCentre($centre)->setName('A');
        $b      = (new SpecificProfile())->setEducationalCentre($centre)->setName('B');
        $from   = (new ListItem())->setEducationalCentre($centre)->setName('Origen');
        $from->addProfileAssociation($a);
        $to = (new ListItem())->setEducationalCentre($centre)->setName('Destino');
        $to->addProfileAssociation($b);
        $branch = (new ListItem())->setEducationalCentre($centre)->setName('Rama')->setParent($from);
        $branch->addProfileAssociation($a)->addProfileAssociation($b);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $a, $b, $from, $to, $branch, $admin);
        $branchId = $branch->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$branchId]);
        $component->set('bulkMoveTargetId', $to->getId()->toRfc4122())->call('bulkMoveSelected');

        self::assertSame('', $this->props($component)['bulkMoveConfirmKey'], 'nothing changes for any node: no confirmation');
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertSame($to->getId()->toRfc4122(), $items->findByIdAndCentre($branchId, $centre)?->getParent()?->getId()->toRfc4122());
    }

    public function testThePanelFlagsAnOwnAssociationThatIsAlreadyInherited(): void
    {
        $centre = $this->centre();
        $a      = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil A');
        $root   = (new ListItem())->setEducationalCentre($centre)->setName('Raíz');
        $root->addProfileAssociation($a);
        $leaf = (new ListItem())->setEducationalCentre($centre)->setName('Hoja')->setParent($root);
        $leaf->addProfileAssociation($a);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $a, $root, $leaf, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('selectItem', ['id' => $leaf->getId()->toRfc4122()]);
        $crawler = $component->render()->crawler();

        self::assertStringContainsString('Ya la hereda de «Raíz»', $crawler->filter('[data-testid="association-redundant"]')->text());
        self::assertCount(0, $crawler->filter('[data-testid="association-inherited"]'), 'it is already own: nothing extra is inherited');
    }

    /** Checking a branch and one of its own descendants moves only the branch, keeping the hierarchy — the descendant travels along with it, not separately to the target. */
    public function testBulkMoveSelectedKeepsTheHierarchyWhenABranchAndItsDescendantAreBothChecked(): void
    {
        $centre = $this->centre();
        $target = (new ListItem())->setEducationalCentre($centre)->setName('Destino');
        $branch = (new ListItem())->setEducationalCentre($centre)->setName('Rama');
        $child  = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $child->setParent($branch);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $target, $branch, $child, $admin);
        $targetId = $target->getId()->toRfc4122();
        $branchId = $branch->getId()->toRfc4122();
        $childId  = $child->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $this->bar($centre, [$branchId, $childId])
            ->set('bulkMoveTargetId', $targetId)
            ->call('bulkMoveSelected');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items          = self::getContainer()->get(ListItemRepository::class);
        $reloadedBranch = $items->findByIdAndCentre($branchId, $centre);
        $reloadedChild  = $items->findByIdAndCentre($childId, $centre);
        self::assertNotNull($reloadedBranch);
        self::assertNotNull($reloadedChild);
        self::assertNotNull($reloadedBranch->getParent());
        self::assertSame($targetId, $reloadedBranch->getParent()->getId()->toRfc4122(), 'the branch itself moves to the chosen target');
        self::assertNotNull($reloadedChild->getParent());
        self::assertSame($branchId, $reloadedChild->getParent()->getId()->toRfc4122(), 'the child must stay under its own parent, not jump to the target directly');
    }

    /**
     * Regression: even if the UI never offers it, a request naming a target inside the moved
     * branch itself must be rejected server-side, and nothing partially moved.
     */
    public function testBulkMoveSelectedBlockedWhenTheTargetIsInsideTheMovedBranch(): void
    {
        $centre = $this->centre();
        $branch = (new ListItem())->setEducationalCentre($centre)->setName('Rama');
        $child  = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $child->setParent($branch);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $branch, $child, $admin);
        $branchId = $branch->getId()->toRfc4122();
        $childId  = $child->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$branchId]);
        $component
            ->set('bulkMoveTargetId', $childId)
            ->call('bulkMoveSelected');

        self::assertArrayHasKey('bulkMove', $this->props($component)['errors']);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items          = self::getContainer()->get(ListItemRepository::class);
        $reloadedBranch = $items->findByIdAndCentre($branchId, $centre);
        self::assertNotNull($reloadedBranch);
        self::assertNull($reloadedBranch->getParent(), 'the branch must stay put when the requested target is invalid');
    }

    /** The destination picker must never offer a checked branch, or any of its own descendants, as a valid target. */
    public function testBulkMoveTargetOptionsExcludeTheCheckedBranchAndItsDescendants(): void
    {
        $centre   = $this->centre();
        $branch   = (new ListItem())->setEducationalCentre($centre)->setName('Rama Elegida');
        $child    = (new ListItem())->setEducationalCentre($centre)->setName('Hijo De La Rama');
        $child->setParent($branch);
        $elsewhere = (new ListItem())->setEducationalCentre($centre)->setName('Otro Elemento');
        $admin     = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $branch, $child, $elsewhere, $admin);
        $branchId = $branch->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->bar($centre, [$branchId]);

        $optionLabels = $component->render()->crawler()
            ->filter('select[data-model="norender|bulkMoveTargetId"] option')
            ->each(static fn ($node) => trim($node->text()));

        self::assertNotContains('Rama Elegida', $optionLabels);
        self::assertNotContains('Hijo De La Rama', $optionLabels);
        self::assertContains('Otro Elemento', $optionLabels);
    }

    /**
     * Regression: the association picker (a TomSelect) must be re-keyed per selected item — its
     * wrapper id carries the selected item's id — so switching selection tears the widget down and
     * rebuilds it instead of leaving a frozen control that could only ever edit the first item.
     */
    public function testAssociationPickerIsKeyedToTheCurrentlySelectedItem(): void
    {
        $centre  = $this->centre();
        $first   = (new ListItem())->setEducationalCentre($centre)->setName('Primero');
        $second  = (new ListItem())->setEducationalCentre($centre)->setName('Segundo');
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Perfil');
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $first, $second, $profile, $admin);
        $firstId  = $first->getId()->toRfc4122();
        $secondId = $second->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);

        $component->call('selectItem', ['id' => $firstId]);
        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('id="assoc-picker-' . $firstId . '"', $html);

        $component->call('selectItem', ['id' => $secondId]);
        $html = (string) $component->render()->crawler()->html();
        self::assertStringContainsString('id="assoc-picker-' . $secondId . '"', $html);
        self::assertStringNotContainsString('id="assoc-picker-' . $firstId . '"', $html);

        // The save still targets whichever item is selected, not the first one.
        $component->set('associationKeys', ['p:' . $profile->getId()->toRfc4122()])->call('saveAssociation');

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertTrue($items->findByIdAndCentre($secondId, $centre)?->isAssociated());
        self::assertFalse($items->findByIdAndCentre($firstId, $centre)?->isAssociated());
    }

    public function testMoveUpAndMoveDownSwapSiblingPositions(): void
    {
        $centre = $this->centre();
        $first  = (new ListItem())->setEducationalCentre($centre)->setName('Primero')->setPosition(0);
        $second = (new ListItem())->setEducationalCentre($centre)->setName('Segundo')->setPosition(1);
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $first, $second, $admin);
        $firstId  = $first->getId()->toRfc4122();
        $secondId = $second->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('moveDown', ['id' => $firstId]);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items          = self::getContainer()->get(ListItemRepository::class);
        $reloadedFirst  = $items->findByIdAndCentre($firstId, $centre);
        $reloadedSecond = $items->findByIdAndCentre($secondId, $centre);
        self::assertNotNull($reloadedFirst);
        self::assertNotNull($reloadedSecond);
        self::assertSame(1, $reloadedFirst->getPosition());
        self::assertSame(0, $reloadedSecond->getPosition());
    }

    // ── Desktop tree: drag-and-drop, per-node add ────────────────────────────

    public function testMoveListItemReparentsAndReordersTheDestinationList(): void
    {
        $centre        = $this->centre();
        $oldParent     = (new ListItem())->setEducationalCentre($centre)->setName('Antiguo padre');
        $newParent     = (new ListItem())->setEducationalCentre($centre)->setName('Nuevo padre');
        $moved         = (new ListItem())->setEducationalCentre($centre)->setName('Movido');
        $moved->setParent($oldParent);
        $existingChild = (new ListItem())->setEducationalCentre($centre)->setName('Ya estaba aquí');
        $existingChild->setParent($newParent)->setPosition(0);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $oldParent, $newParent, $moved, $existingChild, $admin);
        $movedId     = $moved->getId()->toRfc4122();
        $newParentId = $newParent->getId()->toRfc4122();
        $existingId  = $existingChild->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('moveListItem', [
            'id'          => $movedId,
            'newParentId' => $newParentId,
            'orderedIds'  => [$existingId, $movedId],
        ]);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items         = self::getContainer()->get(ListItemRepository::class);
        $reloadedMoved = $items->findByIdAndCentre($movedId, $centre);
        self::assertNotNull($reloadedMoved);
        $movedParent = $reloadedMoved->getParent();
        self::assertNotNull($movedParent);
        self::assertSame($newParentId, $movedParent->getId()->toRfc4122());
        self::assertSame(1, $reloadedMoved->getPosition());
    }

    /** setParent()'s own cycle guard must stop an item becoming its own descendant, silently no-op'ing the move. */
    public function testMoveListItemIntoItsOwnDescendantIsRejected(): void
    {
        $centre = $this->centre();
        $parent = (new ListItem())->setEducationalCentre($centre)->setName('Padre');
        $child  = (new ListItem())->setEducationalCentre($centre)->setName('Hijo');
        $child->setParent($parent);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $child, $admin);
        $parentId = $parent->getId()->toRfc4122();
        $childId  = $child->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->call('moveListItem', [
            'id'          => $parentId,
            'newParentId' => $childId,
            'orderedIds'  => [$parentId],
        ]);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items          = self::getContainer()->get(ListItemRepository::class);
        $reloadedParent = $items->findByIdAndCentre($parentId, $centre);
        self::assertNotNull($reloadedParent);
        self::assertNull($reloadedParent->getParent(), 'the cyclic move must be rejected, leaving the item a root still');
    }

    public function testAddItemWithAnExplicitParentIdAddsAChildThere(): void
    {
        $centre = $this->centre();
        $parent = (new ListItem())->setEducationalCentre($centre)->setName('Materias');
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $parent, $admin);
        $parentId = $parent->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $component->set('addName', 'Física')->call('addItem', ['parentId' => $parentId]);

        $this->em->clear();
        /** @var ListItemRepository $items */
        $items    = self::getContainer()->get(ListItemRepository::class);
        $reloaded = $items->findByIdAndCentre($parentId, $centre);
        self::assertNotNull($reloaded);
        $children = $items->findChildrenByParent($reloaded);
        self::assertCount(1, $children);
        self::assertSame('Física', $children[0]->getName());
    }

    public function testToggleAddOpensAndClosesTheAddBoxForAGivenParent(): void
    {
        $centre = $this->centre();
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);

        $component->call('toggleAdd', ['parentId' => '@root']);
        self::assertSame('@root', $this->stringProp($component, 'addingParentId'));

        $component->call('toggleAdd', ['parentId' => '@root']);
        self::assertSame('', $this->stringProp($component, 'addingParentId'));
    }

    /** @return array<string, mixed> */
    /**
     * The bulk-selection bar as the tree draws it in bulk mode: with these items checked (the tree's selection, passed in).
     *
     * @param list<string> $selectedIds
     */
    private function bar(EducationalCentre $centre, array $selectedIds = [], ?ListItem $root = null): TestLiveComponent
    {
        return $this->createLiveComponent('Admin:ListItemBulkBarComponent', ['centre' => $centre, 'root' => $root, 'selectedIds' => $selectedIds], $this->client);
    }

    private function props(TestLiveComponent $component): array
    {
        $value = $component->render()->crawler()->filter('[data-live-props-value]')->attr('data-live-props-value');
        self::assertNotNull($value);

        /** @var array<string, mixed> $props */
        $props = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return $props;
    }

    private function stringProp(TestLiveComponent $component, string $key): string
    {
        $value = $this->props($component)[$key];
        self::assertIsString($value);

        return $value;
    }

    public function testDesktopTreeRendersNestedItemsAndFlagsAnAssociatedOne(): void
    {
        $centre  = $this->centre();
        $root    = (new ListItem())->setEducationalCentre($centre)->setName('Materias');
        $leaf    = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $leaf->setParent($root);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura');
        $leaf->setAssociation($profile);
        $admin = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $root, $leaf, $profile, $admin);

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $html      = (string) $component->render()->crawler()->html();

        self::assertStringContainsString('data-list-item-id="' . $root->getId()->toRfc4122() . '"', $html);
        self::assertStringContainsString('data-list-item-id="' . $leaf->getId()->toRfc4122() . '"', $html);
        self::assertStringContainsString('Física', $html);
    }

    /**
     * The full DOM contract nested_sortable_controller.js relies on to make drag-and-drop work:
     * the controller wired with its three values, a `data-parent-id` list at the root and one per
     * node, a `data-list-item-id` on every draggable <li>, and a `js-drag-handle` grip. If any of
     * these drifts, dropping an item silently does nothing.
     */
    public function testDesktopTreeEmitsTheDragAndDropDomContract(): void
    {
        $centre = $this->centre();
        $root   = (new ListItem())->setEducationalCentre($centre)->setName('Materias');
        $leaf   = (new ListItem())->setEducationalCentre($centre)->setName('Física');
        $leaf->setParent($root);
        $admin  = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $root, $leaf, $admin);
        $rootId = $root->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);
        $html      = (string) $component->render()->crawler()->html();

        self::assertMatchesRegularExpression('/data-controller="[^"]*\bnested-sortable\b[^"]*"/', $html, 'the root element loads the shared sortable controller (alongside the "live" one)');
        self::assertStringContainsString('data-nested-sortable-id-attr-value="listItemId"', $html);
        self::assertStringContainsString('data-nested-sortable-move-action-value="moveListItem"', $html);
        self::assertStringContainsString('data-nested-sortable-group-value="list-items"', $html);
        self::assertStringContainsString('data-parent-id=""', $html, 'the root sortable list');
        self::assertStringContainsString('data-parent-id="' . $rootId . '"', $html, 'each node carries its own child sortable list');
        self::assertStringContainsString('js-drag-handle', $html);
    }

    /**
     * «No heredar» in the element's panel: it says what comes from above and how far it reaches before it is set, what it no longer
     * receives once set; it is saved, can be undone, and a root (nothing above it) does not offer it.
     */
    public function testNotInheritingIsSetFromThePanelSayingWhatItCuts(): void
    {
        $centre  = $this->centre();
        $subject = (new ListItem())->setEducationalCentre($centre)->setName('Matemáticas');
        $group   = (new ListItem())->setEducationalCentre($centre)->setName('1º ESO C');
        $group->setParent($subject);
        $leafA   = (new ListItem())->setEducationalCentre($centre)->setName('Desdoble A');
        $leafA->setParent($group);
        $leafB   = (new ListItem())->setEducationalCentre($centre)->setName('Desdoble B');
        $leafB->setParent($group);
        $profile = (new SpecificProfile())->setEducationalCentre($centre)->setName('Jefatura de Matemáticas');
        $subject->addProfileAssociation($profile);
        $admin   = $this->admin();
        $centre->getAdmins()->add($admin);
        $this->persist($centre, $subject, $group, $leafA, $leafB, $profile, $admin);
        $groupId = $group->getId()->toRfc4122();

        $this->loginAs($admin, $centre);
        $component = $this->createLiveComponent('Admin:ListItemTreeComponent', ['centre' => $centre], $this->client);

        $component->call('selectItem', ['id' => $subject->getId()->toRfc4122()]);
        self::assertStringNotContainsString('data-testid="inherit-panel"', (string) $component->render(), 'a root has nothing above to inherit');

        $component->call('selectItem', ['id' => $groupId]);
        $html = (string) $component->render();
        self::assertStringContainsString('data-testid="inherit-panel"', $html);
        self::assertStringContainsString('Si lo marcas, dejará de recibir: Jefatura de Matemáticas (Matemáticas). Afecta a 2 elementos.', html_entity_decode($html));

        $component->call('toggleInherits');
        $this->em->clear();
        /** @var ListItemRepository $items */
        $items = self::getContainer()->get(ListItemRepository::class);
        self::assertFalse($items->findByIdAndCentre($groupId, $centre)?->inheritsAssociations());
        $html = html_entity_decode((string) $component->render());
        self::assertStringContainsString('No recibe: Jefatura de Matemáticas (Matemáticas). Afecta a 2 elementos.', $html);
        self::assertSame([], $items->findByIdAndCentre($leafA->getId()->toRfc4122(), $centre)?->getEffectiveAssociations(), 'the branch no longer gets the subject\'s');

        $component->call('toggleInherits');
        $this->em->clear();
        self::assertTrue($items->findByIdAndCentre($groupId, $centre)?->inheritsAssociations(), 'and back');
    }
}
