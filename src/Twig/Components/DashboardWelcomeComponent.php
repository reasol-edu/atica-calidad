<?php

declare(strict_types=1);

namespace App\Twig\Components;

use App\Entity\EducationalCentre;
use App\Entity\Teacher;
use App\Security\Voter\EducationalCentreVoter;
use App\Security\Voter\QualityVoter;
use App\Service\AppSettingsInterface;
use App\Service\CentreOnboarding;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Home dashboard card for newcomers: three lines — where what's pending is, where the documents are, how to report an incident —
 * worded for what the person does in the centre. Closed with «Entendido» (DashboardController::dismissWelcome()), which stores the
 * teacher's own setting «display.welcome», so it stays closed on every device and can be brought back from their settings.
 */
#[AsTwigComponent]
class DashboardWelcomeComponent extends AbstractController
{
    public const string SETTING = 'display.welcome';

    public const string MANAGEMENT = 'management';
    public const string QUALITY    = 'quality';
    public const string AUDITOR    = 'auditor';
    public const string TEACHER    = 'teacher';

    public EducationalCentre $centre;

    public function __construct(
        private readonly AppSettingsInterface $settings,
        private readonly CentreOnboarding $onboarding,
    ) {}

    /**
     * Whose card to show, or null for none: already closed (or a database without the setting yet), someone else's session
     * («Acceder como»: the card is not theirs to close), or «Primeros pasos» still on screen — one guide at a time, and that one
     * comes first because without it the centre has nothing to show.
     */
    public function getProfile(): ?string
    {
        $user = $this->getUser();
        if (!$user instanceof Teacher
            || $this->settings->getForTeacher(self::SETTING, $user) !== true
            || $this->isGranted('IS_IMPERSONATOR')) {
            return null;
        }

        // The widest role wins: whoever holds several needs to know where the most demanding one is done.
        if ($this->isGranted(EducationalCentreVoter::SECTION, $this->centre)) {
            return $this->onboarding->isPending($this->centre) ? null : self::MANAGEMENT;
        }

        return match (true) {
            $this->isGranted(QualityVoter::MANAGE, $this->centre)   => self::QUALITY,
            $this->isGranted(QualityVoter::VIEW_ALL, $this->centre) => self::AUDITOR,
            default                                                 => self::TEACHER,
        };
    }
}
