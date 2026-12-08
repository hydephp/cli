<?php

declare(strict_types=1);

use Tests\Support\Executable;
use Tests\Support\TemporaryProject;

/*
|--------------------------------------------------------------------------
| Creating a Composer project from Packagist
|--------------------------------------------------------------------------
|
| `hyde new --composer` asks Packagist for `hyde/hyde` at this executable's
| major. These tests run the real executable and a real Composer install, on
| the Integration suite's scrubbed search path: no PHP and no Composer. The
| Composer that does the work is the one inside the executable.
|
| Only the absence of a built artifact skips the test. Creating the project
| needs the network, because the package it installs is the published v2 release.
|
*/

beforeEach(function () {
    if (Executable::path() === null) {
        $this->markTestSkipped(Executable::missingMessage());
    }
});

it('creates a published Hyde v2 project', function () {
    $workspace = TemporaryProject::directory('workspace');

    $result = Executable::run(
        ['new', 'my-site', '--composer', '--no-ansi', '--no-interaction'],
        $workspace,
    );

    expect($result['status'])->toBe(0)
        ->and($result['output'])
        ->toContain('Created a Hyde Composer project')
        ->toContain('Using the Composer bundled with this executable');

    $lock = json_decode((string) file_get_contents($workspace.'/my-site/composer.lock'), true);

    $packages = [];

    foreach ($lock['packages'] ?? [] as $package) {
        $packages[$package['name']] = $package;
    }

    expect($packages)->toHaveKey('hyde/framework')
        ->and($packages['hyde/framework']['version'])->toStartWith('v2.')
        ->and($packages['hyde/framework']['dist']['type'])->not->toBe('path');
});

it('builds the created Hyde v2 project', function () {
    $workspace = TemporaryProject::directory('workspace');

    Executable::run(
        ['new', 'my-site', '--composer', '--no-ansi', '--no-interaction'],
        $workspace,
    );

    $result = Executable::run(['build', '--no-ansi'], $workspace.'/my-site');

    expect($result['status'])->toBe(0)
        ->and($workspace.'/my-site/_site/index.html')->toBeFile();
});
