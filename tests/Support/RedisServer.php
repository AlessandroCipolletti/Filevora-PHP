<?php

declare(strict_types=1);

namespace Filevora\Tests\Support;

/**
 * Gives a test a Redis server. With the full profile it uses the shared server from
 * FILEVORA_TEST_REDIS_URL (Docker Compose) after flushing it. Otherwise it starts a throwaway
 * redis-server on a free localhost port, and returns null when no binary is on PATH so the
 * caller can skip the test.
 */
final class RedisServer
{
    /** @var resource|null */
    private $process = null;

    private function __construct(public readonly string $url)
    {
    }

    public static function startOrNull(string $dir): ?self
    {
        $external = TestStack::isFull() ? TestStack::redisUrl() : '';
        if ($external !== '') {
            self::flush($external);

            return new self($external);
        }
        $binary = self::findBinary();
        if ($binary === null) {
            return null;
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        if ($probe === false) {
            return null;
        }
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);

        $process = proc_open(
            [$binary, '--port', (string) $port, '--bind', '127.0.0.1', '--save', '', '--appendonly', 'no', '--dir', $dir],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . '/redis.log', 'a'], 2 => ['file', $dir . '/redis.log', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return null;
        }

        $server = new self('redis://127.0.0.1:' . $port);
        $server->process = $process;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
            if ($socket !== false) {
                fwrite($socket, "*1\r\n\$4\r\nPING\r\n");
                $reply = (string) fgets($socket);
                fclose($socket);
                if (str_starts_with($reply, '+PONG')) {
                    return $server;
                }
            }
            usleep(50_000);
        }
        $server->stop();

        return null;
    }

    /** Sends FLUSHALL to a running server. */
    public static function flush(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return;
        }
        $socket = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 6379), $errno, $err, 2.0);
        if ($socket === false) {
            throw new \RuntimeException('Redis is not reachable at ' . $url);
        }
        fwrite($socket, "*1\r\n\$8\r\nFLUSHALL\r\n");
        fgets($socket);
        fclose($socket);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    private static function findBinary(): ?string
    {
        foreach (array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))) as $dir) {
            $candidate = rtrim($dir, '/') . '/redis-server';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
