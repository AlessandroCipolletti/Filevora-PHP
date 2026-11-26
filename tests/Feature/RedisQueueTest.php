<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;

use Filevora\Server\FileService;

use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\Support\RedisServer;
use Filevora\Tests\TestCase;
use Filevora\Worker\Queue;
use Filevora\Worker\Worker;
use PHPUnit\Framework\Attributes\Group;

/**
 * Exercises the built-in RESP client in Worker/Queue.php against a real redis-server.
 * Skipped when no redis-server binary is on PATH (CI installs one).
 */
final class RedisQueueTest extends TestCase
{
    private ?RedisServer $redis = null;

    protected function tearDown(): void
    {
        $this->redis?->stop();
        $this->redis = null;
        parent::tearDown();
    }

    #[Group('cap:worker-redis')]
    public function testJobsFlowThroughRedisListAndAreAcknowledged(): void
    {
        $files = $this->files();
        $queue = new Queue($files);

        $queue->push('job_redis_1', 'preset', ['fileId' => 'file_x', 'tenantId' => 'acme', 'payload' => ['preset' => 'thumbnail']], 3);
        $stored = $queue->get('job_redis_1');
        $this->assertSame('queued', $stored['state'] ?? null);

        $job = $queue->reserve();
        $this->assertNotNull($job);
        $this->assertSame('job_redis_1', $job->id);
        $this->assertSame('file_x', $job->fileId);
        $this->assertNull($queue->reserve(), 'A reserved job must not be handed out twice.');

        $queue->ack($job, ['ok' => true]);
        $this->assertSame('succeeded', $queue->get('job_redis_1')['state'] ?? null);
    }

    #[Group('cap:worker-redis')]
    public function testLiveProgressIsSharedThroughRedis(): void
    {
        $files = $this->files();
        $queue = new Queue($files);

        $queue->recordProgress('file_progress', 0.5, (int) (microtime(true) * 1000) - 4000, 'processing');
        $progress = $queue->readProgress('file_progress');

        $this->assertEqualsWithDelta(0.5, (float) ($progress['ratio'] ?? 0), 0.001);
        $queue->clearProgress('file_progress');
        $this->assertNull($queue->readProgress('file_progress')['ratio']);
    }

    #[Group('cap:worker-redis')]
    public function testWorkerDrainsRedisQueueForAnUpload(): void
    {
        $files = $this->files();

        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);
        $this->assertNotSame('ready', $uploaded['processingState'], 'Worker mode must not process inline.');

        $stats = (new Worker($files))->run(once: true);

        $this->assertSame(1, $stats['processed']);
        $this->assertSame(1, $stats['succeeded']);
        $after = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $after['processingState']);
        $this->assertContains('thumbnail', array_column($after['variants'], 'name'));
    }

    private function files(): FileService
    {
        $dir = $this->tempDir('filevora-redis');
        $this->redis = RedisServer::startOrNull($dir);
        if ($this->redis === null) {
            $this->markTestSkipped('redis-server is not installed or did not start.');
        }

        return createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'queue' => ['redisUrl' => $this->redis->url],
            'signingSecret' => 'filevora-test-signing-secret',
        ], ['FILES_ENV' => 'test']);
    }
}
