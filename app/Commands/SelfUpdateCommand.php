<?php

/** @noinspection PhpComposerExtensionStubsInspection as we have our own extension check */

declare(strict_types=1);

namespace App\Commands;

use Throwable;
use App\Application;
use App\Launcher\Platform;
use App\Launcher\Subprocess;
use App\Support\SignatureVerifier;
use RuntimeException;
use Illuminate\Support\Str;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use App\Commands\Internal\Support\GitHubReleaseData;
use App\Commands\Internal\ReportsSelfUpdateCommandIssues;

use function chmod;
use function ltrim;
use function umask;
use function config;
use function filled;
use function rename;
use function defined;
use function dirname;
use function explode;
use function implode;
use function sprintf;
use function tempnam;
use function in_array;
use function array_map;
use function is_writable;
use function json_decode;
use function str_contains;
use function array_combine;
use function clearstatcache;
use function escapeshellarg;
use function openssl_verify;
use function extension_loaded;
use function sys_get_temp_dir;
use function file_get_contents;
use function gc_collect_cycles;
use function get_included_files;
use function openssl_pkey_get_public;

/**
 *
 * @internal This command should not be accessed from the code as it may change significantly.
 *
 * @link https://github.com/composer/composer/blob/main/src/Composer/Command/SelfUpdateCommand.php contains some code we can probably use
 */
class SelfUpdateCommand extends Command
{
    use ReportsSelfUpdateCommandIssues;

    /** @var string */
    protected $signature = 'self-update {--check : Check for a new version without updating}';

    /** @var string */
    protected $description = 'Update the Hyde executable to the latest version.';

    protected const STATE_BEHIND = 1;
    protected const STATE_UP_TO_DATE = 2;
    protected const STATE_AHEAD = 3;

    protected const STRATEGY_DIRECT = 'direct';
    protected const STRATEGY_COMPOSER = 'composer';

    protected const COMPOSER_COMMAND = 'composer global require hyde/cli';

    /** The latest release information from the GitHub API. */
    protected GitHubReleaseData $release;

    /**
     * @var string The path to the application executable
     *
     * @example Generally /user/bin/hyde, /usr/local/bin/hyde, /home/<User>/.config/composer/vendor/bin/hyde, or C:\Users\<User>\AppData\Roaming\Composer\vendor\bin\hyde
     */
    protected string $applicationPath;

    /** @internal Mocking hook for unit tests */
    protected ?string $releaseResponse = null;

    public function handle(): int
    {
        try {
            if ($this->output->isVerbose()) {
                $this->info("Checking for a new version...\n");
            } else {
                $this->output->write('<info>Checking for updates...</info> ');
            }

            $this->applicationPath = $this->findApplicationPath();
            $this->debug("Application path: $this->applicationPath");

            $strategy = $this->determineUpdateStrategy();

            $this->debug('Update strategy: '.($strategy === self::STRATEGY_COMPOSER ? 'Composer' : 'Direct download'));

            $this->debug('Getting the latest release information from GitHub...');
            $this->release = $this->getLatestReleaseInformationFromGitHub();

            $currentVersion = $this->parseVersion($this->getAppVersion());
            $this->debug('Current version: v'.implode('.', $currentVersion));

            $latestVersion = $this->parseVersion($this->release->tag);
            $this->debug('Latest version: v'.implode('.', $latestVersion));

            $this->printNewlineIfVerbose();

            $state = $this->compareVersions($currentVersion, $latestVersion);
            $this->printVersionStateInformation($state);

            if ($this->option('check')) {
                return Command::SUCCESS;
            }

            if ($state !== self::STATE_BEHIND) {
                return Command::SUCCESS;
            }

            $this->info('Updating to the latest version...');

            $this->updateApplication($strategy);

            $this->printNewlineIfVerbose();

            // The replacement has already happened. Success is reported only once the
            // installed file actually starts, so a broken check cannot exit 0.
            $this->printNewApplicationVersion();

            $this->info('The application has been updated successfully.');

            // Now we can exit the application, we do this manually to avoid issues when Laravel tries to clean up the application
            $this->exit(0);
        } catch (Throwable $exception) {
            return $this->handleException($exception);
        }

        return Command::SUCCESS;
    }

