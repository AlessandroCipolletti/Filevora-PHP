<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Config\Config;

use function Filevora\createFiles;

use Filevora\Errors\FileSdkError;

use function Filevora\Http\createFilesHandler;

use Filevora\Http\Handler;
use Filevora\Mime;
use Filevora\Processors\Images;
use Filevora\Processors\Media;
use Filevora\Security\DeliveryCache;
use Filevora\Server\FileService;
use Filevora\Support;

use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\Support\TestStack;
use Filevora\Tests\TestCase;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\Group;

final class MediaLibraryParityTest extends TestCase
{
    /** @var array{principal: array{id: string, tenantId: string}} */
    private array $other = ['principal' => ['id' => 'user-b', 'tenantId' => 'acme']];

    /** @var resource|null */
    private $importServer = null;

    #[Group('cap:host-attrs')]
    public function testHostAttrsMergeReplaceAndRejectReservedKeys(): void
    {
        $files = $this->stored();
        $uploaded = uploadBytes($files, 'dot.png', 'image/png', samplePng(), $this->ctx, [
            'metadata' => ['source' => 'uploaded', 'campaign' => 'spring'],
        ]);
        $this->assertSame('uploaded', $uploaded['attrs']['source']);
        $this->assertSame('uploaded', $uploaded['metadata']['source']);

        $merged = $files->patchAttrs($uploaded['id'], ['campaign' => 'summer', 'owner' => 'ada'], $this->ctx);
        $this->assertSame('summer', $merged['attrs']['campaign']);
        $this->assertSame('uploaded', $merged['attrs']['source']);
        $this->assertSame('ada', $merged['attrs']['owner']);

        $replaced = $files->patchAttrs($uploaded['id'], ['source' => 'generated'], $this->ctx, 'replace');
        $this->assertSame(['source' => 'generated'], $replaced['attrs']);
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => $files->patchAttrs($uploaded['id'], ['filevoraSource' => 'nope'], $this->ctx));

