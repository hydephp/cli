<?php

declare(strict_types=1);

use Tests\Support\TemporaryProject;

/*
|--------------------------------------------------------------------------
| Proving the embedded framework is HydePHP v2
|--------------------------------------------------------------------------
|
| This branch embeds the released 2.x line. A version constant is part of that
| claim, and the build refuses anything that does not start with `2.`. These
| tests also assert behaviour that the unreleased v3 line changed, so a
| checkout of the wrong framework fails here even if its version string were
| edited to match.
|
*/

it('reports a 2.x framework version', function () {
    $this->boot(TemporaryProject::portable());

    expect($this->runCommand('info', ['--no-ansi' => true]))->toBe(0);

    expect(Hyde\Foundation\HydeKernel::VERSION)->toStartWith('2.')
        ->and($this->consoleOutput())->toContain(Hyde\Foundation\HydeKernel::VERSION.' (embedded)');
});

it('registers the rebuild command, which v2 still ships', function () {
    $this->boot(TemporaryProject::portable());

    expect(array_keys($this->registeredCommands()))->toContain('rebuild');
});

it('keeps the build options v2 retained as placeholders', function () {
    $this->boot(TemporaryProject::portable());

    $definition = $this->registeredCommands()['build']->getDefinition();

    expect($definition->hasOption('run-dev'))->toBeTrue()
        ->and($definition->hasOption('run-prod'))->toBeTrue();
});

it('does not render a v3 code-block label', function () {
    $path = TemporaryProject::portable(['_pages/index.md' => <<<'MD'
    # Index

    ```php title="app/Model.php"
    echo 'Hello World!';
    ```
    MD]);

    $this->boot($path);

    expect($this->runCommand('build'))->toBe(0);

    expect(file_get_contents($path.'/_site/index.html'))
        ->toContain('Hello World!')
        ->not->toContain('hyde-code-block-label');
});

it('leaves non-html files in the output directory', function () {
    $path = TemporaryProject::portable();

    TemporaryProject::write($path, [
        '_site/stray.txt' => "left over from an earlier build\n",
    ]);

    $this->boot($path);

    expect($this->runCommand('build'))->toBe(0);

    // v2 removes HTML and JSON, and the media directory. Anything else stays.
    expect($path.'/_site/index.html')->toBeFile()
        ->and($path.'/_site/stray.txt')->toBeFile();
});
