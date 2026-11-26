<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;

use Filevora\Http\Handler;
use Filevora\Server\FileService;

use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ServerRequestInterface;

final class ProgressSseAndAsyncWorkerTest extends TestCase
{
    #[Group('cap:sse-progress')]
    #[Group('cap:worker-filesystem-queue')]
    public function testAutoSpawnedBackgroundWorkerUpdatesApiProcessOverSse(): void
    {
        $dir = $this->tempDir('fv-async');
        $options = [
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'on-demand'],
            'signingSecret' => 'filevora-test-signing-secret',
        ];
        $apiFiles = createFiles($options, ['FILES_ENV' => 'test']);
        $handler = $this->makeHandler($apiFiles);

        try {
            $uploaded = uploadBytes($apiFiles, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);
            // Main API call returns immediately while the detached worker processes in background.
            $this->assertSame('verified', $uploaded['uploadState']);

            $response = $handler->handle(new ServerRequest('GET', 'http://localhost/api/files/files/' . $uploaded['id'] . '/progress?intervalMs=40', [
                'x-user' => 'user-1',
                'x-tenant' => 'acme',
                'accept' => 'text/event-stream',
            ]));

            $this->assertSame(200, $response->getStatusCode());
            $this->assertStringStartsWith('text/event-stream', $response->getHeaderLine('content-type'));
            $this->assertSame('no', $response->getHeaderLine('x-accel-buffering'));

            $events = $this->parseSse((string) $response->getBody());
            $this->assertNotEmpty($events);
            $last = $events[array_key_last($events)];
            $this->assertTrue($last['terminal']);
            $this->assertSame('ready', $last['state']);
            $this->assertArrayHasKey('thumbnail', $last['versions'] ?? []);
            $this->assertArrayHasKey('_original', $last['versions'] ?? []);

            // Verify LiteStore in the API process refreshed across processes via .filevora/generation.
            $reloaded = $apiFiles->get($uploaded['id'], $this->ctx);
            $this->assertSame('ready', $reloaded['processingState']);
            $this->assertContains('thumbnail', array_column($reloaded['variants'], 'name'));
        } finally {
            $this->stopSpawnedWorker($dir . '/objects/.filevora/worker-lease.json');
        }
    }

    #[Group('cap:sse-progress')]
    public function testSseStreamsLivePercentageAndEtaFromSeparateWorkerProcess(): void
    {
        $dir = $this->tempDir('fv-sse');
        $options = [
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ];
        $apiFiles = createFiles($options, ['FILES_ENV' => 'test']);
        $handler = $this->makeHandler($apiFiles);

        $uploaded = uploadBytes($apiFiles, 'clip.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'pdf-text']);
        // Mark as video in metadata so detailed progress is streamed (non-quiet) while test.hold runs.
        $apiFiles->store()->updateAsset($uploaded['id'], [
            'detected_mime' => 'video/mp4',
            'processing_state' => 'queued',
        ]);
        $apiFiles->queue()->push('hold_' . $uploaded['id'], 'test.hold', [
            'type' => 'test.hold',
            'fileId' => $uploaded['id'],
            'tenantId' => 'acme',
            'payload' => ['delayMs' => 360, 'steps' => [0.25, 0.70]],
            'schemaVersion' => 1,
        ], 1);

        $configPath = $dir . '/worker-config.json';
        file_put_contents($configPath, json_encode($options + ['singleHostAcknowledged' => true]));
        $bin = dirname(__DIR__, 2) . '/bin/filevora';
        $proc = proc_open(
            [PHP_BINARY, $bin, 'worker', '--max-jobs=1', '--config=' . $configPath],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        $this->assertIsResource($proc);

        try {
            $response = $handler->handle(new ServerRequest('GET', 'http://localhost/api/files/files/' . $uploaded['id'] . '/progress?intervalMs=25', [
                'x-user' => 'user-1',
                'x-tenant' => 'acme',
                'accept' => 'text/event-stream',
            ]));

            $events = $this->parseSse((string) $response->getBody());
            $this->assertGreaterThanOrEqual(2, count($events), 'Expected intermediate + terminal SSE frames.');

            $percentages = array_values(array_filter(array_column($events, 'percentage'), static fn ($v) => $v !== null));
            $this->assertNotEmpty($percentages, 'Expected live percentage updates during processing.');

            $etas = array_values(array_filter(array_column($events, 'etaMs'), static fn ($v) => $v !== null));
            $this->assertNotEmpty($etas, 'Expected live ETA updates during processing.');

            $last = $events[array_key_last($events)];
            $this->assertTrue($last['terminal']);
            $this->assertSame('ready', $last['state']);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }

    #[Group('cap:sse-progress')]
    public function testProgressNegotiatesJsonSnapshotAndReportsUploadPercentage(): void
    {
        $files = createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $this->tempDir('fv-prog') . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'upload' => ['chunkBytes' => 65536],
            'signingSecret' => 'filevora-test-signing-secret',
        ], ['FILES_ENV' => 'test']);
        $handler = $this->makeHandler($files);

        $payload = str_repeat('x', 131072);
        $session = $files->createUploadSession([
            'filename' => 'photo.png',
            'mimeType' => 'image/png',
            'bytes' => strlen($payload),
        ], $this->ctx);
        $files->writePart($session['id'], 1, substr($payload, 0, 65536), $this->ctx);

        $response = $handler->handle(new ServerRequest('GET', 'http://localhost/api/files/files/' . $session['assetId'] . '/progress', [
            'x-user' => 'user-1',
            'x-tenant' => 'acme',
            'accept' => 'application/json',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('application/json', $response->getHeaderLine('content-type'));
        $snapshot = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('upload', $snapshot['phase']);
        $this->assertSame(50, $snapshot['percentage']);
        $this->assertFalse($snapshot['terminal']);
        $this->assertFalse($snapshot['quiet']);
    }

    private function makeHandler(FileService $files): Handler
    {
        return createFilesHandler([
            'files' => $files,
            'basePath' => '/api/files',
            'authenticate' => static fn (ServerRequestInterface $req) => $req->hasHeader('x-user') ? [
                'id' => $req->getHeaderLine('x-user'),
                'tenantId' => $req->getHeaderLine('x-tenant'),
            ] : null,
            'authorize' => static fn () => true,
            'policy' => static fn () => [],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function parseSse(string $raw): array
    {
        $events = [];
        foreach (explode("\n\n", $raw) as $frame) {
            $dataLines = [];
            foreach (explode("\n", trim($frame)) as $line) {
                if (str_starts_with($line, 'data:')) {
                    $dataLines[] = trim(substr($line, 5));
                }
            }
            if ($dataLines !== []) {
                $decoded = json_decode(implode("\n", $dataLines), true);
                if (is_array($decoded)) {
                    $events[] = $decoded;
                }
            }
        }

        return $events;
    }

    private function stopSpawnedWorker(string $leasePath): void
    {
        if (!is_file($leasePath) || !function_exists('posix_kill')) {
            return;
        }
        $lease = json_decode((string) @file_get_contents($leasePath), true);
        $pid = is_array($lease) ? (int) ($lease['pid'] ?? 0) : 0;
        if ($pid > 0) {
            @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
        }
    }
}
