<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\AcademicYear;
use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Service\TenantContext;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/** The centre and the academic year the session is working in, and what the signed-in teacher may do with them. */
final class TenantContextExtension
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly Security $security,
    ) {}

    #[AsTwigFunction('active_centre')]
    public function getActiveCentre(): ?EducationalCentre
    {
        return $this->context->getSelectedCentre();
    }

    #[AsTwigFunction('can_switch_centre')]
    public function canSwitchCentre(): bool
    {
        $teacher = $this->teacher();

        return $teacher !== null && $this->context->canSwitchCentre($teacher);
    }

    #[AsTwigFunction('view_year')]
    public function getViewYear(): ?AcademicYear
    {
        $centre = $this->context->getSelectedCentre();

        return $centre === null ? null : $this->context->getViewYear($centre);
    }

    #[AsTwigFunction('can_switch_year')]
    public function canSwitchYear(): bool
    {
        return $this->isCentreAdmin();
    }

    #[AsTwigFunction('is_viewing_past_year')]
    public function isViewingPastYear(): bool
    {
        $centre = $this->context->getSelectedCentre();

        return $centre !== null && $this->context->isViewingNonActiveYear($centre);
    }

    #[AsTwigFunction('is_centre_admin')]
    public function isCentreAdmin(): bool
    {
        $centre  = $this->context->getSelectedCentre();
        $teacher = $this->teacher();

        return $centre !== null && $teacher !== null && ($teacher->isAdmin() || $centre->getAdmins()->contains($teacher));
    }

    private function teacher(): ?Teacher
    {
        $user = $this->security->getUser();

        return $user instanceof Teacher ? $user : null;
    }
}
