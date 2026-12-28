<?php

declare(strict_types=1);

/*
 * PostToolUse hook (Edit, Write): checks the syntax of the file just edited, and only that file.
 *
 * PHPStan and PHPUnit are not run here (they take too long for every edit): run them before considering a task done.
 * Exit code 2 shows stderr to the agent, which can then fix the file.
 */

$input = json_decode((string) stream_get_contents(\STDIN), true);
$file = is_array($input) ? ($input['tool_input']['file_path'] ?? null) : null;
$root = dirname(__DIR__, 2);

if (!is_string($file) || !is_file($file) || !str_starts_with((string) realpath($file), realpath($root).\DIRECTORY_SEPARATOR)) {
    exit(0);
}

$path = str_replace('\\', '/', substr((string) realpath($file), strlen((string) realpath($root)) + 1));
if (1 === preg_match('~^(?:vendor|var|node_modules|assets/vendor)/~', $path)) {
    exit(0);
}

$console = is_file($root.'/vendor/autoload_runtime.php') ? [\PHP_BINARY, $root.'/bin/console'] : null;
$command = match (true) {
    str_ends_with($path, '.php') => [\PHP_BINARY, '-l', $file],
    str_ends_with($path, '.sh') => ['bash', '-n', $file],
    null !== $console && str_starts_with($path, 'templates/') && str_ends_with($path, '.twig') => [...$console, 'lint:twig', $file],
    null !== $console && 1 === preg_match('~^(?:config|translations)/.+\.yaml$~', $path) => [...$console, 'lint:yaml', $file],
    default => null,
};

if (null === $command) {
    exit(0);
}

$output = [];
exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $status);

if (0 !== $status) {
    fwrite(\STDERR, sprintf("The syntax check of %s failed:\n%s\n", $path, implode("\n", array_slice($output, 0, 40))));
    exit(2);
}

exit(0);
