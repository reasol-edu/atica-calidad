<?php

declare(strict_types=1);

namespace App\Controller\Admin;

/** What is said after activating an academic year, the same from the list of years and from «Preparar el nuevo curso». */
trait YearActivationFlashTrait
{
    /** @param int|null $ended what {@see \App\Service\AcademicYearActivator::activate()} returns */
    private function flashActivation(?int $ended): void
    {
        if ($ended === null) {
            $this->addFlash('error', $this->translator->trans('year.flash.active_changed', [], 'admin'));

            return;
        }

        $this->addFlash('success', $this->translator->trans('year.flash.activated', [], 'admin'));
        if ($ended > 0) {
            $this->addFlash('success', $this->translator->trans('year.flash.substitutions_ended', ['%count%' => $ended], 'admin'));
        }
    }
}
