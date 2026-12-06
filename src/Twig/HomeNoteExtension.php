<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\Teacher;
use App\Service\HomeNotes;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * `home_note()`: the personal note of whoever is signed in (HomeNotes), with `%name%` as their first name, or null. Never while
 * somebody is impersonating them («Acceder como»): it could be found out that way.
 */
final class HomeNoteExtension extends AbstractExtension
{
    public function __construct(
        private readonly HomeNotes $notes,
        private readonly Security $security,
    ) {}

    public function getFunctions(): array
    {
        return [new TwigFunction('home_note', $this->note(...))];
    }

    public function note(): ?string
    {
        $user = $this->security->getUser();
        if (!$user instanceof Teacher || $this->security->getToken() instanceof SwitchUserToken) {
            return null;
        }
        $note = $this->notes->for($user);

        return $note === null ? null : str_replace('%name%', $user->getName()->getFirstName(), $note);
    }
}