        $handler = $this->handler($files);
        $response = $handler->handle($this->request('PUT', '/files/' . $uploaded['id'] . '/attrs', Support::json([
            'attrs' => ['source' => 'put'],
        ])));
        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        $this->assertSame(['source' => 'put'], $body['attrs']);
    }

    #[Group('cap:manual-tags')]
    public function testManualTagsDoNotNeedGeminiAndSurviveAGeminiReplace(): void
    {
        $lite = $this->newFiles([], false);
        $liteUpload = uploadBytes($lite, 'dot.png', 'image/png', samplePng(), $this->ctx);
        $this->assertFileSdkCode('FEATURE_REQUIRES_STORED_MODE', fn () => $lite->replaceTags($liteUpload['id'], [['tag' => 'hero']], $this->ctx));
        $this->assertFileSdkCode('DESCRIPTION_REQUIRES_DATABASE', fn () => $lite->list(['tags' => 'hero'], $this->ctx));

        $files = $this->stored();
        $uploaded = uploadBytes($files, 'dot.png', 'image/png', samplePng(), $this->ctx);
        $tagged = $files->replaceTags($uploaded['id'], [
            ['tag' => 'hero'],
            ['tag' => 'spring', 'category' => 'subject'],
        ], $this->ctx);
        $labels = array_map(static fn (array $tag): string => $tag['category'] . ':' . $tag['tag'], $tagged['tags']);
        sort($labels);
        $this->assertSame(['custom:hero', 'subject:spring'], $labels);
        $this->assertSame($uploaded['id'], $files->list(['tags' => 'hero'], $this->ctx)['items'][0]['id']);
        $this->assertFileSdkCode('DESCRIPTION_NOT_CONFIGURED', fn () => $files->list(['q' => 'hero'], $this->ctx));

        $added = $files->addTags($uploaded['id'], [['tag' => 'cover']], $this->ctx);
        $this->assertTrue($this->hasTag($added['tags'], 'cover'));
        $removed = $files->removeTags($uploaded['id'], [['tag' => 'hero']], $this->ctx);
        $this->assertFalse($this->hasTag($removed['tags'], 'hero'));
        $this->assertTrue($this->hasTag($removed['tags'], 'spring'));

        $files->store()->replaceTags($uploaded['id'], [['tag' => 'auto', 'category' => 'kind']]);
        $after = $files->get($uploaded['id'], $this->ctx);
        $this->assertTrue($this->hasTag($after['tags'], 'spring'));
        $this->assertTrue($this->hasTag($after['tags'], 'auto'));
        $this->assertFalse($this->hasTag($after['tags'], 'hero'));
    }

    #[Group('cap:favorites')]
    #[Group('cap:library-hidden')]
    public function testFavoritesAndLibraryHideArePerPrincipalAndListAware(): void
    {
        $lite = $this->newFiles([], false);
        $liteUpload = uploadBytes($lite, 'dot.png', 'image/png', samplePng(), $this->ctx);
        $this->assertFileSdkCode('FEATURE_REQUIRES_STORED_MODE', fn () => $lite->setFavorite($liteUpload['id'], true, $this->ctx));
        $this->assertFileSdkCode('FEATURE_REQUIRES_STORED_MODE', fn () => $lite->list(['favorited' => true], $this->ctx));

        $files = $this->stored();
        $uploaded = uploadBytes($files, 'dot.png', 'image/png', samplePng(), $this->ctx);
        $saved = $files->setFavorite($uploaded['id'], true, $this->ctx);
        $this->assertTrue($saved['favorited']);
        $this->assertSame($uploaded['id'], $files->list(['favorited' => true], $this->ctx)['items'][0]['id']);
        $this->assertSame([], $files->list(['favorited' => true], $this->other)['items']);

        $files->setLibraryHidden($uploaded['id'], true, $this->ctx);
        $hidden = $files->list([], $this->ctx);
        $this->assertFalse($this->hasId($hidden['items'], $uploaded['id']));
        $included = $files->list(['includeHidden' => true], $this->ctx);
        $this->assertTrue($this->hasId($included['items'], $uploaded['id']));
        $this->assertTrue($files->get($uploaded['id'], $this->ctx)['libraryHidden']);
    }

    #[Group('cap:text-assets')]
    #[Group('cap:download-tickets')]
    public function testTextAssetsHaveNoEncodeJobAndDownloadAsAttachments(): void
    {
        $files = $this->stored();
        $note = $files->createTextAsset([
            'text' => 'hello library',
            'name' => 'note.txt',
            'attrs' => ['source' => 'note'],
        ], $this->ctx);
        $this->assertSame('hello library', $note['textContent']);
        $this->assertSame(0, $note['bytes']);
        $this->assertSame('ready', $note['processingState']);
        $this->assertSame('note', $note['attrs']['source']);
        $this->assertSame('text', $note['metadata']['filevoraKind']);
        $this->assertSame('text', $note['asset']['kind']);
        $this->assertSame($note['id'], $files->list(['type' => 'text'], $this->ctx)['items'][0]['id']);

        $this->assertNotSame('', (string) ($note['checksum'] ?? ''));
        $delivery = $files->getDeliveryUrls($note['id'], ['baseUrl' => 'http://files.test'], $this->ctx);
        $this->assertIsArray($delivery['original'] ?? null);
        $this->assertStringContainsString('/content/', (string) ($delivery['original']['url'] ?? ''));

        $ticket = $files->mintDownloadTicket($note['id'], [], $this->ctx);
        $handler = $this->handler($files);
        $response = $handler->handle(new ServerRequest('GET', $ticket['url']));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesRegularExpression('/attachment/', $response->getHeaderLine('content-disposition'));
        $this->assertSame('hello library', (string) $response->getBody());
    }

    #[Group('cap:media-library-preset')]
    public function testMediaLibraryPublishesHdPngPlusStdAndSdWebp(): void
    {
        if (!function_exists('imagewebp') && !class_exists(\Imagick::class)) {
            $this->markTestSkipped('Image derivatives need GD WebP or Imagick.');
        }
        $files = $this->stored();
        $uploaded = uploadBytes($files, 'wide.png', 'image/png', samplePng(800, 400), $this->ctx, [
            'preset' => 'media-library',
        ]);
        $names = array_column($uploaded['variants'], 'name');
        sort($names);
        $this->assertSame(['HD', 'SD', 'STD'], $names);
        $hd = $this->variantNamed($uploaded['variants'], 'HD');
        $this->assertSame('image/png', $hd['mimeType']);
        $sd = $this->variantNamed($uploaded['variants'], 'SD');
        $this->assertSame('image/webp', $sd['mimeType']);
        $this->assertLessThanOrEqual(640, (int) $sd['width']);
    }

    #[Group('cap:storage-proxy')]
    #[Group('cap:download-tickets')]
    public function testProxyUrlsAreInlineAndDownloadTicketsAreAttachments(): void
    {
        $files = $this->stored();
        $uploaded = uploadBytes($files, 'dot.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);
        $proxy = $files->signProxyUrl($uploaded['id'], ['baseUrl' => 'http://files.test'], $this->ctx);
        $this->assertStringContainsString('/content/', $proxy['url']);
        $handler = $this->handler($files);
        $inline = $handler->handle(new ServerRequest('GET', $proxy['url']));
        $this->assertMatchesRegularExpression('/^inline/', $inline->getHeaderLine('content-disposition'));

        $ticket = $files->mintDownloadTicket($uploaded['id'], [
            'filename' => 'dot.png',
            'baseUrl' => 'http://files.test',
        ], $this->ctx);
        $download = $handler->handle(new ServerRequest('GET', $ticket['url']));
        $this->assertMatchesRegularExpression('/attachment/', $download->getHeaderLine('content-disposition'));
        $this->assertMatchesRegularExpression('/dot\.png/', $download->getHeaderLine('content-disposition'));

        $urls = $files->getDeliveryUrls($uploaded['id'], ['baseUrl' => 'http://files.test'], $this->ctx);
        $this->assertArrayHasKey('original', $urls);
    }

    #[Group('cap:host-attrs')]
    public function testRemoteImportStoresHostAttrs(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('Remote import needs the curl extension.');
        }
        $port = $this->startImportServer();
        $files = $this->stored([
            'remote' => ['allowPrivate' => true, 'allowedPorts' => [$port]],
        ]);
        $created = $files->createFromUrl([
            'url' => 'http://127.0.0.1:' . $port . '/dot.png',
            'attrs' => ['source' => 'imported'],
        ], $this->ctx);
        $this->assertSame('imported', $created['attrs']['source']);
        $this->assertSame('remote-url', $created['metadata']['filevoraSource']);
        $this->assertArrayNotHasKey('filevoraSource', $created['attrs']);
    }

    #[Group('cap:audio-only-webm')]
    #[Group('cap:heic-ingest')]
    #[Group('cap:delivery-url-cache')]
    public function testAudioOnlyProbesHeicPassthroughAndDisabledDeliveryCache(): void
    {
        $this->assertTrue(Media::isAudioOnlyProbe(['durationMs' => 1000, 'audioCodec' => 'opus']));
        $this->assertTrue(Media::isAudioOnlyProbe(['durationMs' => 1000, 'videoCodec' => 'vp9', 'audioCodec' => 'opus']));
        $this->assertFalse(Media::isAudioOnlyProbe([
            'durationMs' => 1000,
            'videoCodec' => 'h264',
            'width' => 64,
            'height' => 64,
            'audioCodec' => 'aac',
        ]));

        $png = $this->tempDir('filevora-not-heic') . '/dot.png';
        file_put_contents($png, samplePng());
        $prepared = Images::pngFromHeic($png);
        $this->assertSame($png, $prepared['path']);
        $prepared['cleanup']();

        $heic = $this->tempDir('filevora-heic') . '/photo.heic';
        file_put_contents($heic, "\0\0\0\0ftypheic" . str_repeat("\0", 32));
        try {
            $converted = Images::pngFromHeic($heic);
            $sniffed = Mime::sniff((string) file_get_contents($converted['path']));
            $converted['cleanup']();
            $this->assertSame('image/png', $sniffed);
        } catch (FileSdkError $error) {
            $this->assertSame('PROCESSOR_UNAVAILABLE', $error->code);
        }
        $this->assertSame('image/heic', Mime::sniff("\0\0\0\0ftypheic" . str_repeat("\0", 16)));
        $this->assertTrue(Mime::allowed('image/heic', Mime::DEFAULT_TYPES));

        $disabled = Config::resolve(['env' => 'test'], ['FILEVORA_DELIVERY_URL_CACHE_ENABLED' => 'false']);
        $this->assertFalse($disabled['delivery']['urlCacheEnabled']);
        $this->assertNull(DeliveryCache::read($disabled, 'filevora:delivery:unused'));
        $clamped = Config::resolve(['env' => 'test'], ['FILEVORA_DELIVERY_URL_CACHE_TTL_SECONDS' => '10']);
        $this->assertSame(300, $clamped['delivery']['urlCacheTtlSeconds']);
        $custom = Config::resolve(['env' => 'test'], ['FILEVORA_DELIVERY_URL_CACHE_TTL_SECONDS' => '120']);
        $this->assertSame(120, $custom['delivery']['urlCacheTtlSeconds']);
        $open = Config::resolve(['env' => 'test'], []);
        $this->assertTrue($open['delivery']['urlCacheEnabled']);
        $this->assertNull(DeliveryCache::read($open, 'filevora:delivery:unused'));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->importServer)) {
            proc_terminate($this->importServer);
            proc_close($this->importServer);
            $this->importServer = null;
        }
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private function stored(array $overrides = []): FileService
    {
        $options = $this->testOptions($overrides);
        if (!TestStack::isFull()) {
            $options['metadata'] = ['mode' => 'stored', 'url' => 'sqlite://' . $this->tempDir() . '/meta.sqlite'];
        }

        return createFiles($options, ['FILES_ENV' => 'test']);
    }

    private function handler(FileService $files): Handler
    {
        return createFilesHandler([
            'files' => $files,
            'authenticate' => static fn () => ['id' => 'user-1', 'tenantId' => 'acme'],
            'authorize' => static fn () => true,
            'policy' => static fn () => [],
        ]);
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $path, string $body): ServerRequest
    {
        return (new ServerRequest($method, $path, ['content-type' => 'application/json', 'x-user' => 'user-1']))
            ->withBody(Utils::streamFor($body));
    }

    /** @param list<array{tag:string,category:string}> $tags */
    private function hasTag(array $tags, string $name): bool
    {
        foreach ($tags as $tag) {
            if ($tag['tag'] === $name) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $items */
    private function hasId(array $items, string $id): bool
    {
        foreach ($items as $item) {
            if (($item['id'] ?? '') === $id) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $variants @return array<string, mixed> */
    private function variantNamed(array $variants, string $name): array
    {
        foreach ($variants as $variant) {
            if ($variant['name'] === $name) {
                return $variant;
            }
        }
        throw new \RuntimeException('Missing variant ' . $name);
    }

    private function startImportServer(): int
    {
        $root = $this->tempDir('fv-import');
        file_put_contents($root . '/dot.png', samplePng());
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
        for ($attempt = 0; $attempt < 50; $attempt++) {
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
