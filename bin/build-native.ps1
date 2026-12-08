# Builds the native `hyde.exe` executable on Windows.
#
# This mirrors bin/build-native.sh, which cannot run here: static-php-cli drives the
# Visual Studio toolchain on Windows and expects a native shell. The runtime version
# and the extension set come from build/runtime.json either way, so the two scripts
# can never drift apart on what they build.
#
# Usage: pwsh bin/build-native.ps1 [-SkipSpc] [-Build <sha>]

param(
    [switch] $SkipSpc,
    [string] $Build = ''
)

$ErrorActionPreference = 'Stop'

$Root = Split-Path -Parent $PSScriptRoot
$Work = if ($env:SPC_WORK_DIR) { $env:SPC_WORK_DIR } else { Join-Path $Root '.build' }
$Config = Join-Path $Root 'build\runtime.json'

$runtime = Get-Content $Config -Raw | ConvertFrom-Json
$phpVersion = $runtime.php
$composerVersion = $runtime.composer.version
$composerChecksum = $runtime.composer.sha256
$stylesheetVersion = $runtime.stylesheet.version

# Windows PHP has never had pcntl or posix, and static-php-cli refuses to start a build
# that asks for one. build/runtime.json records which extensions cannot exist here;
# bin/build-native.sh filters against the same key, so the two scripts cannot come
# to different conclusions about what goes into the executable.
$unsupported = @($runtime.'unsupported-extensions'.windows)
$extensions = (($runtime.extensions.PSObject.Properties.Name) | Where-Object { $unsupported -notcontains $_ }) -join ','

Write-Host "==> HydeCLI native build"
Write-Host "    PHP version: $phpVersion"
Write-Host "    Composer:    $composerVersion"
Write-Host "    Stylesheet:  hyde/hyde $stylesheetVersion"
Write-Host "    Extensions:  $extensions"

New-Item -ItemType Directory -Force -Path $Work | Out-Null

# Composer is bundled inside the executable, so that a machine with neither PHP nor
# Composer can still install a project's dependencies. It is pinned by version and
# verified on every build, cached copy included: a Composer that does not hash to
# what build/runtime.json records is not the Composer this release ships.
$composerPhar = Join-Path $Work "composer-$composerVersion.phar"

if (-not (Test-Path $composerPhar)) {
    Write-Host "==> Downloading Composer $composerVersion"
    Invoke-WebRequest -Uri "https://getcomposer.org/download/$composerVersion/composer.phar" -OutFile "$composerPhar.download"
    Move-Item "$composerPhar.download" $composerPhar
}

$composerActual = (Get-FileHash -Algorithm SHA256 -Path $composerPhar).Hash.ToLower()

if ($composerActual -ne $composerChecksum) {
    Remove-Item $composerPhar -Force
    throw "The downloaded Composer does not match the checksum in build/runtime.json.`n  expected: $composerChecksum`n  actual:   $composerActual"
}

Write-Host "==> Composer $composerVersion verified"

# The production stylesheet bundled for Portable projects. Pinned the same way
# Composer is: an exact upstream file, hashed on every build, cached copy included.
$stylesheetFile = Join-Path $Work "hyde-app-$stylesheetVersion.css"

Write-Host "==> Fetching the Hyde $stylesheetVersion stylesheet"
& php (Join-Path $Root 'bin\fetch-stylesheet.php') $stylesheetFile
if ($LASTEXITCODE -ne 0) { throw 'Fetching the Hyde stylesheet failed' }

$spc = Join-Path $Work 'spc.exe'

if (-not $SkipSpc) {
    if (-not (Test-Path $spc)) {
        Write-Host '==> Downloading static-php-cli'
        Invoke-WebRequest -Uri 'https://dl.static-php.dev/static-php-cli/spc-bin/nightly/spc-windows-x64.exe' -OutFile $spc
    }

    Push-Location $Work
    try {
        Write-Host '==> Checking the build environment'
        & $spc doctor --auto-fix
        if ($LASTEXITCODE -ne 0) { throw "spc doctor failed with exit code $LASTEXITCODE" }

        Write-Host '==> Downloading sources'
        & $spc download --with-php=$phpVersion --for-extensions=$extensions --prefer-pre-built --retry=3
        if ($LASTEXITCODE -ne 0) { throw "spc download failed with exit code $LASTEXITCODE" }

        Write-Host '==> Building the PHP CLI and micro SAPI'
        & $spc build $extensions --build-cli --build-micro
        if ($LASTEXITCODE -ne 0) { throw "spc build failed with exit code $LASTEXITCODE" }
    } finally {
        Pop-Location
    }
}

$micro = Join-Path $Work 'buildroot\bin\micro.sfx'
$php = Join-Path $Work 'buildroot\bin\php.exe'

foreach ($artifact in @($micro, $php)) {
    if (-not (Test-Path $artifact)) {
        throw "Missing build artifact: $artifact"
    }
}

Write-Host '==> Installing production dependencies'
composer install --no-interaction --no-progress --prefer-dist --no-dev --optimize-autoloader --working-dir="$Root"
if ($LASTEXITCODE -ne 0) { throw 'composer install failed' }

Write-Host '==> Building the executable'
$arguments = @('-d', 'phar.readonly=0', (Join-Path $Root 'bin\build-phar.php'), "--micro=$micro", "--runtime=$php", "--composer=$composerPhar", "--stylesheet=$stylesheetFile")

if ($Build) { $arguments += "--build=$Build" }

& php @arguments
if ($LASTEXITCODE -ne 0) { throw 'Building the executable failed' }

Write-Host '==> Restoring development dependencies'
composer install --no-interaction --no-progress --prefer-dist --working-dir="$Root"

Write-Host '==> Done'
Get-ChildItem (Join-Path $Root 'builds')
