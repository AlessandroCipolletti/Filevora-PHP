<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Safety\Scanner;
use Filevora\Storage\FilesystemStorage;
use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class ScannerTest extends TestCase
{
    #[Group('cap:clamav')]
    public function testInstreamCleanAndInfected(): void
    {
        $root = $this->tempDir('filevora-clam');
        $storage = new FilesystemStorage($root);
        $storage->putObject('acme/file.bin', 'hello', 'application/octet-stream');
        $clean = $this->listen('stream: OK');
        $infected = $this->listen('stream: Eicar FOUND');

        $this->assertNull(Scanner::scan([
            'safety' => ['scanner' => ['driver' => 'clamav', 'host' => '127.0.0.1', 'port' => $clean]],
        ], $storage, 'acme/file.bin'));
        $storage->putObject('acme/file.bin', 'hello', 'application/octet-stream');
        $this->assertSame('MALWARE_DETECTED', Scanner::scan([
            'safety' => ['scanner' => ['driver' => 'clamav', 'host' => '127.0.0.1', 'port' => $infected]],
        ], $storage, 'acme/file.bin'));
    }

    #[Group('cap:clamav')]
    public function testAnUnreachableScannerFailsTheScan(): void
    {
        $root = $this->tempDir('filevora-clam-down');
        $storage = new FilesystemStorage($root);
        $storage->putObject('acme/file.bin', 'hello', 'application/octet-stream');

        $this->assertSame('MALWARE_SCAN_FAILED', Scanner::scan([
            'safety' => ['scanner' => ['driver' => 'clamav', 'host' => '127.0.0.1', 'port' => 1]],
        ], $storage, 'acme/file.bin'));
    }

    private function listen(string $reply): int
    {
        $script = $this->tempDir('filevora-clamd') . '/clamd.php';
        file_put_contents($script, <<<'PHP'
<?php
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
if ($server === false) {
    fwrite(STDERR, $err);
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);
$conn = stream_socket_accept($server, 5);
if ($conn === false) {
    fwrite(STDERR, "no client\n");
    exit(1);
}
stream_set_timeout($conn, 1);
$buf = '';
$silence = 0;
while ($silence < 3 && strlen($buf) < 65536) {
    $chunk = fread($conn, 8192);
    if ($chunk === false || $chunk === '') {
        $silence++;
        usleep(20_000);
        continue;
    }
    $buf .= $chunk;
    $silence = 0;
    if (str_ends_with($buf, "\0\0\0\0")) {
        break;
    }
}
$reply = getenv('CLAM_REPLY');
if ($reply === false || $reply === '') {
    fwrite(STDERR, "missing reply\n");
    exit(1);
}
fwrite($conn, $reply);
fclose($conn);
PHP);
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['CLAM_REPLY' => $reply],
            ['bypass_shell' => true],
        );
        $this->assertIsResource($process);
        $line = fgets($pipes[1]);
        $this->assertIsString($line);
        $port = (int) explode(':', trim($line))[1];
        $this->assertGreaterThan(0, $port);

        return $port;
    }
}
