<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Client\UploadClient;

use function Filevora\createFiles;

use Filevora\Support;

use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\Support\TestStack;
use Filevora\Tests\TestCase;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class ParityPortsTest extends TestCase
{
    #[Group('cap:list-basic-filters')]
    public function testListFiltersByUpdatedTimeAndVariantSize(): void
    {
        $files = $this->newFiles();
        $wide = uploadBytes($files, 'wide.png', 'image/png', samplePng(), $this->ctx);
        $narrow = uploadBytes($files, 'narrow.png', 'image/png', samplePng(), $this->ctx);
        $files->store()->updateAsset($wide['id'], ['updated_at' => '2020-01-01T00:00:00.000Z']);
        $files->store()->updateAsset($narrow['id'], ['updated_at' => '2024-06-01T00:00:00.000Z']);
        $this->variant($files, $wide['id'], 1920, 1080, 8000);
        $this->variant($files, $narrow['id'], 320, 240, 1000);

        $old = $files->list(['updatedTo' => '2021-01-01T00:00:00.000Z'], $this->ctx);
        $this->assertSame([$wide['id']], array_column($old['items'], 'id'));
        $recent = $files->list(['updatedFrom' => '2024-01-01T00:00:00.000Z'], $this->ctx);
        $this->assertSame([$narrow['id']], array_column($recent['items'], 'id'));
        $this->assertSame([$wide['id']], array_column($files->list(['widthMin' => 1280], $this->ctx)['items'], 'id'));
        $this->assertSame([$wide['id']], array_column($files->list(['durationMin' => 5000], $this->ctx)['items'], 'id'));
        $this->assertSame([$narrow['id']], array_column($files->list(['durationMax' => 2000, 'heightMin' => 200], $this->ctx)['items'], 'id'));
    }

    #[Group('cap:list-description-filters')]
    public function testDescriptionQueryMatchesEveryWordInTheDescriptions(): void
    {
        $files = $this->stored();
        $hit = uploadBytes($files, 'named.png', 'image/png', samplePng(), $this->ctx);
        $miss = uploadBytes($files, 'other.png', 'image/png', samplePng(), $this->ctx);
        $files->store()->updateAsset($hit['id'], [
            'description_short' => 'A red rectangle.',
            'description_long' => 'Calm landscape at dusk.',
            'description_status' => 'done',
        ]);
        $files->store()->replaceTags($hit['id'], [['tag' => 'calm', 'category' => 'emotion']]);
        $files->store()->updateAsset($miss['id'], [
            'description_short' => 'A red rectangle.',
            'description_long' => 'No landscape here.',
            'description_status' => 'done',
        ]);

        $page = $files->list(['q' => 'calm landscape'], $this->ctx);
        $this->assertSame([$hit['id']], array_column($page['items'], 'id'));
        $this->assertSame([], $files->list(['q' => 'calm missing'], $this->ctx)['items']);
        $this->assertSame([$hit['id']], array_column($files->list(['tags' => 'calm'], $this->ctx)['items'], 'id'));
    }

    #[Group('cap:semantic-search')]
    public function testSemanticSearchPagesWithACursorAndRejectsAMismatch(): void
    {
        $gemini = new VectorClient();
        $files = $this->stored($gemini);
        $ids = [];
        foreach (['a.png' => [1.0, 0.0], 'b.png' => [0.8, 0.6], 'c.png' => [0.6, 0.8]] as $name => $vector) {
            $uploaded = uploadBytes($files, $name, 'image/png', samplePng(), $this->ctx);
            $ids[] = $uploaded['id'];
            $files->store()->putEmbedding([
                'asset_id' => $uploaded['id'],
                'tenant_id' => 'acme',
                'model' => 'gemini-embedding-2',
                'dimensions' => 2,
                'embedding' => pack('g*', ...$vector),
                'source' => 'description',
                'content_hash' => 'hash',
                'embedded_at' => Support::nowIso(),
            ]);
        }
        sort($ids);

        $first = $files->semanticSearch(['query' => 'red', 'limit' => 1, 'minScore' => 0.5, 'maxResults' => 10], $this->ctx);
        $this->assertCount(1, $first['items']);
        $this->assertNotNull($first['nextCursor']);
        $second = $files->semanticSearch([
            'query' => 'red',
            'limit' => 1,
            'minScore' => 0.5,
            'maxResults' => 10,
            'cursor' => $first['nextCursor'],
        ], $this->ctx);
        $this->assertCount(1, $second['items']);
        $this->assertNotSame($first['items'][0]['file']['id'], $second['items'][0]['file']['id']);
        $this->assertFileSdkCode('SEMANTIC_SEARCH_QUERY_INVALID', fn () => $files->semanticSearch([
            'query' => 'different',
            'limit' => 1,
            'minScore' => 0.5,
            'maxResults' => 10,
            'cursor' => $first['nextCursor'],
        ], $this->ctx));
    }

    #[Group('cap:retention')]
    public function testRetentionDeletesOldOrphansAndKeepsAFolderWithAnOriginal(): void
    {
        $files = $this->newFiles([
            'retention' => [
                'enabled' => true,
                'maxAgeDays' => 30,
                'gracePeriodDays' => 7,
                'cleanupIntervalMinutes' => 1,
            ],
        ]);
        $files->storage()->putObject('tenant/orphan.webp', 'old', 'image/webp');
        $files->storage()->putObject('tenant/fresh.webp', 'new', 'image/webp');
        $files->storage()->putObject('kept/file_original.png', 'orig', 'image/png');
        $files->storage()->putObject('kept/file_thumb.webp', 'thumb', 'image/webp');
        touch(\Filevora\Testing\LocalStack::objectBin('tenant/orphan.webp'), time() - 180);
        touch(\Filevora\Testing\LocalStack::objectBin('kept/file_thumb.webp'), time() - 180);

        $dry = $files->retentionSweep(['dryRun' => true], $this->ctx);
        $this->assertSame(['tenant/orphan.webp'], array_column($dry['orphans'], 'path'));
        $this->assertSame('version-without-original', $dry['orphans'][0]['reason']);
        $this->assertNotNull($files->storage()->headObject('tenant/orphan.webp'));

        $live = $files->retentionSweep(['dryRun' => false], $this->ctx);
        $this->assertSame(['tenant/orphan.webp'], array_column($live['orphans'], 'path'));
        $this->assertNull($files->storage()->headObject('tenant/orphan.webp'));
        $this->assertNotNull($files->storage()->headObject('kept/file_thumb.webp'));
        $this->assertNotNull($files->storage()->headObject('tenant/fresh.webp'));
    }

    #[Group('cap:doctor')]
    public function testDoctorProbesClamAvWhenItIsConfigured(): void
    {
        $plain = $this->newFiles()->doctor();
        $scanner = $this->check($plain, 'scanner');
        $this->assertSame('pass', $scanner['status']);
        $this->assertSame('Malware scanning is not configured.', $scanner['message']);

        $down = $this->newFiles([
            'safety' => ['scanner' => ['driver' => 'clamav', 'host' => '127.0.0.1', 'port' => 1]],
        ])->doctor();
        $failed = $this->check($down, 'scanner');
        $this->assertSame('fail', $failed['status']);
        $this->assertSame('DOCTOR_SCANNER_UNREACHABLE', $failed['code']);
    }

    #[Group('cap:mcp')]
    public function testMcpListsFilesAndRequiresATenantForSearch(): void
    {
        $bin = dirname(__DIR__, 2) . '/bin/filevora';
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $bin, 'mcp'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        $this->assertIsResource($process);
        fwrite($pipes[0], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']) . "\n");
        fwrite($pipes[0], json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => 'list_files', 'arguments' => ['query' => ['type' => 'image', 'widthMin' => 100]]],
        ]) . "\n");
        fwrite($pipes[0], json_encode([
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'semantic_search_assets', 'arguments' => ['query' => 'red']],
        ]) . "\n");
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        proc_close($process);
        $this->assertIsString($output);
        $lines = array_values(array_filter(explode("\n", trim($output))));
        $this->assertCount(3, $lines);
        $tools = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $names = array_column($tools['result']['tools'], 'name');
        $this->assertContains('list_files', $names);
        $this->assertContains('semantic_search_assets', $names);
        $listed = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);
        $body = json_decode($listed['result']['content'][0]['text'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('GET /files', $body['endpoint']);
        $this->assertSame(['image'], $body['query']['type']);
        $this->assertSame(100, $body['query']['widthMin']);
        $search = json_decode($lines[2], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($search['result']['isError']);
        $this->assertStringContainsString('SEMANTIC_SEARCH_QUERY_INVALID', $search['result']['content'][0]['text']);
    }

    public function testUploadClientSendsListAndSemanticSearch(): void
    {
        $root = $this->tempDir('filevora-client');
        $router = $root . '/router.php';
        file_put_contents($router, <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path === '/files') {
    echo json_encode(['items' => [], 'echo' => $_GET]);
    return true;
}
if ($path === '/files/semantic-search') {
    echo file_get_contents('php://input');
    return true;
}
http_response_code(404);
return true;
PHP);
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        $this->assertNotFalse($probe);
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        $this->assertIsResource($process);
        try {
            $this->waitForPort($port);
            $client = new UploadClient(['endpoint' => 'http://127.0.0.1:' . $port, 'headers' => ['authorization' => 'Bearer test']]);
            $listed = $client->list(['type' => 'image', 'tags' => ['calm', 'red']]);
            $this->assertSame('image', $listed['echo']['type']);
            $this->assertSame('calm,red', $listed['echo']['tags']);
            $searched = $client->semanticSearch('a red rectangle');
            $this->assertSame('a red rectangle', $searched['query']);
        } finally {
            proc_terminate($process);
            proc_close($process);
        }
    }

    /** @param array<string, mixed> $report @return array<string, mixed> */
    private function check(array $report, string $id): array
    {
        foreach ($report['checks'] as $check) {
            if ($check['id'] === $id) {
                return $check;
            }
        }
        $this->fail('Missing doctor check ' . $id);
    }

    private function variant(\Filevora\Server\FileService $files, string $fileId, int $width, int $height, int $duration): void
    {
        $files->store()->insertVariant([
            'id' => Support::createId('var'),
            'file_id' => $fileId,
            'name' => 'optimized',
            'recipe_id' => 'web-optimized',
            'recipe_version' => 1,
            'storage_key' => 'unused',
            'mime' => 'video/mp4',
            'bytes' => 10,
            'width' => $width,
            'height' => $height,
            'duration_ms' => $duration,
            'checksum' => str_repeat('a', 64),
            'status' => 'ready',
            'created_at' => Support::nowIso(),
        ]);
    }

    private function stored(?ClientInterface $http = null): \Filevora\Server\FileService
    {
        $options = $this->testOptions([
            'gemini' => ['apiKey' => 'test-key', 'embeddingDimensions' => 2],
        ]);
        if (!TestStack::isFull()) {
            $options['metadata'] = ['mode' => 'stored', 'url' => 'sqlite://' . $this->tempDir() . '/meta.sqlite'];
        }

        return createFiles($options, ['FILES_ENV' => 'test'], null, $http);
    }

    private function waitForPort(int $port): void
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(20_000);
        }
        $this->fail('The client test server did not start.');
    }
}

/** Returns a unit vector so scores are the stored vector's first component. */
final class VectorClient implements ClientInterface
{
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return new Response(200, [], json_encode(['embedding' => ['values' => [1, 0]]], JSON_THROW_ON_ERROR));
    }
}
