<?php

declare(strict_types=1);

namespace Filevora\Tests;

use Filevora\Config\Config;

use function Filevora\createFiles;

use Filevora\Errors\FileSdkError;
use Filevora\Server\FileService;
use Filevora\Tests\Support\TestStack;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

/**
 * Base class for all Filevora tests. Build instances with newFiles() or testOptions().
 *
 * Every instance gets stored metadata (SQLite in the default profile, a fresh
 * PostgreSQL schema when FILEVORA_TEST_PROFILE=full), the shared Redis queue,
 * and the shared S3 emulator. storage.root is a temporary directory for the
 * worker lease. env is test, processing.mode is sync, and spawn is never.
 *
 * A test that asserts a `tested` capability in docs/agents/capabilities.json carries a
 * `#[Group('cap:<name>')]` attribute. CapabilityManifestTest checks that every tested
 * capability has at least one such group.
 */
abstract class TestCase extends PhpUnitTestCase
{
    /** @var array{principal: array{id: string, tenantId: string}} */
    protected array $ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        TestStack::resetRedis();
        \Filevora\Testing\LocalStack::resetObjects();
    }

    /**
     * Options for a new test instance. $overrides win.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function testOptions(array $overrides = []): array
    {
        $root = $this->tempDir('filevora-test');
        $base = [
            'env' => 'test',
            'storage' => TestStack::storage($root . '/objects'),
            'metadata' => TestStack::metadata($root),
            'queue' => TestStack::queue(),
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ];

        return array_replace_recursive($base, $overrides);
    }

    /**
     * Minimum options that pass configuration checks without opening storage.
     * The Redis URL is a placeholder string. It is not required to answer.
     *
     * @return array<string, mixed>
     */
    protected function configSkeleton(): array
    {
        $dir = $this->tempDir('filevora-cfg');

        return [
            'env' => 'test',
            'storage' => [
                'driver' => 's3',
                'root' => $dir,
                's3' => [
                    'bucket' => 'filevora-test',
                    'region' => 'us-east-1',
                    'accessKeyId' => 'test',
                    'secretAccessKey' => 'test-secret-value',
                    'forcePathStyle' => true,
                ],
            ],
            'metadata' => ['url' => 'sqlite://' . $dir . '/meta.sqlite'],
            'queue' => ['redisUrl' => 'redis://127.0.0.1:6379'],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, string> $env
     * @return array<string, mixed>
     */
    protected function resolvedConfig(array $options = [], array $env = []): array
    {
        return Config::resolve(array_replace_recursive($this->configSkeleton(), $options), $env);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function newFiles(array $overrides = []): FileService
    {
        return createFiles($this->testOptions($overrides), ['FILES_ENV' => 'test']);
    }

    /**
     * Asserts that $fn throws a FileSdkError with the given stable code.
     *
     * @param callable(): mixed $fn
     */
    protected function assertFileSdkCode(string $code, callable $fn): void
    {
        try {
            $fn();
        } catch (FileSdkError $error) {
            $this->assertSame($code, $error->code, 'Unexpected FileSdkError code.');

            return;
        }

        $this->fail("Expected FileSdkError {$code}, but nothing was thrown.");
    }

    /** Creates a temporary directory that is removed after the test. */
    protected function tempDir(string $prefix = 'filevora-test'): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            self::removeTree($dir);
        }
        $this->tempDirs = [];
        TestStack::dropSchemas();
        parent::tearDown();
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
                continue;
            }
            unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
