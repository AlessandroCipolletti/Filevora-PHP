<?php

declare(strict_types=1);

namespace Filevora\Release;

/**
 * Pure helpers for scripts/release.php: version maths, CHANGELOG rewrite, secret scrubbing,
 * and the release archive check. No I/O here, so tests/Unit/ReleaseLibTest.php covers it.
 * Port of scripts/release-lib.ts in the TypeScript package. Packagist replaces npm: no publish token, only a git tag.
 */
final class ReleaseError extends \RuntimeException
{
}

final class ReleaseLib
{
    public const BUMP_KINDS = ['patch', 'minor', 'major', 'prerelease'];
    public const PRERELEASE_ID = 'beta';
    private const REDACTED = '[REDACTED]';
    private const VERSION_RE = '/^(\d+)\.(\d+)\.(\d+)(?:-([0-9A-Za-z]+)\.(\d+))?$/';

    /** @return array{major: int, minor: int, patch: int, pre: ?array{id: string, n: int}} */
    public static function parseVersion(string $version): array
    {
        if (!preg_match(self::VERSION_RE, $version, $m)) {
            throw new ReleaseError(sprintf('Unsupported version "%s". Use X.Y.Z or X.Y.Z-%s.N.', $version, self::PRERELEASE_ID));
        }

        return [
            'major' => (int) $m[1],
            'minor' => (int) $m[2],
            'patch' => (int) $m[3],
            'pre' => isset($m[4], $m[5]) && $m[4] !== '' ? ['id' => $m[4], 'n' => (int) $m[5]] : null,
        ];
    }

    /** @param array{major: int, minor: int, patch: int, pre: ?array{id: string, n: int}} $v */
    public static function formatVersion(array $v): string
    {
        $core = $v['major'] . '.' . $v['minor'] . '.' . $v['patch'];

        return $v['pre'] !== null ? $core . '-' . $v['pre']['id'] . '.' . $v['pre']['n'] : $core;
    }

    public static function isPrerelease(string $version): bool
    {
        return self::parseVersion($version)['pre'] !== null;
    }

    public static function isBumpKind(string $value): bool
    {
        return in_array($value, self::BUMP_KINDS, true);
    }

    public static function bumpVersion(string $current, string $kind): string
    {
        $v = self::parseVersion($current);
        $pre = $v['pre'];

        switch ($kind) {
            case 'major':
                return self::formatVersion([
                    'major' => $pre !== null && $v['minor'] === 0 && $v['patch'] === 0 ? $v['major'] : $v['major'] + 1,
                    'minor' => 0,
                    'patch' => 0,
                    'pre' => null,
                ]);
            case 'minor':
                return self::formatVersion([
                    'major' => $v['major'],
                    'minor' => $pre !== null && $v['patch'] === 0 ? $v['minor'] : $v['minor'] + 1,
                    'patch' => 0,
                    'pre' => null,
                ]);
            case 'patch':
                return self::formatVersion([
                    'major' => $v['major'],
                    'minor' => $v['minor'],
                    'patch' => $pre !== null ? $v['patch'] : $v['patch'] + 1,
                    'pre' => null,
                ]);
            case 'prerelease':
                if ($pre !== null && $pre['id'] === self::PRERELEASE_ID) {
                    $v['pre'] = ['id' => $pre['id'], 'n' => $pre['n'] + 1];

                    return self::formatVersion($v);
                }

                return self::formatVersion([
                    'major' => $v['major'],
                    'minor' => $v['minor'],
                    'patch' => $pre !== null ? $v['patch'] : $v['patch'] + 1,
                    'pre' => ['id' => self::PRERELEASE_ID, 'n' => 0],
                ]);
        }

        throw new ReleaseError(sprintf('Unknown bump kind "%s".', $kind));
    }

    public static function compareVersions(string $a, string $b): int
    {
        $x = self::parseVersion($a);
        $y = self::parseVersion($b);
        foreach (['major', 'minor', 'patch'] as $key) {
            if ($x[$key] !== $y[$key]) {
                return $x[$key] < $y[$key] ? -1 : 1;
            }
        }
        if ($x['pre'] === null && $y['pre'] === null) {
            return 0;
        }
        if ($x['pre'] === null) {
            return 1;
        }
        if ($y['pre'] === null) {
            return -1;
        }
        if ($x['pre']['id'] !== $y['pre']['id']) {
            return $x['pre']['id'] < $y['pre']['id'] ? -1 : 1;
        }

        return $x['pre']['n'] <=> $y['pre']['n'];
    }

    public static function resolveTargetVersion(string $current, string $target): string
    {
        if (self::isBumpKind($target)) {
            return self::bumpVersion($current, $target);
        }
        self::parseVersion($target);
        if (self::compareVersions($target, $current) < 0) {
            throw new ReleaseError(sprintf('Version %s is lower than the current version %s.', $target, $current));
        }

        return $target;
    }

    /** Reads `public const VERSION = '...'` from src/Support.php. */
    public static function readSupportVersion(string $source): string
    {
        if (!preg_match("/const VERSION = '([^']*)';/", $source, $m)) {
            throw new ReleaseError('src/Support.php has no VERSION constant.');
        }
        self::parseVersion($m[1]);

        return $m[1];
    }

    public static function setSupportVersion(string $source, string $version): string
    {
        $count = 0;
        $out = preg_replace("/(const VERSION = ')[^']*(';)/", '${1}' . $version . '${2}', $source, 1, $count);
        if ($out === null || $count !== 1) {
            throw new ReleaseError('src/Support.php has no VERSION constant to update.');
        }

        return $out;
    }

