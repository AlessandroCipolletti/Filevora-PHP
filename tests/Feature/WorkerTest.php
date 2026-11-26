<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use Filevora\Worker\Worker;
use PHPUnit\Framework\Attributes\Group;

final class WorkerTest extends TestCase
{
    #[Group('cap:worker-filesystem-queue')]
    public function testWorkerDrainsTheFilesystemQueueOnce(): void
    {
        $dir = $this->tempDir();
        $files = createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ], ['FILES_ENV' => 'test']);

        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);
        $this->assertNotSame('ready', $uploaded['processingState'], 'Worker mode must not process inline.');

        $stats = (new Worker($files))->run(once: true);

        $this->assertSame(1, $stats['processed']);
        $this->assertSame(1, $stats['succeeded']);
        $this->assertSame(0, $stats['failed']);
        $after = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $after['processingState']);
        $this->assertContains('thumbnail', array_column($after['variants'], 'name'));
    }
}
