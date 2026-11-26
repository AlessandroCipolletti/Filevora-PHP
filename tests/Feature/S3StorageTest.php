<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Storage\S3Storage;
use Filevora\Tests\Support\S3EmulatorServer;
use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Runs S3Storage (real SigV4 signing and curl) against an in-process path-style emulator
 * (tests/Support/s3-emulator-router.php). No AWS account or network is needed.
 */
final class S3StorageTest extends TestCase
{
    private ?S3EmulatorServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;
        parent::tearDown();
    }

    #[Group('cap:s3-storage')]
    public function testObjectsRangesListsAndDeletesRoundTrip(): void
    {
        $storage = $this->storage();

        $put = $storage->putObject('tenant-a/asset_1_original.txt', 'hello world', 'text/plain');
        $this->assertSame(11, $put['bytes']);

        $this->assertSame('hello world', $storage->getObject('tenant-a/asset_1_original.txt'));
        $head = $storage->headObject('tenant-a/asset_1_original.txt');
        $this->assertIsArray($head);
        $this->assertSame(11, $head['bytes']);
        $this->assertSame('text/plain', $head['contentType']);
        $this->assertSame('world', $storage->getObjectRange('tenant-a/asset_1_original.txt', 6, 10));
        $this->assertSame('hello', $storage->openRange('tenant-a/asset_1_original.txt', 0, 5)->getContents());
        $this->assertSame('hello world', $storage->openRead('tenant-a/asset_1_original.txt')->getContents());

        $listed = $storage->list('tenant-a/');
        $this->assertSame(['tenant-a/asset_1_original.txt'], array_column($listed, 'key'));

        $storage->deleteObject('tenant-a/asset_1_original.txt');
        $this->assertNull($storage->headObject('tenant-a/asset_1_original.txt'));
    }

    #[Group('cap:s3-storage')]
    public function testLargeFileStreamsThroughTempFileWithMatchingChecksum(): void
    {
        $storage = $this->storage();
        $dir = $this->tempDir();
        $source = $dir . '/source.bin';
        $bytes = random_bytes(3 * 1024 * 1024 + 17);
        file_put_contents($source, $bytes);

        $put = $storage->putObjectFile('tenant-a/big.bin', $source, 'application/octet-stream');
        $this->assertSame(strlen($bytes), $put['bytes']);

        $downloaded = $dir . '/downloaded.bin';
        $this->assertSame(strlen($bytes), $storage->getObjectToFile('tenant-a/big.bin', $downloaded));
        $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $downloaded));
    }

    #[Group('cap:s3-storage')]
    public function testMissingObjectIsReportedAsStorageUnavailable(): void
    {
        $storage = $this->storage();

        $this->assertNull($storage->headObject('tenant-a/missing.txt'));
        $this->assertFileSdkCode('STORAGE_UNAVAILABLE', fn () => $storage->getObject('tenant-a/missing.txt'));
    }

    #[Group('cap:s3-storage')]
    public function testMultipartUploadWithPresignedPartUrlsCompletes(): void
    {
        $storage = $this->storage();
        $upload = $storage->createMultipartUpload('tenant-a/multipart.bin', 'application/octet-stream');
        $this->assertNotSame('', $upload['uploadId']);

        $first = str_repeat('a', 70_000);
        $second = str_repeat('b', 1_234);
        $etags = [];
        foreach ([1 => $first, 2 => $second] as $number => $body) {
            $signed = $storage->signPart('tenant-a/multipart.bin', $upload['uploadId'], $number, 900);
            $this->assertStringContainsString('X-Amz-Signature=', $signed['url']);
            $etags[] = ['partNumber' => $number, 'etag' => $this->putToUrl($signed['url'], $body)];
        }

        $done = $storage->completeMultipartUpload('tenant-a/multipart.bin', $upload['uploadId'], $etags);
        $this->assertSame(strlen($first) + strlen($second), $done['bytes']);
        $this->assertSame($first . $second, $storage->getObject('tenant-a/multipart.bin'));
    }

    #[Group('cap:s3-storage')]
    public function testPresignedPutUrlIsSignedWithExpiry(): void
    {
        $storage = $this->storage();

        $signed = $storage->signPut('tenant-a/direct.png', 'image/png', 4, 900);

        $this->assertStringContainsString('X-Amz-Expires=900', $signed['url']);
        $this->assertStringContainsString('X-Amz-Signature=', $signed['url']);
        $this->assertSame(['content-type' => 'image/png'], $signed['headers']);
    }

    private function storage(): S3Storage
    {
        $root = $this->tempDir('filevora-s3');
        $this->server = S3EmulatorServer::start($root);

        return new S3Storage([
            'endpoint' => $this->server->endpoint,
            'bucket' => 'filevora-test',
            'region' => 'us-east-1',
            'accessKeyId' => 'AKIATESTONLY',
            'secretAccessKey' => 'test-secret-not-real',
            'forcePathStyle' => true,
        ]);
    }

    /** PUTs a body to a presigned URL and returns the ETag header value without quotes. */
    private function putToUrl(string $url, string $body): string
    {
        $ch = curl_init($url);
        $headers = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headers): int {
                if (stripos($line, 'etag:') === 0) {
                    $headers['etag'] = trim(substr($line, 5), " \t\r\n\"");
                }

                return strlen($line);
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $this->assertNotFalse($ok);
        $this->assertSame(200, $status);
        $this->assertArrayHasKey('etag', $headers);

        return $headers['etag'];
    }
}
