# The HydePHP CLI

[![Latest Version on Packagist](https://img.shields.io/packagist/v/hyde/cli?include_prereleases)](https://packagist.org/packages/hyde/cli)
[![Total Installs on GitHub and Packagist](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fhydephp%2Fcli%2Ftraffic%2Fdatabase.json&query=%24._database.total_installs&label=Packagist%20Installs)](https://github.com/hydephp/cli)
[![Total Downloads on GitHub](https://img.shields.io/badge/dynamic/json?url=https%3A%2F%2Fraw.githubusercontent.com%2Fhydephp%2Fcli%2Ftraffic%2Fdatabase.json&query=%24._database.total_binary_downloads&label=Downloads)](https://github.com/hydephp/cli)
[![License MIT](https://img.shields.io/github/license/hydephp/cli)](https://github.com/hydephp/cli/blob/master/LICENSE.md)
[![Test Coverage](https://codecov.io/gh/hydephp/cli/branch/master/graph/badge.svg?token=G6N2161TOT)](https://codecov.io/gh/hydephp/cli)
[![Test Suite](https://github.com/hydephp/cli/actions/workflows/tests.yml/badge.svg)](https://github.com/hydephp/cli/actions/workflows/tests.yml)

## About

The HydePHP CLI is a single-file executable for the static site generator HydePHP.

It carries its own PHP runtime, its own copy of the framework, and its own Composer, so you can
build a site on a machine with **no PHP and no Composer installed**. Point it at a directory of
Markdown files and it will build a site; point it at a full HydePHP Composer project and it
will run that project through its own dependencies.

The runtime it carries is not kept to itself: `hyde php` and `hyde composer` hand it to you.

## The two kinds of project

**Portable** — content and configuration only:

```
_pages/
_posts/
_media/
hyde.yml     # optional
```

No `composer.json`, no `vendor/`, nothing to install. The framework, the runtime, and every
dependency come from the executable itself. Fastest builds and easiest deployment.

**Composer** — a full HydePHP project with a `composer.json` that declares Hyde. The project
owns its dependency graph: its own Hyde version and its own addons. The executable supplies
the PHP runtime and hands control to the project's own `hyde` entry point.

The CLI works out which one it is looking at before it does anything else. `hyde info` will
tell you what it decided:

```
$ hyde info

Hyde CLI:     2.0.0
Project type: Portable
Framework:    2.0.3 (embedded)
PHP:          8.4.28 (bundled)
Root:         /Users/emma/Sites/foo
```

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for the full model.

## Installation

Install the executable by direct download or with Docker. The `hyde/cli` package stays on
Packagist so the project can be found there; requiring it does not install a binary.

### Direct download

Download the executable for your platform from the [latest release](https://github.com/hydephp/cli/releases/latest). When a newer major than 2 exists, that page is the newer major: take the newest 2.x release from the [releases list](https://github.com/hydephp/cli/releases) instead.

| Platform | Asset |
| --- | --- |
| Linux (x86_64) | `hyde-linux-x86_64` |
| Linux (arm64) | `hyde-linux-arm64` |
| macOS (Apple Silicon) | `hyde-macos-arm64` |
| macOS (Intel) | `hyde-macos-x86_64` |
| Windows (x86_64) | `hyde-windows-x86_64.exe` |

```bash
# macOS, Apple Silicon
curl -fL https://github.com/hydephp/cli/releases/latest/download/hyde-macos-arm64 -o hyde.tmp \
  && chmod +x hyde.tmp \
  && sudo mv hyde.tmp /usr/local/bin/hyde
```

```bash
# Linux, x86_64
curl -fL https://github.com/hydephp/cli/releases/latest/download/hyde-linux-x86_64 -o hyde.tmp \
  && chmod +x hyde.tmp \
  && sudo mv hyde.tmp /usr/local/bin/hyde
```

`-f` makes curl exit non-zero on an HTTP error, and the move happens only after that download
succeeds, so a failed request is not installed over an existing `hyde`.

> On macOS, download with `curl` rather than through a browser. A browser marks the file as
> quarantined, and Gatekeeper will refuse to run it until you clear that with
> `xattr -d com.apple.quarantine hyde`.

Every asset is published with an OpenSSL signature (`<asset>.sig.bin`), which is what
`hyde self-update` verifies.

### Docker

```bash
docker pull ghcr.io/hydephp/cli:latest
docker run --rm -it -v "$(pwd):/site" --user "$(id -u):$(id -g)" ghcr.io/hydephp/cli:latest build
```

The image is a bare Alpine with the Linux executable in it, published for x86_64 and arm64.
It needs no PHP layer, because the executable brings its own. The process runs as uid 1000.
`--user` matches your account, so the files written into the mounted directory belong to you.

Images are tagged `2`, `2.y` and `2.y.z`. `latest` is only the highest major.

## Versions

The CLI's major version is the Hyde major it embeds. CLI 2.x embeds Hyde 2. There is no
CLI 1.x. `master` is the unreleased CLI 3 line and is not what this branch releases.

CLI 2.x bundles PHP 8.4, and that minor does not change for the life of the major. Patch
releases of PHP 8.4 are still picked up.

A Composer project of any Hyde version runs on that bundled PHP. `hyde self-update` only
installs another 2.x release. When a newer major exists it says where to install it, and
does not install it.

## Upgrading from 0.x

`hyde self-update` on a 0.10.x install looks for release assets named `hyde` and
`signature.bin`. Current releases do not publish those names, so that command cannot
move a 0.x install onto 2.x. Download the executable again with one of the commands
under [Direct download](#direct-download) above and replace the binary.

## Usage

```bash
# List available commands
hyde

# See what the CLI is, and what it is about to run against
hyde info

# Create a new site
hyde new my-site                # asks which kind you want
hyde new my-site --portable     # content only, nothing to install
hyde new my-site --composer     # a full Composer project, created with the bundled Composer

# Build a site using source files in the working directory
hyde build

# Preview it, with live recompilation
hyde serve
```

### The bundled runtime

The PHP and the Composer inside the executable are available as commands of their own, so a
machine that has neither still has both:

```bash
hyde php -v                     # the bundled PHP CLI
hyde php script.php
hyde php -r 'echo PHP_VERSION;'

hyde composer install           # the bundled Composer, on the bundled PHP
hyde composer require hyde/framework
```

Arguments and exit statuses pass through untouched. This is *Hyde's* PHP rather than a general
distribution: its extensions are the ones Hyde needs, listed with their reasons in
[`build/runtime.json`](build/runtime.json), so a script that needs something outside that set
will say so.

`hyde composer` is answered before the project is even looked at, which is deliberate: a
Composer project with a missing `vendor/` is the one state the CLI refuses to build, and
`hyde composer install` is what repairs it.

Both commands mean *the programs Hyde supplies*, so neither falls back to one installed on
the machine. `hyde composer self-update` is refused for the same reason: the bundled
Composer is versioned with the executable and verified on every run, so `hyde self-update`
is what gets you a newer one.

## Resources

### Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

### Contributing

HydePHP is an open-source project, contributions are very welcome! See [CONTRIBUTING.md](https://github.com/hydephp/cli/blob/master/CONTRIBUTING.md) for guidance.


### Security

If you discover any security-related issues, please email emma@desilva.se instead of using the issue tracker.
All vulnerabilities will be promptly addressed.

### Credits

-   [Emma De Silva](https://github.com/emmadesilva), feel free to buy me a coffee! https://buymeacoffee.com/emmads
-   [All Contributors](https://github.com/hydephp/cli/graphs/contributors)

### License

The MIT License. Please see the [License File](https://github.com/hydephp/cli/blob/master/LICENSE.md) for more information.
