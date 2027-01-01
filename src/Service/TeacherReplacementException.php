<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Teacher;

/** A substitution that cannot be registered. The message is the key of its explanation (domain `admin`). */
final class TeacherReplacementException extends \RuntimeException
{
    public const string SAME_TEACHER           = 'centre_teachers.replace.error.required';
    public const string FUTURE_START           = 'centre_teachers.replace.error.future';
    public const string FUTURE_END             = 'centre_teachers.manage.error.future';
    public const string END_BEFORE_START       = 'centre_teachers.manage.error.before_start';
    public const string ALREADY_REPLACED       = 'centre_teachers.replace.error.already_replaced';
    public const string SUBSTITUTE_IS_REPLACED = 'centre_teachers.replace.error.substitute_is_replaced';

    public function __construct(string $key, private readonly ?Teacher $replaced = null, private readonly ?Teacher $substitute = null)
    {
        parent::__construct($key);
    }

    /** @return array<string, string> */
    public function parameters(): array
    {
        return [
            '%name%'       => $this->replaced?->getName()->full() ?? '',
            '%substitute%' => $this->substitute?->getName()->full() ?? '',
        ];
    }
}
