<?php

declare(strict_types=1);

namespace App\Security\TwoFactor;

use App\Entity\Teacher;
use App\Repository\EducationalCentreRepository;
use App\Service\AppSettingsInterface;

/**
 * Two-step verification is OPTIONAL and off by default — the global setting «security.two_factor»:
 *
 * - `off`: nobody is asked for a code, whatever they set up (their setup is kept, and works again when it is turned back on);
 * - `optional`: whoever wants to turns it on in «Mi perfil»;
 * - `required_admins`: as optional, and the platform's and the centres' administrators must turn it on — the next time they log
 *   in they are taken to set it up before anything else (RequireTwoFactorEnrolmentSubscriber), never locked out.
 *
 * The code is asked after the password, whether checked here or by Séneca.
 */
final class TwoFactorPolicy
{
    public const string SETTING = 'security.two_factor';

    public const string OFF             = 'off';
    public const string OPTIONAL        = 'optional';
    public const string REQUIRED_ADMINS = 'required_admins';

    public function __construct(
        private readonly AppSettingsInterface $settings,
        private readonly EducationalCentreRepository $centres,
    ) {}

    public function mode(): string
    {
        $mode = $this->settings->getGlobal(self::SETTING);

        return in_array($mode, [self::OPTIONAL, self::REQUIRED_ADMINS], true) ? $mode : self::OFF;
    }

    public function isAvailable(): bool
    {
        return $this->mode() !== self::OFF;
    }

    /** Whether this teacher must have it on: the setting asks it of administrators, and they are one. */
    public function isRequiredFor(Teacher $teacher): bool
    {
        return $this->mode() === self::REQUIRED_ADMINS && ($teacher->isAdmin() || $this->centres->isAdminOfAnyCentre($teacher));
    }
}