    protected function getLatestReleaseInformationFromGitHub(): GitHubReleaseData
    {
        /** @see tests/Fixtures/general/github-release-api-response.json */
        $data = json_decode($this->releaseResponse ?? $this->makeGitHubApiResponse(), true);

        return new GitHubReleaseData($data);
    }

    protected function makeGitHubApiResponse(): string
    {
        return Http::withHeaders([
            'User-Agent' => $this->getUserAgent(),
            'Accept' => 'application/vnd.github.v3+json',
        ])->get('https://api.github.com/repos/hydephp/cli/releases/latest')->body();
    }

    protected function getUserAgent(): string
    {
        return sprintf('HydePHP CLI updater %s (github.com/hydephp/cli)', $this->getAppVersion());
    }

    /** @return array{major: int, minor: int, patch: int} */
    protected function parseVersion(string $semver): array
    {
        return array_combine(['major', 'minor', 'patch'],
            array_map('intval', explode('.', ltrim($semver, 'v')))
        );
    }

    protected function getAppVersion(): string
    {
        return 'v'.Application::APP_VERSION;
    }

    /** @return self::STATE_* */
    protected function compareVersions(array $currentVersion, array $latestVersion): int
    {
        if ($currentVersion === $latestVersion) {
            return self::STATE_UP_TO_DATE;
        }

        if ($currentVersion < $latestVersion) {
            return self::STATE_BEHIND;
        }

        return self::STATE_AHEAD;
    }

    /** The platform this executable is running on, which determines which release asset to fetch. */
    protected function platform(): Platform
    {
        return Platform::current();
    }

    protected function findApplicationPath(): string
    {
        // Get the full path to the application executable file

        return get_included_files()[0]; // Could also try realpath($_SERVER['argv'][0]) (used by Composer)
    }

    /** @param  self::STATE_*  $state */
    protected function printVersionStateInformation(int $state): void
    {
        $message = match ($state) {
            self::STATE_BEHIND => 'A new version is available',
            self::STATE_UP_TO_DATE => 'You are already using the latest version',
            self::STATE_AHEAD => 'You are using a development version',
        };

        $suffix = match ($state) {
            self::STATE_BEHIND => sprintf('(<comment>%s</comment> <fg=gray>-></> <comment>%s</comment>)', $this->getAppVersion(), $this->release->tag),
            self::STATE_UP_TO_DATE => sprintf('(<comment>%s</comment>)', $this->release->tag),
            self::STATE_AHEAD => sprintf('(<comment>%s</comment>)', $this->getAppVersion()),
        };

        $this->line("<info>$message</info> $suffix");
    }

    /** @param  self::STRATEGY_*  $strategy */
    protected function updateApplication(string $strategy): void
    {
        $this->printNewlineIfVerbose();
        $this->debug('Updating the application...');

        match ($strategy) {
            self::STRATEGY_DIRECT => $this->updateDirectly(),
            self::STRATEGY_COMPOSER => $this->updateViaComposer(),
        };
    }

    /** @return self::STRATEGY_* */
    protected function determineUpdateStrategy(): string
    {
        // Check if the application is installed via Composer
        if (Str::contains($this->applicationPath, 'composer', true)) {
            return self::STRATEGY_COMPOSER;
        }

        return self::STRATEGY_DIRECT;
    }

