<?php

use App\Commands\SelfUpdateCommand;
use Tests\Support\TemporaryProject;
use Illuminate\Container\Container;
use App\Commands\Internal\Support\GitHubReleaseData;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Formatter\OutputFormatterInterface;

$versions = [
    ['1.2.3', ['major' => 1, 'minor' => 2, 'patch' => 3]],
    ['2.5.0', ['major' => 2, 'minor' => 5, 'patch' => 0]],
    ['0.0.1', ['major' => 0, 'minor' => 0, 'patch' => 1]],
];

afterEach(function () {
    Mockery::close();
    Container::setInstance();
});

it('parses the version correctly', function ($input, $expectedOutput) {
    expect((new InspectableSelfUpdateCommand())->parseVersion($input))->toBe($expectedOutput);
})->with($versions);

it('returns an array with integer values', function ($input, $expectedOutput) {
    $result = (new InspectableSelfUpdateCommand())->parseVersion($input);

    expect($result)->toEqual($expectedOutput)
        ->and($result['major'])->toBeInt()
        ->and($result['minor'])->toBeInt()
        ->and($result['patch'])->toBeInt();
})->with($versions);

it('correctly compares versions', function ($currentVersion, $latestVersion, $expectedResult) {
    $class = new InspectableSelfUpdateCommand();

    $result = $class->compareVersions($class->parseVersion($currentVersion), $class->parseVersion($latestVersion));

    expect($result)->toBe($class->constants($expectedResult));
})->with([
    ['1.2.3', '1.2.3', 'STATE_UP_TO_DATE'],
    ['1.2.3', '2.0.0', 'STATE_BEHIND'],
    ['2.0.0', '1.2.3', 'STATE_AHEAD'],
]);

it('returns the correct application path', function () {
    $class = new InspectableSelfUpdateCommand();
    $result = $class->findApplicationPath();

    // Assertions for the application path
    expect($result)->toBeString()
        ->and($result)->not->toBeEmpty()
        ->and(file_exists($result))->toBeTrue();
});

test('get debug environment', function () {
    $class = new InspectableSelfUpdateCommand();
    $result = $class->getDebugEnvironment();

    expect($result)->toBeString()
        ->and($result)->not->toBeEmpty()
        ->and($result)->toContain('Application version: v')
        ->and($result)->toContain('PHP version:         v')
        ->and($result)->toContain('Operating system:    ');
});

test('createIssueTemplateLink method builds issue URL', function () {
    mockContainerPath('foo');
    $class = new InspectableSelfUpdateCommand();
    $exception = new RuntimeException('Error message');

    $result = $class->createIssueTemplateLink($exception);

    expect($result)->toBeString()
        ->toStartWith('https://github.com/hydephp/cli/issues/new?title=')
        ->toContain(urlencode('Error while self-updating the application'))
        ->toContain(urlencode($class->stripPersonalInformation($class->getIssueMarkdown($exception))));
});

it('strips personal information from markdown', function () {
    $user = getenv('USER') ?: getenv('USERNAME') ?: 'user';
    mockContainerPath("/home/$user/project");

    $class = new InspectableSelfUpdateCommand();
    $markdown = "Error occurred in /home/$user/project".DIRECTORY_SEPARATOR."file.php\nStack trace:\n/home/$user/project".DIRECTORY_SEPARATOR.'file.php:10';

    $result = $class->stripPersonalInformation($markdown);

    expect($result)->toBeString()
        ->and($result)->not->toContain($user)
        ->and($result)->not->toContain(base_path().DIRECTORY_SEPARATOR)
        ->and($result)->toContain('<USERNAME>');
});

it('strips personal and path information from markdown', function () {
    mockContainerPath('/home/foo/project');

    $class = new InspectableSelfUpdateCommand();
    $markdown = 'Error occurred in /home/foo/project'.DIRECTORY_SEPARATOR."file.php\nStack trace:\n/home/foo/project".DIRECTORY_SEPARATOR.'file.php:10';

    $result = $class->stripPersonalInformation($markdown);

    expect($result)->toBeString()
        ->and($result)->not->toContain('/home/foo/project')
        ->and($result)->not->toContain(base_path())
        ->and($result)->toContain('<project>');
});

