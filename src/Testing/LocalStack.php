<?php

declare(strict_types=1);

namespace Filevora\Testing;

/**
 * Shared Redis and S3 emulator for tests and createTestFiles().
 *
 * Redis comes from FILEVORA_TEST_REDIS_URL when FILEVORA_TEST_PROFILE=full,
 * otherwise a process-local redis-server, otherwise REDIS_URL or FILES_REDIS_URL.
 * Object bytes go to one path-style S3 emulator (bucket filevora-test).
 * storage.root stays a local directory for the worker lease and temp files.
 */
final class LocalStack
{
    public const S3_BUCKET = 'filevora-test';
    public const S3_ACCESS_KEY = 'test';
    public const S3_SECRET = 'test-secret-value';

    private static ?string $redisUrl = null;

    /** @var resource|null */
    private static $redisProcess = null;

    private static ?string $s3Endpoint = null;

    private static ?string $s3Root = null;

    /** @var resource|null */
    private static $s3Process = null;

    private static bool $shutdown = false;

    public static function redisUrl(): string
    {
        if (self::$redisUrl !== null) {
            return self::$redisUrl;
        }
        self::registerShutdown();
        if (getenv('FILEVORA_TEST_PROFILE') === 'full') {
            $url = (string) getenv('FILEVORA_TEST_REDIS_URL');
            if ($url === '' || !self::ping($url)) {
                throw new \RuntimeException(
                    'FILEVORA_TEST_PROFILE=full needs a reachable FILEVORA_TEST_REDIS_URL. Start Redis with composer docker:check, or set the URL to a Redis that answers PING.',
                );
            }
            self::$redisUrl = $url;

            return $url;
        }
        $binary = self::findRedisBinary();
        if ($binary !== null) {
            self::$redisUrl = self::startRedis($binary);

            return self::$redisUrl;
        }
        foreach (['REDIS_URL', 'FILES_REDIS_URL'] as $name) {
            $url = (string) getenv($name);
            if ($url !== '' && self::ping($url)) {
                self::$redisUrl = $url;

                return $url;
            }
        }

        throw new \RuntimeException(
            'Redis is required. Install redis-server on PATH, set REDIS_URL to a server that answers PING, or run composer docker:check (that stack sets FILEVORA_TEST_REDIS_URL). There is no filesystem queue.',
        );
    }

    public static function s3Endpoint(): string
    {
        if (self::$s3Endpoint !== null) {
            return self::$s3Endpoint;
        }
        self::registerShutdown();
        $router = dirname(__DIR__, 2) . '/tests/Support/s3-emulator-router.php';
        if (!is_file($router)) {
            throw new \RuntimeException(
                'The S3 emulator router is missing at tests/Support/s3-emulator-router.php. createTestFiles() and the test suite need that file, plus Redis. Run the suite from a repository checkout, or run composer docker:check.',
            );
        }
        $root = sys_get_temp_dir() . '/filevora-s3-emulator-' . getmypid();
        if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
            throw new \RuntimeException('Could not create the S3 emulator directory.');
        }
        self::$s3Root = $root;
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        if ($probe === false) {
            throw new \RuntimeException('Could not reserve a local port for the S3 emulator: ' . $err);
        }
        $port = (int) parse_url((string) stream_socket_get_name($probe, false), PHP_URL_PORT);
        fclose($probe);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']],
            $pipes,
            null,
            ['FILEVORA_S3_EMULATOR_ROOT' => $root, 'PATH' => (string) getenv('PATH'), 'TMPDIR' => $root],
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start the S3 emulator.');
        }
        self::$s3Process = $process;
        $endpoint = 'http://127.0.0.1:' . $port;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $err, 0.1);
            if ($socket !== false) {
                fclose($socket);
                self::$s3Endpoint = $endpoint;

                return $endpoint;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('The S3 emulator did not start. See ' . $root . '/server.log.');
    }

    /**
     * S3 object storage plus a local root for the worker lease.
     *
     * @return array<string, mixed>
     */
    public static function storage(string $localRoot): array
    {
        return [
            'driver' => 's3',
            'root' => $localRoot,
            's3' => [
                'endpoint' => self::s3Endpoint(),
                'bucket' => self::S3_BUCKET,
                'region' => 'us-east-1',
                'accessKeyId' => self::S3_ACCESS_KEY,
                'secretAccessKey' => self::S3_SECRET,
                'forcePathStyle' => true,
            ],
        ];
    }

    /** Deletes emulator objects so one test does not see another test's keys. */
    public static function resetObjects(): void
    {
        if (self::$s3Root === null) {
            return;
        }
        foreach (['buckets', 'uploads'] as $name) {
            $dir = self::$s3Root . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($item->getPathname());
                    continue;
                }
                @unlink($item->getPathname());
            }
        }
    }

    /** Path of an emulator object, so a test can backdate its mtime. */
    public static function objectBin(string $key): string
    {
        if (self::$s3Root === null) {
            throw new \RuntimeException('The S3 emulator is not running.');
        }

        return self::$s3Root . '/buckets/' . self::S3_BUCKET . '/' . sha1($key) . '.bin';
    }

    public static function flushRedis(): void
    {
        $url = self::redisUrl();
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            throw new \RuntimeException('Redis URL is not usable: ' . $url);
        }
        $socket = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 6379), $errno, $err, 2.0);
        if ($socket === false) {
            throw new \RuntimeException('Redis is not reachable at ' . $url . '. ' . $err);
        }
        fwrite($socket, "*1\r\n\$8\r\nFLUSHALL\r\n");
        fgets($socket);
        fclose($socket);
    }

    private static function startRedis(string $binary): string
    {
        $dir = sys_get_temp_dir() . '/filevora-redis-' . getmypid();
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Could not create the Redis data directory.');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $err);
        if ($probe === false) {
            throw new \RuntimeException('Could not reserve a local port for Redis: ' . $err);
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
            throw new \RuntimeException('Could not start redis-server.');
        }
        self::$redisProcess = $process;
        $url = 'redis://127.0.0.1:' . $port;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            if (self::ping($url)) {
                return $url;
            }
            usleep(50_000);
        }
        throw new \RuntimeException('redis-server did not answer PING. See ' . $dir . '/redis.log.');
    }

    private static function ping(string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            return false;
        }
        $socket = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 6379), $errno, $err, 0.4);
        if ($socket === false) {
            return false;
        }
        fwrite($socket, "*1\r\n\$4\r\nPING\r\n");
        $reply = (string) fgets($socket);
        fclose($socket);

        return str_starts_with($reply, '+PONG');
    }

    private static function findRedisBinary(): ?string
    {
        foreach (array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH'))) as $dir) {
            $candidate = rtrim($dir, '/') . '/redis-server';
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function registerShutdown(): void
    {
        if (self::$shutdown) {
            return;
        }
        self::$shutdown = true;
        register_shutdown_function(static function (): void {
            if (is_resource(self::$redisProcess)) {
                proc_terminate(self::$redisProcess);
                proc_close(self::$redisProcess);
            }
            if (is_resource(self::$s3Process)) {
                proc_terminate(self::$s3Process);
                proc_close(self::$s3Process);
            }
        });
    }
}
