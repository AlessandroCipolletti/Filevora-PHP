<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;

use Filevora\Http\SseStream;
use Filevora\Processors\Documents;
use Filevora\Server\FileService;

use function Filevora\Testing\samplePdf;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\Support\TestStack;
use Filevora\Tests\TestCase;
use Filevora\Worker\Worker;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Descriptions run on their own after processing, on every path that ends usable, and report
 * their progress. Gemini is a PSR-18 stub: no test reaches the real API.
 */
final class DescriptionAutomationTest extends TestCase
{
    private FakeGeminiClient $gemini;

    /** @var resource|null */
    private $importServer = null;

    protected function tearDown(): void
    {
        if (is_resource($this->importServer)) {
            proc_terminate($this->importServer);
            proc_close($this->importServer);
        }
        $this->importServer = null;
        parent::tearDown();
    }

    #[Group('cap:description-automation')]
    public function testDefaultPresetTriggersTheDescriptionAndStoresEverything(): void
    {
        $files = $this->files();

        // No `preset`: the default `web-optimized` is the path that used to skip the description.
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        $record = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $record['processingState']);
        $this->assertContains('optimized', array_column($record['variants'], 'name'));
        $this->assertSame('done', $record['description']['status']);
        $this->assertSame(FakeGeminiClient::LONG, $record['description']['long']);
        $this->assertSame(FakeGeminiClient::SHORT, $record['description']['short']);
        $this->assertNull($record['description']['error']);
        $this->assertNotEmpty($record['description']['tags']);
        $this->assertSame(1, $this->gemini->describeCalls);
        $this->assertSame([$uploaded['id']], array_column($this->embeddings($files), 'asset_id'));
    }

    #[Group('cap:description-automation')]
    public function testGlobalFlagAloneRequestsTheDescription(): void
    {
        $files = $this->files(['gemini' => ['describeAssets' => true]]);

        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);

        $this->assertSame('done', $files->get($uploaded['id'], $this->ctx)['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);
    }

    #[Group('cap:description-automation')]
    public function testAnAssetThatNeverAskedIsNotDescribed(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);

        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);
        (new Worker($files))->run(once: true);

        $record = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $record['processingState']);
        $this->assertArrayNotHasKey('description', $record);
        $this->assertNull($files->queue()->get('describe_' . $uploaded['id']));
        $this->assertSame(0, $this->gemini->describeCalls);
    }

    #[Group('cap:description-automation')]
    public function testADescriptionThatIsDoneIsNeverRequestedAgain(): void
    {
        $files = $this->files();
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);
        $this->assertSame(1, $this->gemini->describeCalls);

        $files->maybeDescribe($uploaded['id'], true);
        $files->runDescription($uploaded['id'], true);

        $this->assertSame(1, $this->gemini->describeCalls);
        $this->assertSame('done', $files->get($uploaded['id'], $this->ctx)['description']['status']);
    }

    #[Group('cap:description-automation')]
    public function testAQueuedDescriptionJobIsNotDuplicated(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        // Run the preset job only. It queues the description job.
        $first = (new Worker($files))->run(maxJobs: 1);
        $this->assertSame(1, $first['processed']);
        $this->assertSame('queued', $files->queue()->get('describe_' . $uploaded['id'])['state'] ?? null);

        $files->maybeDescribe($uploaded['id'], true);
        $files->maybeDescribe($uploaded['id'], true);

        $second = (new Worker($files))->run(once: true);
        $this->assertSame(1, $second['processed'], 'Exactly one description job must be queued.');
        $this->assertSame(1, $this->gemini->describeCalls);
        $this->assertSame('done', $files->get($uploaded['id'], $this->ctx)['description']['status']);
    }

    #[Group('cap:description-automation')]
    public function testARejectedScanNeverReachesGemini(): void
    {
        $files = $this->files([
            'safety' => ['scanner' => new class () {
                public function scan(\Psr\Http\Message\StreamInterface $stream): string
                {
                    $stream->getContents();

                    return 'infected';
                }
            }],
        ]);

        $uploaded = uploadBytes($files, 'bad.csv', 'text/csv', "infected\n", $this->ctx, ['describe' => true]);

        $record = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('quarantined', $record['processingState']);
        $this->assertSame(0, $this->gemini->describeCalls);
        $this->assertNull($files->queue()->get('describe_' . $uploaded['id']));
        $snapshot = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame('quarantined', $snapshot['state']);
        $this->assertTrue($snapshot['terminal']);
        $this->assertSame('MALWARE_DETECTED', $snapshot['errorCode']);
    }

    #[Group('cap:description-automation')]
    public function testAFailedDescriptionLeavesTheAssetReady(): void
    {
        $files = $this->files();
        $this->gemini->describeMode = 'reject';

        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        $record = $files->get($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $record['processingState']);
        $this->assertContains('optimized', array_column($record['variants'], 'name'));
        $this->assertSame('failed', $record['description']['status']);
        $this->assertIsString($record['description']['error']);
        $this->assertNotSame('', $record['description']['error']);
        $this->assertStringNotContainsString('test-key', (string) $record['description']['error']);
    }

    #[Group('cap:description-automation')]
    public function testARetryableFailureStaysPendingUntilTheLastAttempt(): void
    {
        $files = $this->files([
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'queue' => ['maxAttempts' => 2, 'backoffBaseMs' => 1],
        ]);
        $this->gemini->describeMode = 'unavailable';
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        (new Worker($files))->run(once: true);
        $snapshot = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame(['status' => 'pending', 'terminal' => false], $snapshot['description'], 'A retry is still coming.');
        $this->assertSame('ready', $snapshot['state']);

        usleep(1_200_000); // The retry delay is rounded up to one second.
        (new Worker($files))->run(once: true);
        $snapshot = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame(['status' => 'failed', 'terminal' => true, 'errorCode' => 'DESCRIPTION_FAILED'], $snapshot['description']);
        $this->assertSame('ready', $snapshot['state']);
    }

    #[Group('cap:description-progress')]
    public function testSnapshotHasNoDescriptionBlockWhenNothingWasRequested(): void
    {
        $files = $this->files();
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);

        $snapshot = $files->processingSnapshot($uploaded['id'], $this->ctx);

        $this->assertArrayNotHasKey('description', $snapshot);
        $this->assertTrue($snapshot['terminal']);
        $this->assertSame('ready', $snapshot['state']);
    }

    #[Group('cap:description-progress')]
    public function testSnapshotReportsPendingThenDoneWithoutChangingProcessingFields(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        $queued = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame(['status' => 'pending', 'terminal' => false], $queued['description']);
        $this->assertFalse($queued['terminal']);

        (new Worker($files))->run(maxJobs: 1);
        $ready = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame('ready', $ready['state']);
        $this->assertTrue($ready['terminal'], 'terminal keeps its processing-only meaning.');
        $this->assertSame(['status' => 'pending', 'terminal' => false], $ready['description']);

        (new Worker($files))->run(once: true);
        $done = $files->processingSnapshot($uploaded['id'], $this->ctx);
        $this->assertSame(['status' => 'done', 'terminal' => true], $done['description']);
        $this->assertSame($ready['state'], $done['state']);
        $this->assertSame($ready['phase'], $done['phase']);
        $this->assertSame($ready['percentage'], $done['percentage']);
        $this->assertSame($ready['terminal'], $done['terminal']);
    }

    #[Group('cap:description-progress')]
    public function testFailedSnapshotCarriesOnlyASanitizedErrorCode(): void
    {
        $files = $this->files();
        $this->gemini->describeMode = 'reject';
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        $snapshot = $files->processingSnapshot($uploaded['id'], $this->ctx);

        $this->assertSame(['status' => 'failed', 'terminal' => true, 'errorCode' => 'DESCRIPTION_FAILED'], $snapshot['description']);
        $this->assertStringNotContainsString('Gemini', (string) json_encode($snapshot));
        $this->assertStringNotContainsString('test-key', (string) json_encode($snapshot));
    }

    #[Group('cap:description-progress')]
    public function testProgressStreamStaysOpenUntilTheDescriptionIsFinal(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);
        (new Worker($files))->run(maxJobs: 1);

        $stream = $files->watchProgress($uploaded['id'], $this->ctx, ['intervalMs' => 10]);
        $first = $stream->current();
        $this->assertSame('ready', $first['state']);
        $this->assertTrue($first['terminal']);
        $this->assertSame('pending', $first['description']['status']);

        // Processing is over, but the stream is not: the description lands next.
        (new Worker($files))->run(once: true);
        $stream->next();
        $this->assertTrue($stream->valid(), 'The stream must still be open after the processing-terminal frame.');
        $this->assertSame('done', $stream->current()['description']['status']);
        $stream->next();
        $this->assertFalse($stream->valid(), 'The stream closes once the description is final.');
    }

    #[Group('cap:description-progress')]
    public function testProgressStreamClosesAtTheEndOfProcessingWhenNoDescriptionWasRequested(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);
        (new Worker($files))->run(once: true);

        $stream = $files->watchProgress($uploaded['id'], $this->ctx, ['intervalMs' => 10]);
        $frames = iterator_to_array($stream, false);

        $this->assertCount(1, $frames);
        $this->assertSame('ready', $frames[0]['state']);
        $this->assertArrayNotHasKey('description', $frames[0]);
    }

    #[Group('cap:description-progress')]
    public function testSseBodyEndsWithTheFinalDescriptionFrame(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);
        (new Worker($files))->run(once: true);

        $body = (string) new SseStream($files->watchProgress($uploaded['id'], $this->ctx, ['intervalMs' => 10]));

        $this->assertStringContainsString('"description":{"status":"done","terminal":true}', $body);
    }

    #[Group('cap:description-progress')]
    public function testDescriptionWebhooksAreSignedAndCarryTheSnapshot(): void
    {
        $files = $this->files(['webhooks' => ['url' => 'https://hooks.example.test/filevora', 'secret' => 'wh-secret']]);

        uploadBytes($files, 'ok.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);
        $this->gemini->describeMode = 'reject';
        uploadBytes($files, 'bad.png', 'image/png', samplePng(), $this->ctx, ['describe' => true]);

        $completed = $this->webhooksFor('description.completed');
        $failed = $this->webhooksFor('description.failed');
        $this->assertCount(1, $completed);
        $this->assertCount(1, $failed);
        foreach ([$completed[0], $failed[0]] as $request) {
            $timestamp = $request->getHeaderLine('x-filevora-timestamp');
            $body = (string) $request->getBody();
            $this->assertSame('sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, 'wh-secret'), $request->getHeaderLine('x-filevora-signature'));
        }
        $this->assertSame(['status' => 'done', 'terminal' => true], json_decode((string) $completed[0]->getBody(), true)['description']);
        $this->assertSame(
            ['status' => 'failed', 'terminal' => true, 'errorCode' => 'DESCRIPTION_FAILED'],
            json_decode((string) $failed[0]->getBody(), true)['description'],
        );
    }

    #[Group('cap:description-automation')]
    public function testAPresetThatDoesNotApplyStillDescribes(): void
    {
        $files = $this->files();

        // `pdf-text` has nothing to do for an image, so processing never runs. The description still must.
        $uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['describe' => true, 'preset' => 'pdf-text']);

        $this->assertSame('done', $files->get($uploaded['id'], $this->ctx)['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);
    }

    #[Group('cap:description-automation')]
    public function testRemoteImportDescribesTheImportedAsset(): void
    {
        $port = $this->startImportServer();
        $files = $this->files(['remote' => ['allowPrivate' => true, 'allowedPorts' => [$port]]]);

        $created = $files->createFromUrl(['url' => 'http://127.0.0.1:' . $port . '/photo.png', 'describe' => true], $this->ctx);

        $record = $files->get($created['id'], $this->ctx);
        $this->assertSame('ready', $record['processingState']);
        $this->assertSame('done', $record['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);
    }

    #[Group('cap:description-automation')]
    public function testTransformIntoANewAssetDescribesTheCopy(): void
    {
        $files = $this->files();
        $source = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);
        $this->assertSame(0, $this->gemini->describeCalls);

        $result = $files->transform($source['id'], [
            'operations' => [['op' => 'image.resize', 'width' => 16, 'fit' => 'contain']],
            'replace' => false,
            'describe' => true,
        ], $this->ctx);

        $copy = $files->get($result['assetId'], $this->ctx);
        $this->assertNotSame($source['id'], $copy['id']);
        $this->assertSame('ready', $copy['processingState']);
        $this->assertSame('done', $copy['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);
        $this->assertArrayNotHasKey('description', $files->get($source['id'], $this->ctx));
    }

    #[Group('cap:description-automation')]
    public function testTransformInPlaceDescribesInWorkerMode(): void
    {
        $files = $this->files(['processing' => ['mode' => 'worker', 'spawn' => 'never']]);
        $source = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $this->ctx);
        (new Worker($files))->run(once: true);

        $files->transform($source['id'], [
            'operations' => [['op' => 'image.resize', 'width' => 16, 'fit' => 'contain']],
            'describe' => true,
        ], $this->ctx);
        $this->assertSame(['status' => 'pending', 'terminal' => false], $files->processingSnapshot($source['id'], $this->ctx)['description']);
        (new Worker($files))->run(once: true);

        $this->assertSame('done', $files->get($source['id'], $this->ctx)['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);
    }

    #[Group('cap:description-automation')]
    public function testMergeAndSplitDescribeTheirOutputs(): void
    {
        if (!Documents::commandExists('qpdf') && !Documents::commandExists('gs')) {
            $this->markTestSkipped('PDF merge and split need qpdf or ghostscript.');
        }
        $files = $this->files();
        $a = uploadBytes($files, 'a.pdf', 'application/pdf', samplePdf(), $this->ctx);
        $b = uploadBytes($files, 'b.pdf', 'application/pdf', samplePdf(), $this->ctx);

        $merged = $files->mergePdfs([$a['id'], $b['id']], $this->ctx, true);
        $this->assertSame('done', $files->get($merged['assetId'], $this->ctx)['description']['status']);
        $this->assertSame(1, $this->gemini->describeCalls);

        // Split the merged file: qpdf wrote it, so it is a well-formed PDF (the hand-written sample is not).
        $split = $files->splitPdf($merged['assetId'], [[1], [2]], $this->ctx, true);
        foreach ($split['assetIds'] as $id) {
            $this->assertSame('done', $files->get($id, $this->ctx)['description']['status']);
        }
        $this->assertSame(1 + count($split['assetIds']), $this->gemini->describeCalls);
    }

    /**
     * Descriptions use the host database. The full profile uses PostgreSQL.
     * The default profile uses the SQLite file from testOptions().
     *
     * @param array<string, mixed> $overrides
     */
    private function files(array $overrides = []): FileService
    {
        $this->gemini = new FakeGeminiClient();
        $options = $this->testOptions(array_replace_recursive([
            'gemini' => ['apiKey' => 'test-key', 'embeddingDimensions' => 8, 'retryDelayMs' => 1],
        ], $overrides));
        if (!TestStack::isFull()) {
            $options['metadata'] = ['mode' => 'stored', 'url' => 'sqlite://' . $this->tempDir() . '/meta.sqlite'];
        }

        return createFiles($options, ['FILES_ENV' => 'test'], null, $this->gemini);
    }

    /** @return list<array<string, mixed>> */
    private function embeddings(FileService $files): array
    {
        return $files->store()->scanEmbeddings('acme', 'gemini-embedding-2', 8, null, 50);
    }

    /** @return list<RequestInterface> */
    private function webhooksFor(string $event): array
    {
        return array_values(array_filter(
            $this->gemini->webhooks,
            static fn (RequestInterface $request): bool => $request->getHeaderLine('x-filevora-event') === $event,
        ));
    }

    private function startImportServer(): int
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('Remote import needs the curl extension.');
        }
        $root = $this->tempDir('fv-import');
        file_put_contents($root . '/photo.png', samplePng());
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        $this->assertNotFalse($probe, (string) $err);
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        $this->assertIsResource($process);
        $this->importServer = $process;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return $port;
            }
            usleep(50_000);
        }
        $this->fail('The import test server did not start.');
    }
}

/**
 * PSR-18 stub for Gemini and webhook receivers. Gemini calls are routed by URL. Everything else is
 * recorded as a webhook delivery and answered with 204.
 */
final class FakeGeminiClient implements ClientInterface
{
    public const LONG = 'A red rectangle on a plain background.';
    public const SHORT = 'A red rectangle.';

    public int $describeCalls = 0;
    public int $embedCalls = 0;

    /** 'ok', 'reject' (HTTP 400, not retryable) or 'unavailable' (HTTP 503, retryable). */
    public string $describeMode = 'ok';

    /** @var list<RequestInterface> */
    public array $webhooks = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $url = (string) $request->getUri();
        if (str_contains($url, ':generateContent')) {
            $this->describeCalls++;
            if ($this->describeMode === 'reject') {
                return new Response(400, [], '{"error":{"message":"rejected with key test-key"}}');
            }
            if ($this->describeMode === 'unavailable') {
                return new Response(503);
            }
            $payload = json_encode([
                'description_long' => self::LONG,
                'description_short' => self::SHORT,
                'tags' => [['tag' => 'red', 'category' => 'color']],
            ], JSON_THROW_ON_ERROR);

            return new Response(200, [], json_encode(['candidates' => [['content' => ['parts' => [['text' => $payload]]]]]], JSON_THROW_ON_ERROR));
        }
        if (str_contains($url, ':embedContent')) {
            $this->embedCalls++;

            return new Response(200, [], json_encode(['embedding' => ['values' => array_fill(0, 8, 0.5)]], JSON_THROW_ON_ERROR));
        }
        $this->webhooks[] = $request;

        return new Response(204);
    }
}
