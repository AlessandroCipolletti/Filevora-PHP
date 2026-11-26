<?php

declare(strict_types=1);

namespace Filevora\Tests\Support;

/**
 * Runs tests/Support/s3-emulator-router.php in a child `php -S` process on a free
 * localhost port. Objects are stored under $root. Call stop() when the test ends.
 */
final class S3EmulatorServer
{
    /** @var resource|null */
    private $process = null;

    private function __construct(public readonly string $endpoint)
    {
    }

    public static function start(string $root): self
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        if ($probe === false) {
            throw new \RuntimeException('Could not reserve a local port: ' . $err);
        }
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/s3-emulator-router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
            $pipes,
            null,
            ['FILEVORA_S3_EMULATOR_ROOT' => $root, 'PATH' => (string) getenv('PATH'), 'TMPDIR' => $root],
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the S3 emulator.');
        }

        $server = new self('http://127.0.0.1:' . $port);
        $server->process = $process;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
            if ($socket !== false) {
                fclose($socket);

                return $server;
            }
            usleep(50_000);
        }
        $server->stop();
        throw new \RuntimeException('The S3 emulator did not start.');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }
}
