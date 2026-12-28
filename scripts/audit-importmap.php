<?php

declare(strict_types=1);

/**
 * Security advisories of the JavaScript packages of importmap.php: `importmap:audit`, made to be trusted in the CI and before a release.
 * It runs that very command, with what it lacks:
 *
 *  - it tells «there are advisories» (exit code 1) from «it could not be checked» (2: network, GitHub not answering, too many
 *    requests), which the command mixes up. Neither passes.
 *  - it tries again a few times, for a passing cut.
 *  - it signs the request with GITHUB_TOKEN when there is one: without it GitHub allows 60 an hour per address, and the machines of the
 *    CI share theirs.
 *
 * It does not start the application: no database, no .env. Usage: php scripts/audit-importmap.php
 */

use Symfony\Component\AssetMapper\Command\ImportMapAuditCommand;
use Symfony\Component\AssetMapper\ImportMap\ImportMapAuditor;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\AssetMapper\ImportMap\ImportMapEntry;
use Symfony\Component\AssetMapper\ImportMap\RemotePackageStorage;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\HttpClient\HttpClient;

const NOT_CHECKED = 2;
const WAITS       = [5, 20]; // seconds before the second and the third try

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$annotate = static function (string $message): void {
    fwrite(\STDERR, (getenv('GITHUB_ACTIONS') === 'true' ? '::error::' : '') . $message . "\n");
};

$reader = new ImportMapConfigReader($root . '/importmap.php', new RemotePackageStorage($root . '/assets/vendor'));
$remote = array_filter(iterator_to_array($reader->getEntries(), false), static fn (ImportMapEntry $entry): bool => $entry->isRemotePackage());
if ($remote === []) {
    $annotate('importmap.php no tiene paquetes que comprobar: ¿ha cambiado de sitio o de formato?');
    exit(NOT_CHECKED);
}

$options = ['timeout' => 20, 'max_duration' => 40];
$token   = (string) getenv('GITHUB_TOKEN');
if ($token !== '') {
    $options['auth_bearer'] = $token;
}
$command = new ImportMapAuditCommand(new ImportMapAuditor($reader, HttpClient::create($options)));

for ($try = 0; ; ++$try) {
    try {
        $status = $command->run(new ArrayInput([]), new ConsoleOutput());
        if ($status !== 0) {
            $annotate('Hay avisos de seguridad en los paquetes de JavaScript de importmap.php.');
        }
        exit($status === 0 ? 0 : 1);
    } catch (Throwable $e) {
        // The address of the request names every package: only the beginning of the message says something.
        $reason = mb_strimwidth(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 160, '…');
        if (!isset(WAITS[$try])) {
            $annotate('No se han podido comprobar los paquetes de JavaScript, y no se da por bueno: ' . $reason);
            exit(NOT_CHECKED);
        }
        fwrite(\STDERR, sprintf("Intento %d fallido (%s). Se repite en %d s.\n", $try + 1, $reason, WAITS[$try]));
        sleep(WAITS[$try]);
    }
}
