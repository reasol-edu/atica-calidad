<?php

declare(strict_types=1);

namespace App\Composer;

use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Builds the CSS (Tailwind) and the assets (AssetMapper) at the end of a **production** `composer install` or `composer update`
 * (`--no-dev`). It is meant for the deployments updated with Git and Composer (Plesk, Ubuntu by hand): without it, every update
 * needed `tailwind:build` and `asset-map:compile` run by hand, and a stale CSS leaves the new screens unstyled. (From GestConv+.)
 *
 * It does nothing in development (a plain `composer install`): `asset-map:compile` creates `public/assets/`, which freezes
 * AssetMapper in compiled mode and changes would stop showing. Nor in the Docker image or the binaries' build, which install with
 * `--no-scripts` and build on their own. It can be skipped with `ATICA_SKIP_ASSET_BUILD=1`.
 *
 * A failure does not break `composer install` (on a hosting that does not allow running processes, say): it warns and says what
 * to run by hand.
 *
 * Called from `composer.json` (`post-install-cmd` and `post-update-cmd`); it receives Composer's event, which is not a dependency
 * of the project, hence no type.
 */
final class ProductionAssets
{
    /** @return list<list<string>> the arguments of bin/console, in order: the CSS first, which the asset compiler picks up */
    public static function commands(): array
    {
        return [
            ['tailwind:build', '--minify'],
            ['asset-map:compile'],
        ];
    }

    public static function build(mixed $event = null): void
    {
        if (\is_object($event) && method_exists($event, 'isDevMode') && $event->isDevMode() === true) {
            return;
        }
        if (getenv('ATICA_SKIP_ASSET_BUILD') === '1') {
            return;
        }

        $projectDir = \dirname(__DIR__, 2);
        $php        = (new PhpExecutableFinder())->find();
        if ($php === false) {
            self::warn('No se encontró PHP para compilar los assets.');

            return;
        }

        fwrite(\STDOUT, "Compilando el CSS y los assets de producción…\n");
        foreach (self::commands() as $arguments) {
            $process = new Process([$php, $projectDir . '/bin/console', ...$arguments, '--env=prod', '--no-interaction'], $projectDir, ['APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
            $process->setTimeout(900);

            try {
                $process->run(static function (string $type, string $buffer): void {
                    fwrite($type === Process::ERR ? \STDERR : \STDOUT, $buffer);
                });
            } catch (\Throwable $e) {
                self::warn($e->getMessage());

                return;
            }

            if (!$process->isSuccessful()) {
                self::warn(\sprintf('`bin/console %s` terminó con error.', implode(' ', $arguments)));

                return;
            }
        }
    }

    private static function warn(string $reason): void
    {
        fwrite(\STDERR, "\nAVISO: no se pudieron compilar los assets automáticamente. {$reason}\n"
            . "Ejecuta a mano, antes de usar la aplicación:\n"
            . "    php bin/console tailwind:build --minify --env=prod\n"
            . "    php bin/console asset-map:compile --env=prod\n\n");
    }
}
