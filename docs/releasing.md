# Releasing to Packagist

PHP packages are not published to npm. `composer require filevora/filevora` resolves through [Packagist](https://packagist.org/), which has no upload step and needs no token. A release is a git tag `vX.Y.Z` on the GitHub repository. Packagist learns about the tag through its GitHub webhook and builds the dist zip from `git archive` of that tag. `composer release` runs the checks, bumps the version, and pushes the tag.

Run it from the package root, by a maintainer, on `master`. Never from a pull request.

```bash
composer release:dry -- patch   # every step except bump, commit, tag, push
composer release -- patch       # 0.1.0 -> 0.1.1
composer release -- minor       # 0.1.1 -> 0.2.0
composer release -- major       # 0.2.0 -> 1.0.0
composer release -- prerelease  # 0.2.0 -> 0.2.1-beta.0, then beta.1, ...
composer release -- 0.1.0       # explicit version: the first release of the version already in src/Support.php
```

`php scripts/release.php [--dry-run] <kind>` does the same without Composer. An explicit version must parse as `X.Y.Z` or `X.Y.Z-beta.N` and must not be lower than the current one.

The host needs PHP 8.2+, git, and Docker. No credentials and no `.env` file. Pure helpers live in [scripts/ReleaseLib.php](../scripts/ReleaseLib.php) and are tested by [tests/Unit/ReleaseLibTest.php](../tests/Unit/ReleaseLibTest.php).

## Where the version lives

- The git tag `vX.Y.Z` is what Packagist reads. `composer.json` must not have a `version` field (a test enforces it).
- [src/Support.php](../src/Support.php) `Support::VERSION` is what `--version`, `doctor`, and the MCP server report.
- `"version"` in [docs/agents/capabilities.json](agents/capabilities.json) must equal `Support::VERSION`.

The script bumps the last two together with the tag, so the three never drift.

## What it does

0. Checks Docker is installed, that Compose v2 works, and that the daemon is running.
1. Checks the git tree is clean, the branch is `master`, and `HEAD` equals `origin/master` (it fetches first). Push and wait for CI before releasing.
2. Works out the new version, rewrites `CHANGELOG.md` in memory (fails here if that is not safe), checks the tag `vX.Y.Z` is free locally and on origin, and checks the version is not already on Packagist.
3. Runs `composer validate --strict` and then `composer check` (code style, PHPStan, the full test suite) in the Docker stack: Postgres, Redis, and MySQL, so no networked test is skipped. It removes the containers and their data afterwards, on success, on failure, and on Ctrl+C. A failing test stops the release before anything is changed.
4. Verifies the archive Packagist would serve (`git archive HEAD`). `LICENSE`, `README.md`, `CHANGELOG.md`, `composer.json`, `bin/`, `src/`, and `docs/` must be there. Tests, Docker files, CI, scripts, and tooling must not. [.gitattributes](../.gitattributes) holds the `export-ignore` rules.
5. Updates `src/Support.php`, `docs/agents/capabilities.json`, and `CHANGELOG.md`, commits `release: vX.Y.Z` (hooks skipped because step 3 just ran everything), and creates the annotated tag.
6. Pushes the commit and the tag with `git push --atomic origin master vX.Y.Z`.
7. Packagist picks up the tag from the GitHub webhook. The script calls nothing else.

If anything fails before the push, the script deletes the local tag and resets `master` to where it started. Because the push is atomic, origin never gets the commit without the tag.

`composer release:dry` runs steps 0 to 4 (including the Docker checks). It writes no file and commits nothing.

## CHANGELOG

Write new entries under `## Unreleased` at the top of [CHANGELOG.md](../CHANGELOG.md). A stable release renames that heading to `## X.Y.Z - YYYY-MM-DD` and leaves an empty `## Unreleased` above it. An empty `Unreleased` section fails the release. A prerelease does not touch `CHANGELOG.md`; its entries move at the next stable release.

The first release is the exception: `CHANGELOG.md` has no `## Unreleased` heading and its top entry `## 0.1.0` is undated, so `composer release -- 0.1.0` dates it. If there is no `Unreleased` section and the top entry is not an undated heading for the version being released, the script stops instead of guessing.

## First-time setup on Packagist

Do this once, before the first release:

1. Push the repository to GitHub (the `origin` remote).
2. Submit it at <https://packagist.org/packages/submit>. The package name comes from `composer.json`: `filevora/filevora`.
3. Enable auto-update: install the Packagist GitHub app or add the webhook shown on the package page. After that, every pushed tag appears on Packagist within about a minute. Without it, press Update on the package page after each release.
4. Run `composer release -- 0.1.0`.

Until step 2 is done, the script warns that the package is not on Packagist and carries on. It still tags and pushes.

## Pre-releases

`composer release -- prerelease` tags `vX.Y.Z-beta.N`. Packagist lists it, but Composer only installs it when the consumer's `minimum-stability` allows it, or when they ask for it by version (`composer require filevora/filevora:0.2.0-beta.0`). There is no dist-tag to manage.

## Not covered

The script does not create a GitHub release, does not publish from CI, and does not call the Packagist API. That matches the original TypeScript release, which needs only `NPM_TOKEN`. Packagist has no equivalent token, so its GitHub webhook does the refresh. A CI job that runs the same steps on a `v*` tag is a possible later step.
