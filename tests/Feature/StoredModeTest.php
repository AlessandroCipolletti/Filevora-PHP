<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;
use function Filevora\fail;
use function Filevora\isFileSdkError;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class StoredModeTest extends TestCase
{
    #[Group('cap:stored-sqlite')]
    #[Group('cap:list-asset-ids')]
    public function testSqliteStoredModeMigratesUploadsAndListsIds(): void
    {
        $dir = $this->tempDir();
        $stored = createFiles([
            'env' => 'test',
            'metadata' => ['mode' => 'stored', 'url' => 'sqlite://' . $dir . '/meta.sqlite'],
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
        ], []);

        $migrated = $stored->migrate();
        $this->assertTrue($migrated['ok']);
        $this->assertSame('stored', $migrated['mode']);

        $file = uploadBytes($stored, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);
        $ids = $stored->listAssetIds(['limit' => 10], $this->ctx);

        $this->assertSame([$file['id']], $ids['assetIds']);
    }

    #[Group('cap:doctor')]
    public function testDoctorPassesWithFilesystemDefaults(): void
    {
        $dir = $this->tempDir();
        $files = createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
        ], []);

        $this->assertTrue($files->doctor()['ok']);
    }

    public function testFailHelperBuildsAFileSdkError(): void
    {
        $this->assertTrue(isFileSdkError(fail('NOT_FOUND')));
    }
}