    protected function updateDirectly(): void
    {
        // Check that the executable path is writable
        if (! is_writable($this->applicationPath)) {
            throw new RuntimeException('The application path is not writable. Please rerun the command with elevated privileges.');
        }

        // Check that the Curl extension is available
        if (! extension_loaded('curl')) {
            throw new RuntimeException('The Curl extension is required to use the self-update command.');
        }

        $platform = $this->platform();
        $asset = $platform->releaseAsset();

        $this->debug("Downloading the latest version for {$platform->slug()} ($asset)...");

        $tempPath = tempnam(sys_get_temp_dir(), 'hyde');

        // Download the release artifact built for this platform
        $binary = $tempPath.'.download';
        $this->downloadFile($this->release->getAsset($asset)->url, $binary);

        if (! extension_loaded('openssl') || config('app.openssl_verify') === false) {
            $this->warn('Skipping signature verification as the OpenSSL extension is not available.');
        } else {
            $this->performSignatureValidation($tempPath, $binary, $platform);
        }

        // Make the downloaded file executable
        chmod($binary, 0755);

        // Replace the current application with the downloaded one
        $this->replaceApplication($binary);
    }

    protected function downloadFile(string $url, string $destination): void
    {
        $this->debug("Downloading $url to $destination");

        Http::withHeaders([
            'User-Agent' => $this->getUserAgent(),
        ])->sink($destination)->get($url)->throw();
    }

    /**
     * Perform the signature validation of the downloaded file.
     *
     * @param  string  $tempPath The path to the temporary file
     * @param  string  $binary The path to the downloaded executable
     *
     * @throws RuntimeException If the signature is invalid
     */
    protected function performSignatureValidation(string $tempPath, string $binary, Platform $platform): void
    {
        $signature = $tempPath.'.sig';
        $this->downloadFile($this->release->getAsset($platform->opensslSignatureAsset())->url, $signature);

        $this->debug('Verifying the signature...');
        $isValid = $this->verifySignature($binary, $signature);

        if ($isValid) {
            $this->debug('Signature is valid!');
        } else {
            throw new RuntimeException('The signature is invalid! The downloaded file may be corrupted or tampered with.');
        }
    }

    /**
     * Verify the signature of the downloaded file against the public embedded public key.
     *
     * @param  string  $binary The path to the downloaded executable
     * @param  string  $signature The path to the downloaded signature file
     * @return bool Whether the signature is valid, true if it is, false otherwise
     *
     * @throws RuntimeException If the public key could not be loaded or the needed algorithm is missing.
     */
    protected function verifySignature(string $binary, string $signature): bool
    {
        return (new SignatureVerifier(self::publicKey()))->verify($binary, $signature);
    }

    protected function replaceApplication(string $downloadedFile): void
    {
        $this->debug("Moving file $downloadedFile to $this->applicationPath");

        // Replace the current application with the downloaded one
        try {
            // This might give Permission denied if we can't write to the bin path (might need sudo)
            $this->moveFile($downloadedFile, $this->applicationPath);
        } catch (Throwable $exception) {
            // Check if it is a permission issue
            if (Str::containsAll($exception->getMessage(), ['rename', 'Permission denied'])) {
                throw new RuntimeException('The application path is not writable. Please rerun the command with elevated privileges (e.g. using sudo).', 126, $exception);
            }

            // Unknown error, rethrow the exception
            throw $exception;
        }
    }

    protected function moveFile(string $downloadedFile, string $applicationPath): void
    {
        clearstatcache(true, $applicationPath);

        // Fix permissions on the downloaded file as `tempnam()` creates it with 0600
        chmod($downloadedFile, 0777 - umask()); // Using the same permissions as Laravel

        rename($downloadedFile, $applicationPath);

        // Release the file handle
        clearstatcache(true, $applicationPath);
        gc_collect_cycles(); // Force the lock to be released
    }

