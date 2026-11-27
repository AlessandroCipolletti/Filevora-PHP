<?php

declare(strict_types=1);

/**
 * One command releases a new version of filevora/filevora.
 *
 *   composer release:dry -- patch      every step except bump, commit, tag, push
 *   composer release -- patch          0.1.0 -> 0.1.1
 *   composer release -- 0.1.0          explicit version (first release of the version already in src/Support.php)
 *
 * Packagist has no upload step: a release is a git tag `vX.Y.Z` on the GitHub repository, and Packagist picks it
 * up through its GitHub webhook. This script runs the checks, bumps the version, tags, and pushes. No credentials.
 * Needs on the host: PHP 8.2+, git, and Docker. See docs/releasing.md.
 */

require_once __DIR__ . '/ReleaseLib.php';

use Filevora\Release\ReleaseError;
use Filevora\Release\ReleaseLib;

final class ReleaseScript
{
    private const USAGE = <<<'TXT'
        Usage: composer release -- <patch|minor|major|prerelease|X.Y.Z>
               composer release:dry -- <patch|minor|major|prerelease|X.Y.Z>
               php scripts/release.php [--dry-run] <patch|minor|major|prerelease|X.Y.Z>

        An explicit version is for the first release of the version already in src/Support.php
        (composer release -- 0.1.0) or a prerelease such as 0.2.0-beta.0. No credentials are needed.
        TXT;

    private string $root;
    private bool $dry = false;
    /** @var list<string> */
    private array $secrets = [];
    private bool $dockerStarted = false;

    public function __construct()
    {
        $this->root = dirname(__DIR__);
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $args = array_slice($argv, 1);
        $this->dry = in_array('--dry-run', $args, true);
        $positional = array_values(array_filter($args, static fn (string $a): bool => !str_starts_with($a, '--')));

        if (in_array('--help', $args, true)) {
            fwrite(STDOUT, self::USAGE . "\n");

            return 0;
        }

        $this->installSignals();
        try {
            $this->main($positional);

            return 0;
        } catch (ReleaseError $error) {
            fwrite(STDERR, "\nrelease: " . ReleaseLib::scrubSecrets($error->getMessage(), $this->secrets) . "\n");
            if (preg_match('/^(Version|Unsupported)/', $error->getMessage()) === 1) {
                fwrite(STDERR, 'Kinds: ' . implode(', ', ReleaseLib::BUMP_KINDS) . " or an explicit version.\n");
            }

            return 1;
        } finally {
            $this->teardownDocker();
        }
    }

