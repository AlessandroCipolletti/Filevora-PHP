<?php

declare(strict_types=1);

namespace Filevora\Tests\Support;

use Filevora\Testing\LocalStack;

/**
 * Infrastructure for one test instance.
 *
 * Every instance uses stored metadata, Redis, and the shared S3 emulator.
 * The default profile stores metadata in a SQLite file under the instance
 * directory. FILEVORA_TEST_PROFILE=full uses a fresh PostgreSQL schema and
 * FILEVORA_TEST_REDIS_URL. Object bytes always go to the S3 emulator.
 * storage.root stays a local directory for the worker lease.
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
        return LocalStack::redisUrl();
    }

    public static function s3Endpoint(): string
    {
        return LocalStack::s3Endpoint();
    }

    /**
     * Metadata options for one new instance. A PostgreSQL schema is reserved
     * in the full profile and dropped by dropSchemas().
     *
     * @return array<string, mixed>
     */
    public static function metadata(string $directory): array
    {
        if (!self::isFull()) {
            return ['mode' => 'stored', 'url' => 'sqlite://' . $directory . '/meta.sqlite'];
        }
        $url = self::postgresUrl();
        if ($url === '') {
            throw new \RuntimeException('FILEVORA_TEST_PROFILE=full needs FILEVORA_TEST_POSTGRES_URL.');
        }
        $schema = 'fv_' . bin2hex(random_bytes(6));
        self::$schemas[] = $schema;

        return ['mode' => 'stored', 'url' => $url, 'schema' => $schema];
    }

    /**
     * @return array<string, mixed>
     */
    public static function storage(string $localRoot): array
    {
        return LocalStack::storage($localRoot);
    }

    /** @return array<string, mixed> */
    public static function queue(): array
    {
        return ['redisUrl' => self::redisUrl()];
    }

    /** Empties the shared Redis database so one test never sees another test's jobs. */
    public static function resetRedis(): void
    {
        LocalStack::flushRedis();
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