it('strips a project path however the platform spells its separators', function () {
    // The project root is canonical (`C:/projects/site`), while a Windows stack trace is
    // not (`C:\projects\site\app\...`). Redacting only the spelling the root happens
    // to be in would publish every absolute path in the trace verbatim.
    mockContainerPath('C:/projects/site');

    $class = new InspectableSelfUpdateCommand();

    $result = $class->stripPersonalInformation(implode("\n", [
        'Error occurred in C:\\projects\\site\\app\\file.php',
        'Stack trace:',
        'C:/projects/site/app/file.php:10',
        // And what `base_path().DIRECTORY_SEPARATOR.$file` produces on Windows: the
        // canonical root, joined to the rest with the platform's own separator.
        'C:/projects/site\\app\\file.php:14',
    ]));

    expect($result)->not->toContain('C:\\projects\\site')
        ->and($result)->not->toContain('C:/projects/site')
        ->and($result)->toContain('<project>');
});

it('does not modify markdown without personal information', function () {
    mockContainerPath('/home/foo/project');

    $class = new InspectableSelfUpdateCommand();
    $markdown = 'No personal information present.';

    $result = $class->stripPersonalInformation($markdown);

    // Assertions
    expect($result)->toBe($markdown);
});

test('get issue markdown method', function () {
    $class = new InspectableSelfUpdateCommand();
    $exception = new RuntimeException('Error message');

    $result = $class->getIssueMarkdown($exception);

    expect($result)->toBeString()
        ->and($result)->toContain('Description')
        ->and($result)->toContain('Error message')
        ->and($result)->toContain('Stack trace')
        ->and($result)->toContain('Environment')
        ->and($result)->toContain('Context');
});

test('handle exception method with known error', function () {
    mockContainerPath('/home/foo/project');
    $class = new InspectableSelfUpdateCommand();
    $message = 'The application path is not writable. Please rerun the command with elevated privileges.';
    $exception = new RuntimeException($message, 0);

    $class->setProperty('output', Mockery::mock(OutputInterface::class, [
        'isVerbose' => false,
        'newLine' => null,
        'writeln' => null,
        'getFormatter' => Mockery::mock(OutputFormatterInterface::class, [
            'hasStyle' => false,
            'setStyle' => null,
        ]),
    ]));

    $class->output->shouldReceive('error')->once()->with($message);

    $class->handleException($exception);
});

test('handle exception method with unknown error', function () {
    mockContainerPath('/home/foo/project');
    $class = new InspectableSelfUpdateCommand();
    $exception = new RuntimeException('Error message');

    $class->setProperty('output', Mockery::mock(OutputInterface::class, [
        'isVerbose' => false,
        'newLine' => null,
        'writeln' => null,
        'getFormatter' => Mockery::mock(OutputFormatterInterface::class, [
            'hasStyle' => false,
            'setStyle' => null,
        ]),
    ]));

    $class->output->shouldReceive('error')->once()->with('Something went wrong while updating the application!');

    $class->handleException($exception);
});

test('handle exception method with unknown error throws when verbose', function () {
    mockContainerPath('/home/foo/project');
    $class = new InspectableSelfUpdateCommand();
    $exception = new RuntimeException('Error message');

    $class->setProperty('output', Mockery::mock(OutputInterface::class, [
        'isVerbose' => true,
        'newLine' => null,
        'writeln' => null,
        'getFormatter' => Mockery::mock(OutputFormatterInterface::class, [
            'hasStyle' => false,
            'setStyle' => null,
        ]),
    ]));

    $class->output->shouldReceive('error')->once()->with('Something went wrong while updating the application!');

    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Error message');

    $class->handleException($exception);
});

test('public key hash identifier', function () {
    $publicKey = (new InspectableSelfUpdateCommand())->publicKey();
    $identifier = strtoupper(substr(hash('sha256', $publicKey."\n"), 0, 40));

    // Expect to match https://trustservices.hydephp.com/certificates/EE5FC423177F61B096D768E3B3D3CA94C5435426.pem
    // See also mirror https://github.com/hydephp/certificates/tree/master/EE5FC423177F61B096D768E3B3D3CA94C5435426
    expect($identifier)->toBe('EE5FC423177F61B096D768E3B3D3CA94C5435426');
});