    /** @param list<string> $positional */
    private function main(array $positional): void
    {
        $target = $positional[0] ?? null;
        if ($target === null || count($positional) > 1) {
            throw new ReleaseError("Expected one argument.\n" . self::USAGE);
        }
        $this->log(($this->dry ? 'release:dry' : 'release') . ': ' . $target);

        $this->checkDocker();
        $startSha = $this->checkGit();

        $supportPath = $this->root . '/src/Support.php';
        $capabilitiesPath = $this->root . '/docs/agents/capabilities.json';
        $changelogPath = $this->root . '/CHANGELOG.md';
        $supportText = $this->read($supportPath);
        $current = ReleaseLib::readSupportVersion($supportText);
        $next = ReleaseLib::resolveTargetVersion($current, $target);
        $changelog = ReleaseLib::rewriteChangelog($this->read($changelogPath), $next, ReleaseLib::formatDate(new DateTimeImmutable()));
        $this->log("\nVersion: {$current} -> {$next}. " . $changelog['note']);

        $gitTag = 'v' . $next;
        if ($this->git(['tag', '--list', $gitTag]) !== '') {
            throw new ReleaseError("The git tag {$gitTag} already exists.");
        }
        if ($this->git(['ls-remote', '--tags', 'origin', 'refs/tags/' . $gitTag]) !== '') {
            throw new ReleaseError("The git tag {$gitTag} already exists on origin.");
        }
        $this->checkNotOnPackagist($next);

        $this->runChecks();
        $this->verifyArchive();

        if ($this->dry) {
            $this->log("\nDry run finished. Skipped: version bump, CHANGELOG edit, commit, tag, push. Next: composer release -- {$target}.");

            return;
        }

        $this->step("Bump to {$next}, update CHANGELOG, commit, tag");
        $committed = false;
        try {
            if ($next !== $current) {
                $this->write($supportPath, ReleaseLib::setSupportVersion($supportText, $next));
                $this->write($capabilitiesPath, ReleaseLib::setCapabilitiesVersion($this->read($capabilitiesPath), $next));
            }
            if ($changelog['changed']) {
                $this->write($changelogPath, $changelog['text']);
            }
            $this->git(['add', 'src/Support.php', 'docs/agents/capabilities.json', 'CHANGELOG.md']);
            $this->git(['commit', '--no-verify', '--allow-empty', '-m', 'release: ' . $gitTag]);
            $committed = true;
            $this->git(['tag', '-a', $gitTag, '-m', 'filevora ' . $next]);

            $this->step('Push commit and tag (atomic)');
            $this->exec(['git', 'push', '--atomic', 'origin', 'master', $gitTag]);
        } catch (\Throwable $error) {
            $this->log("\nRelease failed before anything reached origin. Restoring the repo so it stays releasable.");
            $this->exec(['git', 'tag', '-d', $gitTag], capture: true, allowFailure: true);
            $this->exec(['git', 'reset', '--hard', $startSha], capture: true);
            $this->log($committed
                ? "Undid the local commit and tag {$gitTag}. HEAD is back at " . substr($startSha, 0, 7) . '.'
                : 'Reverted the working tree to ' . substr($startSha, 0, 7) . '.');
            throw $error instanceof ReleaseError ? $error : new ReleaseError($error->getMessage(), 0, $error);
        }

        $this->log("\nReleased filevora/filevora {$next} as {$gitTag}. Packagist picks it up from the GitHub webhook. Install it with: composer require filevora/filevora:^{$next}");
    }

    // ---- steps ----------------------------------------------------------------------------

    private function checkDocker(): void
    {
        $this->step('Check Docker (the checks run against Postgres, MySQL, and Redis)');
        $cli = $this->exec(['docker', '--version'], capture: true, allowFailure: true);
        if ($cli['status'] !== 0) {
            throw new ReleaseError('Docker is not installed. Install Docker, then rerun. The release runs the full test suite in the Docker stack.');
        }
        $compose = $this->exec(['docker', 'compose', 'version'], capture: true, allowFailure: true);
        if ($compose['status'] !== 0) {
            throw new ReleaseError('Docker Compose v2 is not available (docker compose version failed).');
        }
        $info = $this->exec(['docker', 'info'], capture: true, allowFailure: true);
        if ($info['status'] !== 0) {
            throw new ReleaseError('The Docker daemon is not running. Start Docker Desktop (or the daemon), then rerun.');
        }
        $this->log('Docker and Docker Compose are available and the daemon is running.');
    }

    private function checkGit(): string
    {
        $this->step('Check git: clean tree, master, in sync with origin');
        $status = $this->git(['status', '--porcelain']);
        if ($status !== '') {
            throw new ReleaseError("The git tree is not clean. Commit or stash first:\n" . $status);
        }
        $branch = $this->git(['rev-parse', '--abbrev-ref', 'HEAD']);
        if ($branch !== 'master') {
            throw new ReleaseError(sprintf('Releases run from master, but you are on "%s".', $branch));
        }
        $this->exec(['git', 'fetch', '--quiet', 'origin', 'master', '--tags'], capture: true);
        $head = $this->git(['rev-parse', 'HEAD']);
        $remote = $this->git(['rev-parse', 'origin/master']);
        if ($head !== $remote) {
            $counts = preg_split('/\s+/', $this->git(['rev-list', '--left-right', '--count', 'HEAD...origin/master'])) ?: [];
            $ahead = (int) ($counts[0] ?? 0);
            $behind = (int) ($counts[1] ?? 0);
            throw new ReleaseError(sprintf(
                'master is not in sync with origin/master (%d ahead, %d behind). %s',
                $ahead,
                $behind,
                $behind > 0 ? 'Run git pull --ff-only.' : 'Push first and wait for CI.',
            ));
        }
        $this->log('master is clean and at ' . substr($head, 0, 7) . '.');

        return $head;
    }