    /** Updates the top-level "version" in docs/agents/capabilities.json without reformatting the file. */
    public static function setCapabilitiesVersion(string $json, string $version): string
    {
        $count = 0;
        $out = preg_replace('/^(\s*"version":\s*")[^"]*(")/m', '${1}' . $version . '${2}', $json, 1, $count);
        if ($out === null || $count !== 1) {
            throw new ReleaseError('docs/agents/capabilities.json has no "version" field to update.');
        }

        return $out;
    }

    public static function formatDate(\DateTimeInterface $date): string
    {
        return $date->format('Y-m-d');
    }

    /** @return array{text: string, changed: bool, note: string} */
    public static function rewriteChangelog(string $text, string $version, string $date): array
    {
        if (self::isPrerelease($version)) {
            return [
                'text' => $text,
                'changed' => false,
                'note' => 'Prerelease: CHANGELOG.md is left alone. Entries move out of "Unreleased" at the next stable release.',
            ];
        }

        $lines = explode("\n", $text);
        $headings = [];
        foreach ($lines as $index => $line) {
            if (preg_match('/^##\s/', $line) === 1) {
                $headings[] = ['line' => $line, 'index' => $index];
            }
        }

        $alreadyThere = false;
        $unreleased = null;
        foreach ($headings as $heading) {
            if (preg_match('/^##\s+\[?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)\]?/', $heading['line'], $m) === 1 && $m[1] === $version) {
                $alreadyThere = true;
            }
            if ($unreleased === null && preg_match('/^##\s+\[?unreleased\]?\s*$/i', $heading['line']) === 1) {
                $unreleased = $heading;
            }
        }
        $first = $headings[0] ?? null;

        if ($unreleased !== null) {
            if ($alreadyThere) {
                throw new ReleaseError(sprintf('CHANGELOG.md already has an entry for %s. Remove it or pick another version.', $version));
            }
            $endIndex = count($lines);
            foreach ($headings as $heading) {
                if ($heading['index'] > $unreleased['index']) {
                    $endIndex = $heading['index'];
                    break;
                }
            }
            $body = implode("\n", array_slice($lines, $unreleased['index'] + 1, $endIndex - $unreleased['index'] - 1));
            if (trim($body) === '') {
                throw new ReleaseError('CHANGELOG.md has an empty "## Unreleased" section. Add the entries for this release first.');
            }
            array_splice($lines, $unreleased['index'], 1, ['## Unreleased', '', sprintf('## %s - %s', $version, $date)]);

            return [
                'text' => implode("\n", $lines),
                'changed' => true,
                'note' => sprintf('Moved "Unreleased" entries under "%s - %s".', $version, $date),
            ];
        }

        if ($first !== null && preg_match('/^##\s+\[?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)\]?\s*$/', $first['line'], $m) === 1) {
            if ($m[1] === $version) {
                array_splice($lines, $first['index'], 1, ['## Unreleased', '', sprintf('## %s - %s', $version, $date)]);

                return [
                    'text' => implode("\n", $lines),
                    'changed' => true,
                    'note' => sprintf('Dated the "%s" entry %s.', $version, $date),
                ];
            }
            throw new ReleaseError(sprintf(
                'CHANGELOG.md has no "## Unreleased" section, and its top entry "%s" is an undated version that is not %s. For the first release of the version already in src/Support.php, run "composer release -- %s". Otherwise add the new entries under "## Unreleased" at the top.',
                trim(substr($first['line'], 3)),
                $version,
                $m[1],
            ));
        }

        throw new ReleaseError('CHANGELOG.md has no "## Unreleased" section and no undated top entry, so the rewrite is not safe. Add "## Unreleased" above the latest version with the new entries.');
    }

    /** @param list<string|null> $secrets */
    public static function scrubSecrets(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            if ($secret !== null && $secret !== '') {
                $text = str_replace($secret, self::REDACTED, $text);
            }
        }
        $text = preg_replace('/(Bearer\s+)\S+/i', '${1}' . self::REDACTED, $text) ?? $text;

        return $text;
    }

    /** Files that must be in the release archive (what Packagist serves as the dist zip). */
    public const REQUIRED_ARCHIVE_FILES = [
        'LICENSE',
        'README.md',
        'CHANGELOG.md',
        'composer.json',
        'bin/filevora',
        'src/functions.php',
        'src/Support.php',
        'docs/agents/capabilities.json',
    ];

    private const ALLOWED_TOP_LEVEL_FILES = ['LICENSE', 'README.md', 'CHANGELOG.md', 'AGENTS.md', 'composer.json'];
    private const ALLOWED_TOP_LEVEL_DIRS = ['bin', 'src', 'docs'];

    /**
     * Checks the file list of `git archive HEAD`. Returns a list of problems, empty when the archive is right.
     *
     * @param list<string> $files
     * @return list<string>
     */
    public static function verifyArchiveFiles(array $files): array
    {
        $problems = [];
        $files = array_values(array_filter($files, static fn (string $f): bool => $f !== '' && !str_ends_with($f, '/')));
        $set = array_flip($files);
        foreach (self::REQUIRED_ARCHIVE_FILES as $required) {
            if (!isset($set[$required])) {
                $problems[] = 'missing ' . $required;
            }
        }
        foreach ($files as $file) {
            $slash = strpos($file, '/');
            $top = $slash === false ? $file : substr($file, 0, $slash);
            $allowed = $slash === false
                ? in_array($file, self::ALLOWED_TOP_LEVEL_FILES, true)
                : in_array($top, self::ALLOWED_TOP_LEVEL_DIRS, true);
            if (!$allowed) {
                $problems[] = 'unexpected file ' . $file;
                continue;
            }
            if (preg_match('#(^|/)\.env#', $file) === 1) {
                $problems[] = 'env file ' . $file;
            }
        }

        return $problems;
    }
}