    protected function updateViaComposer(): void
    {
        // Check if the application path is writable
        if (! is_writable($this->applicationPath)) {
            throw new RuntimeException('The application path is not writable. Please rerun the command with elevated privileges.');
        }

        // Check if the directory is writable
        if (! is_writable(dirname($this->applicationPath))) {
            throw new RuntimeException('The application path is not writable. Please rerun the command with elevated privileges.');
        }

        $this->debug('Updating via Composer...');

        [$exitCode, $output] = $this->runComposerProcess();

        if ($exitCode !== 0) {
            $this->error('The Composer command failed with exit code '.$exitCode);
        }

        if (str_contains(implode("\n", $output), 'Failed to open stream: Permission denied')) {
            $this->error('The application path is not writable. Please rerun the command with elevated privileges.');
            $this->info('You can also try copying the command below and running it manually:');
            $this->warn(self::COMPOSER_COMMAND);
        }

        if ($exitCode !== 0) {
            $this->exit($exitCode);
        }
    }

    /** @return array{0: int, 1: array<string>} */
    protected function runComposerProcess(): array
    {
        $command = self::COMPOSER_COMMAND;

        if (PHP_OS_FAMILY === 'Windows') {
            // We need to exit here so we can release the binary as Composer can't modify it when we are using it
            $this->exit($this->runComposerWindowsProcess());
        }

        $output = [];
        $process = Process::timeout(30);

        $result = $process->run($command, function (string $type, string $buffer) use (&$output): void {
            // $this->output->writeln('<fg=gray> > '.trim($buffer).'</>');
            $output[] = $buffer;
        });

        return [$result->exitCode(), $output];
    }

    protected function runComposerWindowsProcess(): int
    {
        $command = self::COMPOSER_COMMAND;

        // We need to run Composer as an administrator on Windows, so we use PowerShell to request a UAC prompt if needed.
        $powerShell = sprintf("Start-Process -Verb RunAs powershell -ArgumentList '-Command %s'", escapeshellarg($command));
        $command = 'powershell -Command "'.$powerShell.'"';
        $this->debug("Running command: $command");

        $result = Process::run($command);

        $exitCode = $result->exitCode();

        if ($exitCode !== 0) {
            $this->error('The Composer command failed with exit code '.$exitCode);
            $this->output->writeln($result->errorOutput());
        } else {
            $this->info('The installation will continue in a new window as you may need to provide administrator permissions.');
        }

        return $exitCode;
    }

    /**
     * Run the installed executable and require it to start.
     *
     * The path is an argument, not a shell string: an install location with a space
     * or a shell metacharacter has to reach the program intact. The command used to
     * interpolate the path into `passthru()` and ignore the status, after success had
     * already been announced.
     *
     * @throws RuntimeException If the installed file cannot be started or exits non-zero.
     */
    protected function printNewApplicationVersion(): void
    {
        // The kernel can still hand back the previous inode for a moment after a
        // direct replacement, so this check can print the old version. {@see https://github.com/hydephp/cli/issues/97}
        $status = Subprocess::run(
            [$this->applicationPath, '--version', '--ansi'],
            failure: "Unable to start the updated executable at {$this->applicationPath}."
        );

        if ($status !== 0) {
            throw new RuntimeException(<<<TEXT
            The executable at {$this->applicationPath} was replaced, but it exited with status {$status} when asked for its version.

            Run it directly to see why.
            TEXT);
        }
    }

    protected function debug(string $message): void
    {
        if ($this->output->isVerbose()) {
            if (filled($message)) {
                $message = '<fg=gray>DEBUG:</> '.$message;
            }

            $this->output->writeln($message);
        }
    }

    protected function printNewlineIfVerbose(): void
    {
        $this->debug('');
    }

    protected function handleException(Throwable $exception): int
    {
        // Handle known exceptions
        if ($exception instanceof RuntimeException) {
            $known = [
                'The application path is not writable. Please rerun the command with elevated privileges.',
                'The application path is not writable. Please rerun the command with elevated privileges (e.g. using sudo).',
                'The Curl extension is required to use the self-update command.',
            ];

            if (in_array($exception->getMessage(), $known, true)) {
                $this->output->error($exception->getMessage());

                return Command::FAILURE;
            }
        }

        return $this->handleUnknownException($exception);
    }