test('signature verification accepts a correctly signed artifact', function () {
    [$verifier, $directory] = signingFixture();

    expect($verifier->verify($directory.'/artifact', $directory.'/artifact.sig.bin'))->toBeTrue();
});

test('signature verification rejects an invalid signature', function () {
    [$verifier, $directory] = signingFixture();

    file_put_contents($directory.'/artifact.sig.bin', 'Invalid signature');

    expect($verifier->verify($directory.'/artifact', $directory.'/artifact.sig.bin'))->toBeFalse();
});

test('signature verification rejects an artifact that was tampered with after signing', function () {
    [$verifier, $directory] = signingFixture();

    file_put_contents($directory.'/artifact', 'Tampered payload');

    expect($verifier->verify($directory.'/artifact', $directory.'/artifact.sig.bin'))->toBeFalse();
});

test('signature verification rejects a signature made by a different key', function () {
    [$verifier, $directory] = signingFixture();

    [, $other] = signingFixture();

    copy($other.'/artifact.sig.bin', $directory.'/artifact.sig.bin');

    expect($verifier->verify($directory.'/artifact', $directory.'/artifact.sig.bin'))->toBeFalse();
});

test('get latest release information', function () {
    // Release selection only ever looks at this executable's own major, so the version
    // standing here is stated rather than inherited from the repository's.
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $class->setProperty('releaseResponse', json_encode([releaseFixture('v2.4.0')]));

    $result = (array) $class->getLatestReleaseInformationFromGitHub();

    expect($result)->toBeArray()
        ->and($result)->toHaveKeys(['tag', 'assets'])
        ->and($result['tag'])->toBe('v2.4.0')
        ->and($result['assets'])->toHaveKeys([
            'hyde-linux-x86_64', 'hyde-linux-arm64', 'hyde-macos-x86_64', 'hyde-macos-arm64', 'hyde-windows-x86_64.exe',
        ])
        ->and($result['assets'])->each->toHaveKeys(['name', 'url']);
});

test('every platform has a signature published alongside its artifact', function () {
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $class->setProperty('releaseResponse', json_encode([releaseFixture('v2.0.0')]));

    $release = $class->getLatestReleaseInformationFromGitHub();

    foreach (App\Launcher\Platform::assetMap() as $slug => $asset) {
        $platform = platformFor($slug);

        expect($release->getAsset($platform->releaseAsset())->name)->toBe($asset)
            ->and($release->getAsset($platform->opensslSignatureAsset())->name)->toBe($asset.'.sig.bin');
    }
});

/**
 * Build a real RSA key pair and sign a file with it.
 *
 * This exercises the verification logic itself rather than a signature made by the
 * release key, which cannot be reproduced here. The identifier of the shipped
 * public key is pinned by its own test above.
 *
 * @return array{0: App\Support\SignatureVerifier, 1: string}
 */
function signingFixture(): array
{
    $directory = Tests\Support\TemporaryProject::directory('signing');

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);

    openssl_pkey_export($key, $private);

    $public = openssl_pkey_get_details($key)['key'];

    file_put_contents($directory.'/artifact', 'The artifact that would be downloaded.');

    openssl_sign(file_get_contents($directory.'/artifact'), $signature, $private, OPENSSL_ALGO_SHA512);

    file_put_contents($directory.'/artifact.sig.bin', $signature);

    return [new App\Support\SignatureVerifier($public), $directory];
}

/** Build a Platform instance for a canonical slug, so the asset map can be asserted end to end. */
function platformFor(string $slug): App\Launcher\Platform
{
    return match ($slug) {
        'linux-x86_64' => new App\Launcher\Platform('Linux', 'x86_64'),
        'linux-arm64' => new App\Launcher\Platform('Linux', 'aarch64'),
        'macos-x86_64' => new App\Launcher\Platform('Darwin', 'x86_64'),
        'macos-arm64' => new App\Launcher\Platform('Darwin', 'arm64'),
        'windows-x86_64' => new App\Launcher\Platform('Windows', 'AMD64'),
    };
}

test('print newline if verbose when verbose', function () {
    $class = new InspectableSelfUpdateCommand();
    $class->setProperty('output', Mockery::mock(OutputInterface::class));
    $class->output->shouldReceive('isVerbose')->andReturnTrue();
    $class->output->shouldReceive('writeln')->once()->with('');

    $class->printNewlineIfVerbose();
});

