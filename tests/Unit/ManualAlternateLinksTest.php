<?php

declare(strict_types=1);

it('points the standalone HTML manual alternate format links at the online versions', function () {
    $template = file_get_contents(__DIR__.'/../../bin/build-manual.php');
    $html = file_get_contents(__DIR__.'/../../docs/manual/manual.html');

    foreach ([$template, $html] as $source) {
        expect($source)
            ->toContain('href="https://hydephp.github.io/cli/manual.xml"')
            ->toContain('href="https://hydephp.github.io/cli/manual.md"')
            ->not->toContain('href="manual.xml"')
            ->not->toContain('href="manual.md"');
    }
});

it('keeps the standalone HTML manual self-contained so a downloaded copy still works offline', function () {
    $template = file_get_contents(__DIR__.'/../../bin/build-manual.php');
    $html = file_get_contents(__DIR__.'/../../docs/manual/manual.html');

    foreach ([$template, $html] as $source) {
        expect($source)
            ->toContain('<meta name="viewport" content="width=device-width, initial-scale=1">')
            ->toContain('download="hydephp-manual.html"')
            ->not->toContain('<link rel="stylesheet"')
            ->not->toContain('<script src=');
    }
});
