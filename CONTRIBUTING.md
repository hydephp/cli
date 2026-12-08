# Contributing

Contributions are **welcome** and will be fully **credited**.

Please read and understand the contribution guide before creating an issue or pull request. This document is a living standard that may be updated when needed.

## Resources and guidance

This repository contains the code for the HydePHP CLI executable project. If you want to contribute to a feature within HydePHP itself,
please visit the main HydePHP development repository https://github.com/hydephp/develop.

If you want to contribute to something specially related to the HydePHP CLI, you're in the right place!

## Development setup

1. Fork the repository on GitHub
2. Clone your fork to your local machine
3. Install dependencies with `composer install`

You can run a live version of the executable by running `php hyde <command>` in the project root to test your changes.

## Testing

Please add tests for any new features or bug fixes. Tests are run using PestPHP.

```bash
vendor/bin/pest
```

## Releases

Releases of this line are cut from the long-lived `2.x` branch. `master` stays the unreleased v3 line and is not synced from here.

1. The first release, 2.0.0, is already the version in the branch. Publish it by dispatching `publish-release.yml`. Do not bump it first.
2. Later releases start with `create-release.yml`, dispatched with a SemVer level. The workflow bumps `APP_VERSION` on `2.x` and opens a pull request back into `2.x`. A major bump of a 0.x version is 2.0.0; there is no CLI 1.x.
3. Merging that pull request (its message is `HydeCLI v…`) runs `publish-release.yml`, which builds every platform and publishes the release. A release becomes GitHub's Latest only when its major is the highest one published.
4. The Docker workflow then tags `2`, `2.y` and `2.y.z`. Only the highest major is also tagged `latest`.
