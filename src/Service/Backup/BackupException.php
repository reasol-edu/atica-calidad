<?php

declare(strict_types=1);

namespace App\Service\Backup;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Something went wrong around a backup: it cannot be created, read or restored, a restore process cannot be started, the restore
 * state cannot be written. The reason is a translation (domain `admin`, keys «backup.reason.*») with its parameters: whoever shows
 * it (the administration screens, the console commands) translates it with trans(), or describe() for any exception. A parameter
 * may itself be translatable (another BackupException) and is translated with it. getMessage() gives the key and the parameters,
 * for the server's logs. (Brought from GestConv+: before, the reasons were English text inside Spanish messages.)
 */
class BackupException extends \RuntimeException implements TranslatableInterface
{
    private readonly TranslatableMessage $translatable;

    /** @param array<string, mixed> $parameters */
    public function __construct(string $key, array $parameters = [], ?\Throwable $previous = null)
    {
        $this->translatable = new TranslatableMessage($key, $parameters, 'admin');
        parent::__construct(self::plain($key, $parameters), 0, $previous);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return $this->translatable->trans($translator, $locale);
    }

    /** The reason of another exception for a %reason% parameter: translatable if it is (one of these); else its text as is. */
    public static function reason(\Throwable $e): TranslatableInterface|string
    {
        return $e instanceof TranslatableInterface ? $e : $e->getMessage();
    }

    /** What to show of any exception: translated if it is one of these, its own text otherwise (a database error, say). */
    public static function describe(\Throwable $e, TranslatorInterface $translator): string
    {
        return $e instanceof TranslatableInterface ? $e->trans($translator) : $e->getMessage();
    }

    /** @param array<string, mixed> $parameters */
    private static function plain(string $key, array $parameters): string
    {
        $values = [];
        foreach ($parameters as $name => $value) {
            $values[] = $name . '=' . match (true) {
                $value instanceof \Throwable => $value->getMessage(),
                \is_scalar($value) || $value instanceof \Stringable => (string) $value,
                default => get_debug_type($value),
            };
        }

        return $values === [] ? $key : $key . ' (' . implode(', ', $values) . ')';
    }
}
