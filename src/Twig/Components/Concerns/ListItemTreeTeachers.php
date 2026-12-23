<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\ListItem;
use App\Entity\Teacher;
use App\Service\LeafTeachers;
use App\Service\ListItemEditor;
use Symfony\UX\LiveComponent\Attribute\LiveAction;

/**
 * The teachers associated to the list items of the tree (who delivers an element) and the ones of them that are no longer in the active
 * course. Used by ListItemTreeComponent.
 */
trait ListItemTreeTeachers
{
    // ── Associated teachers ──────────────────────────────────────────────────

    /** @var list<Teacher>|null the teachers of the active course by name, read once per request when first needed */
    private ?array $courseTeachers = null;

    /**
     * @return list<Teacher> who can be associated: the active teachers of the centre's active course, by name — the same rule that
     *                       makes an association count (LeafTeachers::isInCourse()), so nobody can be picked who would count for nothing
     */
    public function getTeacherOptions(): array
    {
        return $this->courseTeachers ??= $this->editor->teacherOptions($this->centre);
    }

    /**
     * The options of the panel's picker for $item: the course's teachers plus those it already has as its own that are no longer in the
     * course — so saving does not silently drop them (they show in red; «Quitar docentes fuera de curso» is how they go).
     *
     * @return list<Teacher>
     */
    public function getTeacherOptionsFor(ListItem $item): array
    {
        $options = $this->getTeacherOptions();
        $known   = array_fill_keys(array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $options), true);
        foreach ($item->getTeachers() as $teacher) {
            if (!isset($known[$teacher->getId()->toRfc4122()])) {
                $options[] = $teacher;
            }
        }

        return $options;
    }

    /** Whether $teacher is outside the active course (or inactive): their association counts for nothing — red, like in Asignar perfiles. */
    public function isTeacherOutOfCourse(Teacher $teacher): bool
    {
        return !$this->leafTeachers->isInCourse($teacher, $this->centre);
    }

    /**
     * The teachers behind the badge of an item in the tree: its own and those it inherits, with the names for the tooltip.
     *
     * @return array{own: list<Teacher>, inherited: list<Teacher>, count: int, names: string, allOutOfCourse: bool}
     */
    public function teacherBadge(ListItem $item): array
    {
        $own       = $item->getTeachers();
        $inherited = array_map(static fn (array $pair): Teacher => $pair['teacher'], $item->getInheritedTeachers());
        $all       = [...$own, ...$inherited];
        $names     = array_map(
            fn (Teacher $t): string => $t->getName()->full() . ($this->isTeacherOutOfCourse($t) ? ' (' . $this->t('responsibilities.lists.teachers.out_of_course') . ')' : ''),
            $all,
        );
        $outOfCourse = \count(array_filter($all, fn (Teacher $t): bool => $this->isTeacherOutOfCourse($t)));

        return ['own' => $own, 'inherited' => $inherited, 'count' => \count($names), 'names' => implode(', ', $names), 'allOutOfCourse' => $all !== [] && $outOfCourse === \count($all)];
    }

    #[LiveAction]
    public function saveTeachers(): void
    {
        $selected = $this->getSelected();
        if ($selected === null) {
            return;
        }

        ListItemEditor::setTeachers($selected, ListItemEditor::teachersFor($this->getTeacherOptions(), $this->teacherIds, $selected->getTeachers()));
        $this->save();
        $this->teacherIds = array_map(static fn (Teacher $t): string => $t->getId()->toRfc4122(), $selected->getTeachers());
        $this->flashSuccess($this->t('responsibilities.lists.teachers.flash.saved'));
    }

    /**
     * Every item of this list (of the centre, in the centre-wide view) with an own teacher that is outside the active course, as the
     * associations to remove — what «Quitar docentes fuera de curso (N)» counts and removes.
     *
     * @return list<array{item: ListItem, teacher: Teacher}>
     */
    private function offCourseAssociations(): array
    {
        return $this->offCourseMemo ??= $this->findOffCourseAssociations();
    }

    /** @var list<array{item: ListItem, teacher: Teacher}>|null read once per render (both headers ask), forgotten whenever teachers change */
    private ?array $offCourseMemo = null;

    /** @return list<array{item: ListItem, teacher: Teacher}> */
    private function findOffCourseAssociations(): array
    {
        // From the tree the repository already holds for this request (no query of its own on every render).
        $items = $this->root !== null ? $this->items->findSubtree($this->root) : $this->items->findAllInTree($this->centre);

        $found = [];
        foreach ($items as $item) {
            foreach ($item->getTeachers() as $teacher) {
                if ($this->isTeacherOutOfCourse($teacher)) {
                    $found[] = ['item' => $item, 'teacher' => $teacher];
                }
            }
        }

        return $found;
    }

    public function getOffCourseTeacherCount(): int
    {
        return \count($this->offCourseAssociations());
    }

    #[LiveAction]
    public function askRemoveOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = true;
    }

    #[LiveAction]
    public function cancelRemoveOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = false;
    }

    #[LiveAction]
    public function removeOffCourseTeachers(): void
    {
        $this->confirmingRemoveOffYearTeachers = false;
        $removed = 0;
        foreach ($this->offCourseAssociations() as $pair) {
            $pair['item']->removeTeacher($pair['teacher']);
            ++$removed;
        }
        $this->offCourseMemo = null;
        $this->save();
        $this->loadDetail();
        $this->flashSuccess($this->translator->trans('responsibilities.lists.teachers.flash.off_course_removed', ['%count%' => $removed], 'admin'));
    }

    #[LiveAction]
    public function toggleOnlyWithoutTeacher(): void
    {
        $this->onlyWithoutTeacher = !$this->onlyWithoutTeacher;
        $this->onlyWithoutLinkTo  = '';
    }
}
