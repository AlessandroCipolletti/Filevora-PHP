<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Stored mode against a real PostgreSQL or MySQL server. Each test needs a URL in the
 * environment and is skipped otherwise:
 *
 *   FILEVORA_TEST_POSTGRES_URL=postgres://user:pass@127.0.0.1:5432/filevora_test
 *   FILEVORA_TEST_MYSQL_URL=mysql://user:pass@127.0.0.1:3306/filevora_test
 *
 * PostgreSQL tests use a fresh schema per test. MySQL tests use the database named in
 * the URL, and migrate() creates the filevora tables when they are missing. CI provides
 * both servers as service containers.
 */
final class SqlStoreServerTest extends TestCase
{
    #[Group('cap:stored-postgres')]
    public function testPostgresStoredModeMigratesAndRoundTripsAnUpload(): void
    {
        $url = (string) getenv('FILEVORA_TEST_POSTGRES_URL');
        if ($url === '') {
            $this->markTestSkipped('Set FILEVORA_TEST_POSTGRES_URL to run the PostgreSQL stored-mode test.');
        }

        $schema = 'fv_test_' . bin2hex(random_bytes(4));
        $files = $this->storedFiles($url, $schema);

        $this->assertStoredRoundTrip($files);
    }

    #[Group('cap:stored-mysql')]
    public function testMysqlStoredModeMigratesAndRoundTripsAnUpload(): void
    {
        $url = (string) getenv('FILEVORA_TEST_MYSQL_URL');
        if ($url === '') {
            $this->markTestSkipped('Set FILEVORA_TEST_MYSQL_URL to run the MySQL stored-mode test.');
        }

        $files = $this->storedFiles($url, null);

        $this->assertStoredRoundTrip($files);
    }

    private function storedFiles(string $url, ?string $schema): \Filevora\Server\FileService
    {
        $metadata = ['mode' => 'stored', 'url' => $url];
        if ($schema !== null) {
            $metadata['schema'] = $schema;
        }

        return createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $this->tempDir('filevora-sql') . '/objects'],
            'metadata' => $metadata,
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ], ['FILES_ENV' => 'test']);
    }

    private function assertStoredRoundTrip(\Filevora\Server\FileService $files): void
    {
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);

        $this->assertSame('ready', $uploaded['processingState']);
        $loaded = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame($uploaded['id'], $loaded['id']);
        $this->assertContains('thumbnail', array_column($loaded['variants'], 'name'));
        $this->assertContains($uploaded['id'], $files->listAssetIds(['limit' => 10], $this->ctx)['assetIds']);
    }
}