    protected function handleUnknownException(Throwable $exception): int
    {
        $this->output->error('Something went wrong while updating the application!');

        $this->line(" <error>{$exception->getMessage()}</error> on line <comment>{$exception->getLine()}</comment> in file <comment>{$exception->getFile()}</comment>");

        if (! $this->output->isVerbose()) {
            $this->line(' <fg=gray>For more information, run the command again with the `-v` option to throw the exception.</>');
        }

        $this->newLine();
        $this->warn('As the self-update command is experimental, this may be a bug within the command itself.');

        $this->line(sprintf('<info>%s</info> <href=%s>%s</>', 'Please report this issue on GitHub so we can fix it!',
            $this->createIssueTemplateLink($exception), 'https://github.com/hydephp/cli/issues/new?title=Error+while+self-updating+the+application'
        ));

        if ($this->output->isVerbose()) {
            throw $exception;
        }

        return Command::FAILURE;
    }

    /**
     * The public key used to verify the signature of the downloaded file.
     *
     * @uid HydePHP CLI Bravo RSA Key
     *
     * @id EE5FC423177F61B096D768E3B3D3CA94C5435426
     *
     * @link https://trustservices.hydephp.com/certificates/EE5FC423177F61B096D768E3B3D3CA94C5435426.pem
     * @link https://github.com/hydephp/certificates/tree/master/EE5FC423177F61B096D768E3B3D3CA94C5435426
     *
     * @return string The public key in ASCII-armored format
     *
     * @noinspection SpellCheckingInspection
     */
    final protected static function publicKey(): string
    {
        return <<<'TXT'
        -----BEGIN PUBLIC KEY-----
        MIICIjANBgkqhkiG9w0BAQEFAAOCAg8AMIICCgKCAgEAs3cVirZlZhS/zl2svR09
        6gcoQg1QNbyHQzomRWwiO3Zk0TphFzRJ/wATFQ+BjytgQzjOEi6YKSVZLgu0CKHd
        JG27wpFyuLO0OkykCnHOQ/O81K9YI0WpgAd/pA60BpOh+5LUx0lsjRqPzV/O2Rk4
        YekJk7bdLMgwoAM6fTpg1gM1/5ytFd0Gc1461s4cmQCH51pX2NPdldGYNOjgSZKk
        qJMYpvDNfLNqzhc2gXHqenswAwWGspWgC32lcm0TVknC5+wt1SDGei5IyP/hv/L5
        Hr2C9QvzH3nDuK3qea8Hpk5IbcRoiUm+HIBQ/wRzCa3UOkNGmipNlVicOHxaSwpn
        M2x94TIjR2f3adUA9hmjHicPPPmDCc8wUfLmfktF2+4C6NL4BwdRuC2bdp/Dfsys
        pW2Rjq4KDU06IzfPq1B6PNs6vwwCbQ4AT/X3hhFl1e25ygRaneB1NRLBCj+/X9j3
        lhlxVDo6y83E9QkqebiBJpJ0aGFPfi8vpAt+IgRr2C7rAFiCrjDUIRQaNZfC19W1
        UxkBzXPe+HXIOc9CVSWtVgf2fPkyn0WkZmSrN5M0UA12snMoLPDzPJ+K50TwO5Y1
        60NQorbPFpjIy5WSAn+a+F5SwZ+3umk1eL+17SjqEmQ/jHYWTX1Hn+LJY+CVUqCz
        Xys3FeRJy25FQ/J/npGcxRcCAwEAAQ==
        -----END PUBLIC KEY-----
        TXT;
    }

    /**
     * @noinspection PhpNoReturnAttributeCanBeAddedInspection
     *
     * @codeCoverageIgnore Cannot be tested as it exits the application
     */
    protected function exit(int $exitCode): void
    {
        exit($exitCode);
    }
}
