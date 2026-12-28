<?php

declare(strict_types=1);

namespace App\Twig\Components\Concerns;

use App\Entity\ActivityCategory;
use App\Model\SiblingOrder;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

/**
 * Creating, renaming, reordering and deleting the categories of the level on screen, right where
 * they are browsed (ActivityCategoryNavigation). Every action requires the same permission as
 * editing activities; categories carry no profile restrictions of their own.
 */
trait ActivityCategoryEditing
{
    /** The field to name a new category is open, at the current level. */
    #[LiveProp]
    public bool $addingCategory = false;

    #[LiveProp(writable: true)]
    public string $newCategoryName = '';

    #[LiveProp]
    public string $renamingCategoryId = '';

    #[LiveProp(writable: true)]
    public string $renamedCategoryName = '';

    #[LiveProp]
    public string $confirmingDeleteCategoryId = '';

    #[LiveAction]
    public function startAddCategory(): void
    {
        $this->requireEditPermission();
        $this->resetTransientState();
        $this->addingCategory = true;
    }

    #[LiveAction]
    public function cancelAddCategory(): void
    {
        $this->resetCategoryEditing();
    }

    #[LiveAction]
    public function addCategory(): void
    {
        $this->requireEditPermission();
        $name = trim($this->newCategoryName);
        if ($name === '') {
            $this->errors = ['addCategory' => $this->t('activity_category.error.name_required')];

            return;
        }

        $parent   = $this->getCurrentCategory();
        $category = (new ActivityCategory())
            ->setEducationalCentre($this->centre)
            ->setName($name)
            ->setPosition($parent === null ? $this->categories->nextRootPosition($this->centre) : $this->categories->nextChildPosition($parent));
        $category->setParent($parent);
        $this->em->persist($category);
        $this->em->flush();

        $this->resetCategoryEditing();
        $this->flashSuccess($this->t('activity_category.flash.created'));
    }

    #[LiveAction]
    public function startRenameCategory(#[LiveArg] string $id): void
    {
        $this->requireEditPermission();
        $category = $this->categories->findByIdAndCentre($id, $this->centre);
        if ($category === null) {
            return;
        }

        $this->resetTransientState();
        $this->renamingCategoryId  = $id;
        $this->renamedCategoryName = $category->getName();
    }

    #[LiveAction]
    public function cancelRenameCategory(): void
    {
        $this->resetCategoryEditing();
    }

    #[LiveAction]
    public function saveRenameCategory(): void
    {
        $this->requireEditPermission();
        $category = $this->categories->findByIdAndCentre($this->renamingCategoryId, $this->centre);
        if ($category === null) {
            return;
        }

        $name = trim($this->renamedCategoryName);
        if ($name === '') {
            $this->errors = ['renameCategory' => $this->t('activity_category.error.name_required')];

            return;
        }

        $category->setName($name);
        $this->em->flush();
        $this->resetCategoryEditing();
    }

    #[LiveAction]
    public function askDeleteCategory(#[LiveArg] string $id): void
    {
        $this->requireEditPermission();
        $this->resetTransientState();
        $this->confirmingDeleteCategoryId = $id;
    }

    #[LiveAction]
    public function cancelDeleteCategory(): void
    {
        $this->resetCategoryEditing();
    }

    #[LiveAction]
    public function deleteCategory(#[LiveArg] string $id): void
    {
        $this->requireEditPermission();
        $category = $this->categories->findByIdAndCentre($id, $this->centre);
        if ($category === null) {
            $this->resetCategoryEditing();

            return;
        }

        $blocker = match (true) {
            !$category->isLeaf()                  => 'activity_category.error.delete_has_children',
            !$category->getActivities()->isEmpty() => 'activity_category.error.delete_has_activities',
            default                                => null,
        };
        if ($blocker !== null) {
            $this->errors = ['deleteCategory' => $this->t($blocker)];

            return;
        }

        $parent = $category->getParent();
        $this->em->remove($category);
        $this->em->flush();

        if ($this->currentCategoryId === $id) {
            $this->openLevel($parent?->getId()->toRfc4122() ?? '');
        }
        $this->resetCategoryEditing();
        $this->flashSuccess($this->t('activity_category.flash.deleted'));
    }

    #[LiveAction]
    public function moveCategoryUp(#[LiveArg] string $id): void
    {
        $this->reorderCategory($id, -1);
    }

    #[LiveAction]
    public function moveCategoryDown(#[LiveArg] string $id): void
    {
        $this->reorderCategory($id, 1);
    }

    private function reorderCategory(string $id, int $direction): void
    {
        $this->requireEditPermission();
        $target = $this->categories->findByIdAndCentre($id, $this->centre);
        if ($target === null) {
            return;
        }

        $parent   = $target->getParent();
        $siblings = array_values($parent === null
            ? $this->categories->findRootsByCentre($this->centre)
            : $this->categories->findChildrenByParent($parent));

        if (SiblingOrder::move($siblings, $target, $direction)) {
            $this->em->flush();
            $this->allCategoriesCache = null;
        }
    }

    /** Closes whatever is open on a category; also what a change of level does (see resetTransientState()). */
    private function resetCategoryEditing(): void
    {
        $this->addingCategory             = false;
        $this->newCategoryName            = '';
        $this->renamingCategoryId         = '';
        $this->renamedCategoryName        = '';
        $this->confirmingDeleteCategoryId = '';
        $this->errors                     = [];
        $this->allCategoriesCache         = null;
    }
}
