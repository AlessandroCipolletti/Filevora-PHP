<?php

declare(strict_types=1);

namespace Filevora\Tests\Support;

/**
 * Chooses the infrastructure a test instance runs on.
 *
 * - Default profile (`FILEVORA_TEST_PROFILE` unset): lite metadata and the filesystem queue.
 *   Needs nothing beyond PHP, so `composer test` works on any machine.
 * - `FILEVORA_TEST_PROFILE=full`: stored metadata on PostgreSQL (a fresh schema per instance)
 *   and the Redis queue. `docker compose run --rm tests` sets this and starts the services.
 *
 * URLs come from FILEVORA_TEST_POSTGRES_URL and FILEVORA_TEST_REDIS_URL.
 */
final class TestStack
{
    /** @var list<string> */
    private static array $schemas = [];

    public static function isFull(): bool
    {
        return getenv('FILEVORA_TEST_PROFILE') === 'full';
    }

    public static function postgresUrl(): string
    {
        return (string) getenv('FILEVORA_TEST_POSTGRES_URL');
    }

    public static function redisUrl(): string
    {
        return (string) getenv('FILEVORA_TEST_REDIS_URL');
    }

    /**
     * Metadata options for one new instance. A new PostgreSQL schema is reserved for it and
     * dropped by dropSchemas().
     *
     * @return array<string, mixed>
     */
    public static function metadata(): array
    {
        if (!self::isFull()) {
            return [];
        }
        $url = self::postgresUrl();
        if ($url === '') {
            throw new \RuntimeException('FILEVORA_TEST_PROFILE=full needs FILEVORA_TEST_POSTGRES_URL.');
        }
        $schema = 'fv_' . bin2hex(random_bytes(6));
        self::$schemas[] = $schema;

        return ['mode' => 'stored', 'url' => $url, 'schema' => $schema];
    }

    /** @return array<string, mixed> */
    public static function queue(): array
    {
        if (!self::isFull() || self::redisUrl() === '') {
            return [];
        }

        return ['redisUrl' => self::redisUrl()];
    }

    /** Empties the shared Redis database so one test never sees another test's jobs. */
    public static function resetRedis(): void
    {
        $url = self::isFull() ? self::redisUrl() : '';
        if ($url === '') {
            return;
        }
        RedisServer::flush($url);
    }

    public static function dropSchemas(): void
    {
        if (self::$schemas === []) {
            return;
        }
        $parts = parse_url(self::postgresUrl());
        if ($parts === false || empty($parts['host'])) {
            self::$schemas = [];

            return;
        }
        try {
            $pdo = new \PDO(
                'pgsql:host=' . $parts['host'] . ';port=' . ($parts['port'] ?? 5432) . ';dbname=' . ltrim((string) ($parts['path'] ?? ''), '/'),
                isset($parts['user']) ? rawurldecode($parts['user']) : null,
                isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
            );
            foreach (self::$schemas as $schema) {
                $pdo->exec('DROP SCHEMA IF EXISTS "' . $schema . '" CASCADE');
            }
        } catch (\PDOException) {
            // Best effort: the compose database is ephemeral.
        }
        self::$schemas = [];
    }
}