test('print newline if verbose when not verbose', function () {
    $class = new InspectableSelfUpdateCommand();
    $class->setProperty('output', Mockery::mock(OutputInterface::class));
    $class->output->shouldReceive('isVerbose')->andReturnFalse();
    $class->output->shouldNotReceive('writeln');

    $class->printNewlineIfVerbose();
});

test('debug helper prints debug when verbose', function () {
    $class = new InspectableSelfUpdateCommand();
    $class->setProperty('output', Mockery::mock(OutputInterface::class));
    $class->output->shouldReceive('isVerbose')->andReturnTrue();
    $class->output->shouldReceive('writeln')->once()->with('<fg=gray>DEBUG:</> Debug message');

    $class->debug('Debug message');
});

test('debug helper does not print debug when not verbose', function () {
    $class = new InspectableSelfUpdateCommand();
    $class->setProperty('output', Mockery::mock(OutputInterface::class));
    $class->output->shouldReceive('isVerbose')->andReturnFalse();
    $class->output->shouldNotReceive('writeln');

    $class->debug('Debug message');
});

it('reads the installed version from the application when nothing is stubbed', function () {
    $class = new InspectableSelfUpdateCommand();

    expect($class->getAppVersion())->toBe('v'.App\Application::APP_VERSION)
        ->and($class->applicationMajor())->toBe((int) explode('.', App\Application::APP_VERSION)[0]);
});

it('answers with the stubbed installed version, major included', function () {
    // Both the version and the major must follow the stub. They used to be read from
    // the constant separately, so a stub could be honoured by one and ignored by
    // the other, and a release-selection test would silently test nothing.
    $class = new InspectableSelfUpdateCommand('3.4.5');

    expect($class->getAppVersion())->toBe('v3.4.5')
        ->and($class->applicationMajor())->toBe(3);
});

// The releases a given executable will and will not install are a function of the
// version it is standing on, so each of these states which version that is.

it('finds a same-major update and leaves a newer major alone', function () {
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $releases = [
        releaseFixture('v3.1.0'),
        releaseFixture('v2.1.0'),
        releaseFixture('v2.0.0'),
        releaseFixture('v2.2.0', prerelease: true),
    ];

    $chosen = $class->chooseRelease($releases);

    expect($chosen['tag_name'])->toBe('v2.1.0')
        ->and($class->compareVersions(
            $class->parseVersion($class->getAppVersion()),
            $class->parseVersion($chosen['tag_name']),
        ))->toBe($class->constants('STATE_BEHIND'))
        ->and($class->newerMajorNotice($releases))
        ->toBe('HydeCLI 3.1.0 is available. This executable only updates within 2.x. Install it from https://github.com/hydephp/cli/releases/tag/v3.1.0');
});

it('reports the current release when this major is already current', function () {
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $releases = [
        releaseFixture('v2.0.0'),
        releaseFixture('v0.12.1'),
    ];

    $chosen = $class->chooseRelease($releases);

    expect($chosen['tag_name'])->toBe('v2.0.0')
        ->and($class->compareVersions(
            $class->parseVersion($class->getAppVersion()),
            $class->parseVersion($chosen['tag_name']),
        ))->toBe($class->constants('STATE_UP_TO_DATE'))
        ->and($class->newerMajorNotice($releases))->toBeNull();
});

it('runs the version check when the install path contains a space', function () {
    $directory = TemporaryProject::directory('My Site');
    $executable = $directory.'/hyde';

    file_put_contents($executable, "#!/bin/sh\nexit 0\n");
    chmod($executable, 0755);

    $command = new InspectableSelfUpdateCommand();
    $command->setProperty('applicationPath', $executable);

    $command->printNewApplicationVersion();
})->throwsNoExceptions()->skipOnWindows();

it('fails the update when the replaced executable does not start', function () {
    $directory = TemporaryProject::directory('update');
    $executable = $directory.'/hyde';

    file_put_contents($executable, "#!/bin/sh\nexit 9\n");
    chmod($executable, 0755);

    $command = new InspectableSelfUpdateCommand();
    $command->setProperty('applicationPath', $executable);

    expect(fn () => $command->printNewApplicationVersion())
        ->toThrow(RuntimeException::class, 'exited with status 9');
})->skipOnWindows();