    private function checkNotOnPackagist(string $version): void
    {
        $this->step("Check {$version} is not on Packagist");
        $name = $this->packageName();
        $result = $this->httpGet('https://repo.packagist.org/p2/' . $name . '.json');
        if ($result['status'] === 404) {
            $this->log("{$name} is not on Packagist yet. Submit the repository once at https://packagist.org/packages/submit (see docs/releasing.md).");

            return;
        }
        if ($result['status'] !== 200) {
            $this->log('warning: could not query Packagist, continuing.');

            return;
        }
        $data = json_decode($result['body'], true);
        $versions = is_array($data) && isset($data['packages'][$name]) && is_array($data['packages'][$name]) ? $data['packages'][$name] : [];
        foreach ($versions as $entry) {
            if (is_array($entry) && isset($entry['version']) && ltrim((string) $entry['version'], 'v') === $version) {
                throw new ReleaseError("{$name} {$version} is already on Packagist.");
            }
        }
        $this->log("{$name} {$version} is free.");
    }

    private function runChecks(): void
    {
        $this->step('composer validate (in Docker)');
        $this->compose(['run', '-T', '--rm', '--build', 'tests', 'composer', 'validate', '--no-check-publish', '--no-check-lock', '--strict']);
        $this->step('composer check in the Docker stack (code style, PHPStan, full test suite on Postgres, Redis, MySQL)');
        $this->compose(['run', '-T', '--rm', 'tests', 'composer', 'check'], failure: 'The full check failed. Nothing was tagged or pushed. Fix the failures, or run composer docker:check to reproduce.');
        $this->teardownDocker();
    }

    private function verifyArchive(): void
    {
        $this->step('Verify the release archive (git archive HEAD, what Packagist serves)');
        $tar = tempnam(sys_get_temp_dir(), 'filevora-archive-');
        if ($tar === false) {
            throw new ReleaseError('Could not create a temporary file.');
        }
        try {
            $this->exec(['git', 'archive', '--format=tar', '-o', $tar, 'HEAD'], capture: true);
            $listing = $this->exec(['tar', '-tf', $tar], capture: true);
        } finally {
            @unlink($tar);
        }
        $files = array_values(array_filter(array_map('trim', explode("\n", $listing['stdout']))));
        $problems = ReleaseLib::verifyArchiveFiles($files);
        if ($problems !== []) {
            throw new ReleaseError("The release archive is wrong (check .gitattributes export-ignore):\n  - " . implode("\n  - ", $problems));
        }
        $this->log(sprintf('Archive has %d entries. LICENSE, README, CHANGELOG, composer.json, bin, src, docs present; no tests, docker, CI, or tooling.', count($files)));
    }

    // ---- helpers --------------------------------------------------------------------------

    private function packageName(): string
    {
        $data = json_decode($this->read($this->root . '/composer.json'), true);
        $name = is_array($data) ? ($data['name'] ?? null) : null;
        if (!is_string($name) || $name === '') {
            throw new ReleaseError('composer.json has no package name.');
        }
        if (is_array($data) && array_key_exists('version', $data)) {
            throw new ReleaseError('composer.json has a "version" field. Remove it: Packagist reads the version from the git tag, and a fixed value breaks later releases.');
        }

        return $name;
    }

