<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Release\ReleaseError;
use Filevora\Release\ReleaseLib;
use Filevora\Support;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/scripts/ReleaseLib.php';

final class ReleaseLibTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function bumps(): array
    {
        return [
            'patch' => ['0.1.0', 'patch', '0.1.1'],
            'minor' => ['0.1.1', 'minor', '0.2.0'],
            'major' => ['0.2.0', 'major', '1.0.0'],
            'prerelease from stable' => ['0.2.0', 'prerelease', '0.2.1-beta.0'],
            'prerelease again' => ['0.2.1-beta.0', 'prerelease', '0.2.1-beta.1'],
            'patch from prerelease finalizes' => ['0.2.1-beta.1', 'patch', '0.2.1'],
            'minor from x.y.0 prerelease finalizes' => ['0.3.0-beta.0', 'minor', '0.3.0'],
            'major from x.0.0 prerelease finalizes' => ['1.0.0-beta.2', 'major', '1.0.0'],
        ];
    }

    #[DataProvider('bumps')]
    public function testBumpVersion(string $current, string $kind, string $expected): void
    {
        $this->assertSame($expected, ReleaseLib::bumpVersion($current, $kind));
    }

    public function testExplicitVersionMustParseAndNotBeLower(): void
    {
        $this->assertSame('0.1.0', ReleaseLib::resolveTargetVersion('0.1.0', '0.1.0'));
        $this->assertSame('0.2.0-beta.0', ReleaseLib::resolveTargetVersion('0.1.0', '0.2.0-beta.0'));
        $this->expectException(ReleaseError::class);
        ReleaseLib::resolveTargetVersion('0.2.0', '0.1.9');
    }

    public function testRejectsUnsupportedVersionStrings(): void
    {
        $this->expectException(ReleaseError::class);
        ReleaseLib::parseVersion('v1.0');
    }

    public function testPrereleaseSortsBelowItsStableVersion(): void
    {
        $this->assertSame(-1, ReleaseLib::compareVersions('1.0.0-beta.3', '1.0.0'));
        $this->assertSame(1, ReleaseLib::compareVersions('1.0.0', '1.0.0-beta.3'));
        $this->assertSame(-1, ReleaseLib::compareVersions('1.0.0-beta.1', '1.0.0-beta.2'));
        $this->assertSame(0, ReleaseLib::compareVersions('1.2.3', '1.2.3'));
    }

    public function testSupportVersionIsReadAndRewritten(): void
    {
        $source = "final class Support\n{\n    public const VERSION = '0.1.0';\n    public const JOB_SCHEMA_VERSION = 1;\n}\n";
        $this->assertSame('0.1.0', ReleaseLib::readSupportVersion($source));
        $updated = ReleaseLib::setSupportVersion($source, '0.2.0');
        $this->assertSame('0.2.0', ReleaseLib::readSupportVersion($updated));
        $this->assertStringContainsString('JOB_SCHEMA_VERSION = 1', $updated);
    }

    public function testCapabilitiesVersionIsRewrittenWithoutReformatting(): void
    {
        $json = "{\n  \"schemaVersion\": 1,\n  \"version\": \"0.1.0\",\n  \"x\": [1]\n}\n";
        $this->assertSame("{\n  \"schemaVersion\": 1,\n  \"version\": \"0.2.0\",\n  \"x\": [1]\n}\n", ReleaseLib::setCapabilitiesVersion($json, '0.2.0'));
    }

    public function testChangelogMovesUnreleasedUnderTheNewVersion(): void
    {
        $text = "# Changelog\n\n## Unreleased\n\n- Added x.\n\n## 0.1.0\n\n- First.\n";
        $result = ReleaseLib::rewriteChangelog($text, '0.1.1', '2026-11-26');
        $this->assertTrue($result['changed']);
        $this->assertSame("# Changelog\n\n## Unreleased\n\n## 0.1.1 - 2026-11-26\n\n- Added x.\n\n## 0.1.0\n\n- First.\n", $result['text']);
    }

    public function testChangelogRefusesAnEmptyUnreleasedSection(): void
    {
        $text = "# Changelog\n\n## Unreleased\n\n## 0.1.0\n\n- First.\n";
        $this->expectException(ReleaseError::class);
        $this->expectExceptionMessage('empty "## Unreleased"');
        ReleaseLib::rewriteChangelog($text, '0.1.1', '2026-11-26');
    }

    public function testChangelogRefusesAVersionThatIsAlreadyThere(): void
    {
        $this->expectException(ReleaseError::class);
        $this->expectExceptionMessage('already has an entry for 0.1.0');
        ReleaseLib::rewriteChangelog("# Changelog\n\n## Unreleased\n\n- x\n\n## 0.1.0\n\n- First.\n", '0.1.0', '2026-11-26');
    }

    public function testChangelogWithoutUnreleasedDatesTheMatchingTopEntry(): void
    {
        $result = ReleaseLib::rewriteChangelog("# Changelog\n\n## 0.1.0\n\n- First.\n", '0.1.0', '2026-11-26');
        $this->assertSame("# Changelog\n\n## Unreleased\n\n## 0.1.0 - 2026-11-26\n\n- First.\n", $result['text']);
    }

    public function testChangelogRefusesAnUnsafeRewrite(): void
    {
        $this->expectException(ReleaseError::class);
        ReleaseLib::rewriteChangelog("# Changelog\n\n## 0.1.0\n\n- First.\n", '0.2.0', '2026-11-26');
    }

    public function testPrereleaseLeavesTheChangelogAlone(): void
    {
        $text = "# Changelog\n\n## Unreleased\n\n- x\n";
        $result = ReleaseLib::rewriteChangelog($text, '0.2.0-beta.0', '2026-11-26');
        $this->assertFalse($result['changed']);
        $this->assertSame($text, $result['text']);
    }

    public function testSecretsAreScrubbedFromText(): void
    {
        $scrubbed = ReleaseLib::scrubSecrets('token=SECRET123 and Bearer abcdef', ['SECRET123']);
        $this->assertStringNotContainsString('SECRET123', $scrubbed);
        $this->assertStringNotContainsString('abcdef', $scrubbed);
        $this->assertStringContainsString('[REDACTED]', $scrubbed);
    }

    public function testArchiveCheck(): void
    {
        $good = ['LICENSE', 'README.md', 'CHANGELOG.md', 'AGENTS.md', 'composer.json', 'bin/', 'bin/filevora', 'src/', 'src/functions.php', 'src/Support.php', 'docs/agents/capabilities.json'];
        $this->assertSame([], ReleaseLib::verifyArchiveFiles($good));

        $bad = [...$good, 'tests/TestCase.php', 'docker/Dockerfile', '.github/workflows/ci.yml', '.env.local'];
        $problems = ReleaseLib::verifyArchiveFiles($bad);
        $this->assertContains('unexpected file tests/TestCase.php', $problems);
        $this->assertContains('unexpected file docker/Dockerfile', $problems);
        $this->assertContains('unexpected file .github/workflows/ci.yml', $problems);
        $this->assertContains('unexpected file .env.local', $problems);

        $this->assertContains('missing composer.json', ReleaseLib::verifyArchiveFiles(['LICENSE']));
    }

    public function testRepositoryIsReadyForPackagist(): void
    {
        $root = dirname(__DIR__, 2);
        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertArrayNotHasKey('version', $composer, 'Packagist reads the version from the git tag.');
        $this->assertSame(Support::VERSION, ReleaseLib::readSupportVersion((string) file_get_contents($root . '/src/Support.php')));

        $capabilities = json_decode((string) file_get_contents($root . '/docs/agents/capabilities.json'), true);
        $this->assertIsArray($capabilities);
        $this->assertSame(Support::VERSION, $capabilities['version'], 'docs/agents/capabilities.json version must match Support::VERSION.');

        $attributes = (string) file_get_contents($root . '/.gitattributes');
        foreach (['/tests', '/docker', '/scripts', '/.github'] as $path) {
            $this->assertMatchesRegularExpression('#^' . preg_quote($path, '#') . '\s+export-ignore$#m', $attributes);
        }
    }
}