it('ignores a newer major when nothing newer exists on this major', function () {
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $releases = [
        releaseFixture('v3.0.0'),
        releaseFixture('v2.0.0'),
        releaseFixture('v3.1.0', draft: true),
    ];

    $chosen = $class->chooseRelease($releases);

    expect($chosen['tag_name'])->toBe('v2.0.0')
        ->and($class->newerMajorNotice($releases))
        ->toContain('HydeCLI 3.0.0 is available')
        ->toContain('https://github.com/hydephp/cli/releases/tag/v3.0.0')
        ->not->toContain('3.1.0');
});

it('does not install anything when the only releases of this major are prereleases', function () {
    $class = new InspectableSelfUpdateCommand('2.0.0');
    $releases = [
        releaseFixture('v2.1.0', prerelease: true),
        releaseFixture('v2.0.0-rc.1', prerelease: true),
    ];

    expect($class->chooseRelease($releases))->toBeNull()
        ->and($class->newerMajorNotice($releases))->toBeNull();
});

function releaseFixture(string $tag, bool $prerelease = false, bool $draft = false): array
{
    $release = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/general/github-release-api-response.json'), true);
    $release['tag_name'] = $tag;
    $release['prerelease'] = $prerelease;
    $release['draft'] = $draft;

    return $release;
}

/**
 * @noinspection PhpIllegalPsrClassPathInspection
 *
 * @method GitHubReleaseData getLatestReleaseInformationFromGitHub()
 * @method array releaseList()
 * @method array|null chooseRelease(array $releases)
 * @method string|null newerMajorNotice(array $releases)
 * @method string getUserAgent()
 * @method array parseVersion(string $semver)
 * @method string getAppVersion()
 * @method int applicationMajor()
 * @method int compareVersions(array $currentVersion, array $latestVersion)
 * @method string findApplicationPath()
 * @method void printVersionStateInformation(int $state)
 * @method void updateDirectly()
 * @method void downloadFile(string $url, string $destination)
 * @method bool verifySignature(string $phar, string $signature)
 * @method void replaceApplication(string $downloadedFile)
 * @method void moveFile(string $downloadedFile, string $applicationPath)
 * @method void printNewApplicationVersion()
 * @method void debug(string $message)
 * @method void printNewlineIfVerbose()
 * @method void handleException(Throwable $exception)
 * @method string createIssueTemplateLink(Throwable $exception)
 * @method string buildUrl(string $url, array $params)
 * @method string getDebugEnvironment()
 * @method string getIssueMarkdown(Throwable $exception)
 * @method string stripPersonalInformation(string $markdown)
 * @method string publicKey()
 */
class InspectableSelfUpdateCommand extends SelfUpdateCommand
{
    public $output;

    /**
     * The installed version to answer with, in place of `Application::APP_VERSION`.
     *
     * A release-selection test states which version it is standing on; it must not
     * inherit whatever version this repository happens to be on, or publishing a
     * release breaks the suite that was supposed to vouch for it.
     */
    private ?string $installedVersion;

    public function __construct(?string $installedVersion = null)
    {
        parent::__construct();

        $this->installedVersion = $installedVersion;
        $this->releaseResponse = file_get_contents(__DIR__.'/../Fixtures/general/github-release-api-response.json');
    }

    protected function getAppVersion(): string
    {
        // `applicationMajor()` reads the installed version through this method, so
        // overriding it here is enough to stub both consistently.
        return $this->installedVersion === null
            ? parent::getAppVersion()
            : 'v'.ltrim($this->installedVersion, 'v');
    }

    public function property(string $property): mixed
    {
        return $this->$property;
    }

    public function __call($method, $parameters)
    {
        if (! method_exists($this, $method)) {
            throw new BadMethodCallException("Method [$method] does not exist.");
        }

        return $this->$method(...$parameters);
    }

    public function constants(string $constant): mixed
    {
        return constant("self::$constant");
    }

    public function setProperty(string $property, mixed $value): void
    {
        $this->$property = $value;
    }
}

function mockContainerPath(string $path): void
{
    $mock = Mockery::mock(Container::class);
    $mock->shouldReceive('basePath')->andReturn($path);
    Container::setInstance($mock);
}
