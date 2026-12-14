<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Teacher;
use App\Service\AppSettingsInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `ui_theme()`: the colour theme of the application for whoever is looking at it: «system» (the device's), «light» or «dark». It is the
 * setting «display.theme»: each teacher chooses theirs in their settings and the platform sets the default (which the screens without a
 * session, like the login, also show). An unknown value, or a database that has not been migrated yet, stays on «system».
 */
final class ThemeExtension extends AbstractExtension
{
    public const string SETTING = 'display.theme';

    public const array THEMES = ['system', 'light', 'dark'];

    public function __construct(
        private readonly AppSettingsInterface $settings,
        private readonly Security $security,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('ui_theme', $this->theme(...)),
        ];
    }

    public function theme(): string
    {
        $user  = $this->security->getUser();
        $value = $user instanceof Teacher
            ? $this->settings->getForTeacher(self::SETTING, $user)
            : $this->settings->getGlobal(self::SETTING);

        return \is_string($value) && \in_array($value, self::THEMES, true) ? $value : 'system';
    }
}