    /** @param list<string> $args */
    private function compose(array $args, ?string $failure = null): void
    {
        $this->dockerStarted = true;
        $result = $this->exec(['docker', 'compose', ...$args], allowFailure: true);
        if ($result['status'] !== 0) {
            $this->teardownDocker();
            throw new ReleaseError($failure ?? sprintf('Command failed (exit %d): docker compose %s', $result['status'], implode(' ', $args)));
        }
    }

    private function teardownDocker(): void
    {
        if (!$this->dockerStarted) {
            return;
        }
        $this->dockerStarted = false;
        $this->log('Removing the Docker services and their data.');
        $this->exec(['docker', 'compose', 'down', '-v'], capture: true, allowFailure: true);
    }

    private function installSignals(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $handler = function (): void {
            $this->log("\nInterrupted. Cleaning up.");
            $this->teardownDocker();
            exit(130);
        };
        pcntl_signal(SIGINT, $handler);
        pcntl_signal(SIGTERM, $handler);
    }

    /** @param list<string> $args */
    private function git(array $args): string
    {
        return trim($this->exec(['git', ...$args], capture: true)['stdout']);
    }

    /**
     * @param list<string> $command
     * @return array{status: int, stdout: string, stderr: string}
     */
    private function exec(array $command, bool $capture = false, bool $allowFailure = false): array
    {
        $out = $capture ? tempnam(sys_get_temp_dir(), 'filevora-out-') : null;
        $err = $capture ? tempnam(sys_get_temp_dir(), 'filevora-err-') : null;
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => $capture && $out !== null ? ['file', $out, 'w'] : STDOUT,
            2 => $capture && $err !== null ? ['file', $err, 'w'] : STDERR,
        ];
        $process = proc_open($command, $descriptors, $pipes, $this->root, $this->env());
        if (!is_resource($process)) {
            throw new ReleaseError(sprintf('Could not run "%s".', $command[0]));
        }
        $status = proc_close($process);
        $stdout = $out !== null ? (string) file_get_contents($out) : '';
        $stderr = $err !== null ? (string) file_get_contents($err) : '';
        foreach ([$out, $err] as $file) {
            if ($file !== null) {
                @unlink($file);
            }
        }
        $stdout = ReleaseLib::scrubSecrets($stdout, $this->secrets);
        $stderr = ReleaseLib::scrubSecrets($stderr, $this->secrets);
        if ($status !== 0 && !$allowFailure) {
            throw new ReleaseError(sprintf(
                'Command failed (exit %d): %s%s',
                $status,
                ReleaseLib::scrubSecrets(implode(' ', $command), $this->secrets),
                trim($stderr) !== '' ? "\n" . trim($stderr) : '',
            ));
        }

        return ['status' => $status, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @return array<string, string> */
    private function env(): array
    {
        $env = getenv();

        return is_array($env) ? $env : [];
    }

    /** @return array{status: int, body: string} */
    private function httpGet(string $url): array
    {
        return $this->http($url, ['method' => 'GET']);
    }

    /**
     * @param array<string, string> $options
     * @return array{status: int, body: string}
     */
    private function http(string $url, array $options): array
    {
        $context = stream_context_create(['http' => $options + ['timeout' => 20, 'ignore_errors' => true, 'user_agent' => 'filevora-release']]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        /** @var list<string> $headers */
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : ($http_response_header ?? []);
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }

        return ['status' => $status, 'body' => $body === false ? '' : $body];
    }

    private function read(string $path): string
    {
        $text = file_get_contents($path);
        if ($text === false) {
            throw new ReleaseError('Could not read ' . $path . '.');
        }

        return $text;
    }

    private function write(string $path, string $text): void
    {
        if (file_put_contents($path, $text) === false) {
            throw new ReleaseError('Could not write ' . $path . '.');
        }
    }

    private function step(string $message): void
    {
        $this->log("\n==> " . $message);
    }

    private function log(string $message): void
    {
        fwrite(STDOUT, ReleaseLib::scrubSecrets($message, $this->secrets) . "\n");
    }
}

exit((new ReleaseScript())->run($_SERVER['argv'] ?? ['release.php']));
