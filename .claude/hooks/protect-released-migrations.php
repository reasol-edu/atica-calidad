<?php

declare(strict_types=1);

/*
 * PreToolUse hook (Edit, Write): refuses to change a migration that a published version already includes.
 *
 * Restoring an old backup replays the migrations from scratch (skills/database.md), so one that shipped must never change.
 * «Published» = the file exists in the newest vX.Y.Z tag. A migration that is still only in local commits can be edited.
 * Exit code 2 blocks the tool call and shows stderr to the agent; any other failure lets it go ahead.
 */

$input = json_decode((string) stream_get_contents(\STDIN), true);
$file = is_array($input) ? ($input['tool_input']['file_path'] ?? null) : null;

if (!is_string($file) || 1 !== preg_match('~(?:^|/)(migrations/(?:mysql|postgresql|sqlite)/[^/]+\.php)$~', str_replace('\\', '/', $file), $match)) {
    exit(0);
}

$root = dirname(__DIR__, 2);
$tags = [];
exec(sprintf('git -C %s tag --list %s --sort=-v:refname', escapeshellarg($root), escapeshellarg('v*')), $tags);

// The newest tag has every migration that ever shipped, because none is ever deleted.
if ([] === $tags) {
    exit(0);
}

$output = [];
exec(sprintf('git -C %s cat-file -e %s 2>&1', escapeshellarg($root), escapeshellarg($tags[0].':'.$match[1])), $output, $status);

if (0 === $status) {
    fwrite(\STDERR, sprintf(
        "%s was published in %s: it must not change, because restoring an old backup runs it again. Add a new migration instead (skills/database.md).\n",
        $match[1],
        $tags[0],
    ));
    exit(2);
}

exit(0);
