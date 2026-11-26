<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Storage\Streams;

use function Filevora\Testing\createTestFiles;

use Filevora\Tests\TestCase;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\Group;

final class StreamingTest extends TestCase
{
    #[Group('cap:filesystem-storage')]
    public function testOpenRangeReturnsExactlyTheRequestedBytes(): void
    {
        $storage = createTestFiles()->storage();
        $bytes = random_bytes(300_000);
        $storage->putObject('objects/range.bin', $bytes, 'application/octet-stream');

        $slice = (string) $storage->openRange('objects/range.bin', 1_000, 4_096);

        $this->assertSame(substr($bytes, 1_000, 4_096), $slice);
        $this->assertSame(substr($bytes, 1_000, 4_096), $storage->getObjectRange('objects/range.bin', 1_000, 1_000 + 4_095));
    }

    #[Group('cap:filesystem-storage')]
    public function testStreamedWriteAndReadRoundTripLargeObject(): void
    {
        $storage = createTestFiles()->storage();
        $bytes = random_bytes(3 * 1024 * 1024 + 17);

        $storage->putObjectStream('objects/large.bin', Utils::streamFor($bytes), 'application/octet-stream');

        $out = fopen('php://temp', 'w+b');
        $this->assertIsResource($out);
        $result = Streams::copy($storage->openRead('objects/large.bin'), $out);
        $this->assertSame(strlen($bytes), $result['bytes']);
        $this->assertSame(hash('sha256', $bytes), $result['sha256']);
        fclose($out);
    }

    public function testStreamsCopyEnforcesTheByteCap(): void
    {
        $this->expectException(\RuntimeException::class);
        $out = fopen('php://temp', 'w+b');
        $this->assertIsResource($out);

        try {
            Streams::copy(Utils::streamFor(str_repeat('a', 2048)), $out, 1024);
        } finally {
            fclose($out);
        }
    }
}
