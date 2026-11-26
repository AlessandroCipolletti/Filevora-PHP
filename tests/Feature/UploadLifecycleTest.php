<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Server\FileService;

use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\samplePdf;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class UploadLifecycleTest extends TestCase
{
    private FileService $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = createTestFiles();
    }

    #[Group('cap:resumable-upload')]
    #[Group('cap:image-thumbnail-gd')]
    public function testImageUploadIsVerifiedAndThumbnailed(): void
    {
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);

        $this->assertSame('verified', $uploaded['uploadState']);
        $this->assertSame('image/png', $uploaded['detectedMime']);
        $this->assertSame('ready', $uploaded['processingState']);
        $this->assertSame('image', $uploaded['asset']['kind']);
        $this->assertContains('thumbnail', array_column($uploaded['variants'], 'name'));
    }

    #[Group('cap:resumable-upload')]
    public function testGetReturnsTheAssetAndMissingIdFails(): void
    {
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx);

        $this->assertSame($uploaded['id'], $this->files->get($uploaded['id'], $this->ctx)['id']);
        $this->assertFileSdkCode('ASSET_NOT_FOUND', fn () => $this->files->get('file_missing', $this->ctx));
    }

    #[Group('cap:list-basic-filters')]
    public function testListFiltersByTypeAndRejectsUnknownType(): void
    {
        uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx);

        $page = $this->files->list(['type' => 'image'], $this->ctx);

        $this->assertCount(1, $page['items']);
        $this->assertFileSdkCode('LIST_QUERY_INVALID', fn () => $this->files->list(['type' => 'nope'], $this->ctx));
    }

    #[Group('cap:list-basic-filters')]
    public function testListPaginatesFiltersByMimeAndValidatesOptions(): void
    {
        $png = samplePng();
        uploadBytes($this->files, 'first.png', 'image/png', $png, $this->ctx);
        uploadBytes($this->files, 'second.png', 'image/png', $png, $this->ctx);

        $firstPage = $this->files->list(['type' => 'image', 'limit' => 1], $this->ctx);
        $this->assertCount(1, $firstPage['items']);
        $this->assertNotNull($firstPage['nextCursor']);

        $this->assertCount(2, $this->files->list(['mime' => 'image/png'], $this->ctx)['items']);
        $this->assertCount(0, $this->files->list(['mime' => 'application/pdf'], $this->ctx)['items']);
        $this->assertFileSdkCode('LIST_QUERY_INVALID', fn () => $this->files->list(['sort' => 'bogus'], $this->ctx));
        $this->assertFileSdkCode('LIST_QUERY_INVALID', fn () => $this->files->list(['limit' => 0], $this->ctx));
    }

    #[Group('cap:delivery-hmac')]
    public function testDeliveryUrlsForOriginalAndThumbnail(): void
    {
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx, ['preset' => 'thumbnail']);

        $delivery = $this->files->getDeliveryUrls($uploaded['id'], ['baseUrl' => 'http://localhost/api/files'], $this->ctx);

        $this->assertArrayHasKey('url', $delivery['versions']['_original']);
        $this->assertArrayHasKey('url', $delivery['versions']['thumbnail']);
    }

    #[Group('cap:delivery-hmac')]
    public function testSignedUrlReturnsOriginalBytes(): void
    {
        $png = samplePng();
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', $png, $this->ctx);

        $signed = $this->files->signUrl($uploaded['id'], ['baseUrl' => 'http://localhost/api/files'], $this->ctx);
        $piece = rawurldecode((string) preg_replace('#^.*/content/#', '', $signed['url']));
        $opened = $this->files->openOriginal($piece);

        $this->assertSame($png, (string) $opened['body']);
    }

    #[Group('cap:revoke-urls')]
    public function testRevokedUrlsStopWorking(): void
    {
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx);
        $signed = $this->files->signUrl($uploaded['id'], ['baseUrl' => 'http://localhost/api/files'], $this->ctx);
        $piece = rawurldecode((string) preg_replace('#^.*/content/#', '', $signed['url']));

        $this->files->revokeUrls($uploaded['id'], $this->ctx);

        $this->assertFileSdkCode('DELIVERY_REVOKED', fn () => $this->files->openOriginal($piece));
    }

    #[Group('cap:public-files-gate')]
    public function testPublicVisibilityIsGatedByPolicy(): void
    {
        $uploaded = uploadBytes($this->files, 'photo.png', 'image/png', samplePng(), $this->ctx);

        $this->assertFileSdkCode('FORBIDDEN', fn () => $this->files->setVisibility($uploaded['id'], 'public', $this->ctx));
    }

    #[Group('cap:multipart-parts')]
    public function testLargeUploadIsSplitIntoParts(): void
    {
        $chunked = createTestFiles(['upload' => ['chunkBytes' => 65536]]);
        $big = samplePng() . random_bytes(70000);

        $session = $chunked->createUploadSession([
            'filename' => 'big.png',
            'mimeType' => 'image/png',
            'bytes' => strlen($big),
            'preset' => 'pdf-text',
        ], $this->ctx);
        $this->assertGreaterThanOrEqual(2, $session['partCount']);

        $offset = 0;
        for ($part = 1; $part <= $session['partCount']; $part++) {
            $slice = substr($big, $offset, $session['partSize']);
            $written = $chunked->writePart($session['id'], $part, $slice, $this->ctx);
            $this->assertSame(strlen($slice), $written['bytes'], "part {$part} stored");
            $offset += strlen($slice);
        }

        $done = $chunked->completeUpload($session['id'], [], $this->ctx);
        $this->assertSame(strlen($big), $done['bytes']);
    }

    #[Group('cap:checksum')]
    public function testChecksumMismatchFailsCompletion(): void
    {
        $png = samplePng();
        $this->assertFileSdkCode('CHECKSUM_MISMATCH', function () use ($png): void {
            $session = $this->files->createUploadSession([
                'filename' => 'bad.png',
                'mimeType' => 'image/png',
                'bytes' => strlen($png),
                'checksum' => hash('sha256', 'nope'),
                'preset' => 'pdf-text',
            ], $this->ctx);
            $this->files->writePart($session['id'], 1, $png, $this->ctx);
            $this->files->completeUpload($session['id'], [], $this->ctx);
        });
    }

    #[Group('cap:idempotency')]
    public function testSameIdempotencyKeyReturnsSameSession(): void
    {
        $png = samplePng();
        $request = [
            'filename' => 'same.png',
            'mimeType' => 'image/png',
            'bytes' => strlen($png),
            'idempotencyKey' => 'key-1',
            'preset' => 'pdf-text',
        ];

        $first = $this->files->createUploadSession($request, $this->ctx);
        $second = $this->files->createUploadSession($request, $this->ctx);

        $this->assertSame($first['id'], $second['id']);
        $this->assertFileSdkCode('IDEMPOTENCY_CONFLICT', fn () => $this->files->createUploadSession([
            'filename' => 'other.png',
            'mimeType' => 'image/png',
            'bytes' => strlen($png),
            'idempotencyKey' => 'key-1',
        ], $this->ctx));
    }

    #[Group('cap:mime-sniff')]
    public function testUnsupportedMimeIsRejectedAtSessionCreation(): void
    {
        $this->assertFileSdkCode('UNSUPPORTED_MIME', fn () => $this->files->createUploadSession([
            'filename' => 'note.txt',
            'mimeType' => 'text/plain',
            'bytes' => 10,
        ], $this->ctx));
    }

    #[Group('cap:pdf-text')]
    public function testPdfTextPresetProducesTextVariant(): void
    {
        $pdf = uploadBytes($this->files, 'note.pdf', 'application/pdf', samplePdf(), $this->ctx, ['preset' => 'pdf-text']);

        $this->assertSame('application/pdf', $pdf['detectedMime']);
        $this->assertSame('ready', $pdf['processingState']);
        $this->assertContains('text', array_column($pdf['variants'], 'name'));
    }

    public function testDeletedAssetIsGone(): void
    {
        $pdf = uploadBytes($this->files, 'note.pdf', 'application/pdf', samplePdf(), $this->ctx, ['preset' => 'pdf-text']);

        $this->files->delete($pdf['id'], $this->ctx);

        $this->assertFileSdkCode('ASSET_NOT_FOUND', fn () => $this->files->get($pdf['id'], $this->ctx));
    }
}
