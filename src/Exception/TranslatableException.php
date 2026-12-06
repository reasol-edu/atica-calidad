<?php

declare(strict_types=1);

namespace App\Exception;

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * An exception whose reason is a translation (a key and its parameters) instead of a text written in the code: whoever shows it
 * (a screen, a console command) translates it with trans(), or with describe() for any exception; whoever logs it gets the key and
 * the parameters from getMessage(). A parameter may itself be translatable (another of these) and is translated with it. The
 * keys are in the `admin` domain unless another is given.
 */
class TranslatableException extends \RuntimeException implements TranslatableInterface
{
    private readonly TranslatableMessage $translatable;

    /** @param array<string, mixed> $parameters */
    public function __construct(string $key, array $parameters = [], ?\Throwable $previous = null, string $domain = 'admin')
    {
        $this->translatable = new TranslatableMessage($key, $parameters, $domain);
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
