#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Download the pinned Hyde stylesheet and verify it.
 *
 * build/runtime.json names the hyde/hyde release whose `_media/app.css` this
 * branch bundles, and the SHA-256 that file must hash to. Both native build
 * scripts run this, and so does the test suite, so a source checkout and a
 * release artifact carry the same bytes.
 *
 * Usage: php bin/fetch-stylesheet.php [destination]
 */

$root = dirname(__DIR__);
$config = json_decode((string) file_get_contents($root.'/build/runtime.json'), true);
$pin = is_array($config) ? ($config['stylesheet'] ?? null) : null;

if (! is_array($pin) || ! isset($pin['version'], $pin['url'], $pin['sha256'])) {
    fwrite(STDERR, "build/runtime.json has no stylesheet pin.\n");

    exit(1);
}

$destination = $argv[1] ?? $root.'/runtime/app.css';

if (is_file($destination) && hash_file('sha256', $destination) === $pin['sha256']) {
    fwrite(STDOUT, "Stylesheet {$pin['version']} verified\n");

    exit(0);
}

$directory = dirname($destination);

if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
    fwrite(STDERR, "Unable to create $directory\n");

    exit(1);
}

$temporary = $destination.'.download';
@unlink($temporary);

$process = proc_open(
    ['curl', '-fsSL', '--retry', '3', '-o', $temporary, $pin['url']],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);

if ($process === false) {
    fwrite(STDERR, "Unable to run curl to download the Hyde stylesheet.\n");

    exit(1);
}

fclose($pipes[1]);
$errors = (string) stream_get_contents($pipes[2]);
fclose($pipes[2]);
$status = proc_close($process);

if ($status !== 0 || ! is_file($temporary)) {
    @unlink($temporary);
    fwrite(STDERR, "Unable to download the Hyde {$pin['version']} stylesheet from {$pin['url']}.\n$errors");

    exit(1);
}

$actual = hash_file('sha256', $temporary);

if ($actual !== $pin['sha256']) {
    unlink($temporary);
    fwrite(STDERR, "The downloaded stylesheet does not match the checksum in build/runtime.json.\n");
    fwrite(STDERR, "  expected: {$pin['sha256']}\n");
    fwrite(STDERR, "  actual:   $actual\n");

    exit(1);
}

if (! rename($temporary, $destination)) {
    fwrite(STDERR, "Unable to move the stylesheet to $destination\n");

    exit(1);
}

fwrite(STDOUT, "Stylesheet {$pin['version']} downloaded and verified\n");
