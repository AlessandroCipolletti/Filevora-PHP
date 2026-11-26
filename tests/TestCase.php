<?php

declare(strict_types=1);

namespace Filevora\Tests;

use Filevora\Errors\FileSdkError;
use PHPUnit\Framework\TestCase as PhpUnitTestCase;

/**
 * Base class for all Filevora tests. Tests use a temporary filesystem root, lite metadata,
 * and processing.mode = sync (allowed because env = test). They never need Redis, S3,
 * a database server, ffmpeg, or the network.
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
