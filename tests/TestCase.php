<?php

declare(strict_types=1);

namespace Filevora\Tests;

use function Filevora\createFiles;

use Filevora\Errors\FileSdkError;
use Filevora\Server\FileService;
use Filevora\Tests\Support\TestStack;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

/**
 * Base class for all Filevora tests. Build instances with newFiles() or testOptions(), which
 * apply the active profile from tests/Support/TestStack.php:
 *
 * - default: lite metadata and the filesystem queue (needs only PHP);
 * - FILEVORA_TEST_PROFILE=full: stored metadata on PostgreSQL and the Redis queue
 *   (`docker compose run --rm tests`).
 *
 * Objects always live in a temporary filesystem root, and env = test allows processing.mode = sync.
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
    }

    /**
     * Options for a new test instance: temporary filesystem objects, sync processing, the test
     * signing secret, and the metadata and queue of the active profile. $overrides win.
     * Pass $useStack = false to force lite metadata and the filesystem queue.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    protected function testOptions(array $overrides = [], bool $useStack = true): array
    {
        $root = $this->tempDir('filevora-test');
        $base = [
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $root . '/objects'],
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ];
        if ($useStack) {
            $stack = array_filter(['metadata' => TestStack::metadata(), 'queue' => TestStack::queue()]);
            $base = array_replace_recursive($base, $stack);
        }

        return array_replace_recursive($base, $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    protected function newFiles(array $overrides = [], bool $useStack = true): FileService
    {
        return createFiles($this->testOptions($overrides, $useStack), ['FILES_ENV' => 'test']);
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
