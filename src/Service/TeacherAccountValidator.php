<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Teacher;
use App\Repository\TeacherRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The checks of a teacher account typed in by an administrator (platform «Docentes», a new or edited account, and a centre's
 * «Registrar docente»): the same rules everywhere, including the unique username and an e-mail no other account uses or is
 * verifying — the profile editor and the CSV import already refused a taken e-mail.
 */
final readonly class TeacherAccountValidator
{
    public function __construct(
        private TeacherRepository $teachers,
        private TranslatorInterface $translator,
    ) {}

    /**
     * @param array{first_name: string, last_name: string, username: string, email: string, password: string} $values trimmed
     * @param Teacher|null $existing the account being edited (excluded from the uniqueness checks); null for a new one
     *
     * @return array<string, string> the message of each field with a problem; empty when everything is right
     */
    public function validate(array $values, bool $passwordRequired, ?Teacher $existing = null): array
    {
        $errors = [];

        if ($values['first_name'] === '') {
            $errors['first_name'] = $this->t('teacher.error.first_name_required');
        }
        if ($values['last_name'] === '') {
            $errors['last_name'] = $this->t('teacher.error.last_name_required');
        }

        if ($values['username'] === '') {
            $errors['username'] = $this->t('teacher.error.username_required');
        } else {
            $holder = $this->teachers->findByUsername($values['username']);
            if ($holder !== null && ($existing === null || !$holder->getId()->equals($existing->getId()))) {
                $errors['username'] = $this->t('teacher.error.username_duplicate');
            }
        }

        if ($values['email'] !== '' && !filter_var($values['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = $this->t('teacher.error.email_invalid');
        } elseif ($values['email'] !== ''
            // An unchanged e-mail is never in the way: an account that already shared one can still be edited.
            && mb_strtolower($values['email']) !== mb_strtolower($existing?->getEmail() ?? '')
            && $this->teachers->isEmailTakenByAnother($values['email'], $existing)
        ) {
            $errors['email'] = $this->t('teacher.error.email_taken');
        }

        if ($passwordRequired && $values['password'] === '') {
            $errors['password'] = $this->t('teacher.error.password_required');
        }

        return $errors;
    }

    private function t(string $key): string
    {
        return $this->translator->trans($key, [], 'admin');
    }
}
