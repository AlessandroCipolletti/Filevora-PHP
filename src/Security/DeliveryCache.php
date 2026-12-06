<?php

declare(strict_types=1);

namespace Filevora\Security;

use Filevora\Worker\Resp;

/**
 * Redis map of ready delivery URLs. Keys live under filevora:delivery:.
 * Turn it off with FILEVORA_DELIVERY_URL_CACHE_ENABLED=false. A command error
 * leaves delivery working: the URL is signed again.
 */
final class DeliveryCache
{
    private const PREFIX = 'filevora:delivery:';

    public static function key(string $tenantId, string $assetId, string $salt, string $audience): string
    {
        return self::PREFIX . $tenantId . ':' . $assetId . ':' . $salt . ':' . $audience;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    public static function read(array $config, string $key): ?array
    {
        try {
            $raw = self::command($config, ['GET', $key]);
            if (!is_string($raw) || $raw === '') {
                return null;
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) && !array_is_list($decoded) ? $decoded : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $config */
    public static function write(array $config, string $key, array $value, int $ttlSeconds): void
    {
        try {
            $ttl = max(1, $ttlSeconds);
            self::command($config, ['SET', $key, \Filevora\Support::json($value), 'EX', (string) $ttl]);
        } catch (\Throwable) {
            // A cache miss falls through to signing.
        }
    }

    /** Drop every cached URL map for one asset. A short TTL still expires what this misses. */
    public static function invalidate(array $config, string $tenantId, string $assetId): void
    {
        $match = self::PREFIX . $tenantId . ':' . $assetId . ':*';
        try {
            $cursor = '0';
            do {
                $reply = self::command($config, ['SCAN', $cursor, 'MATCH', $match, 'COUNT', '50']);
                if (!is_array($reply) || count($reply) < 2) {
                    return;
                }
                $cursor = (string) $reply[0];
                $keys = is_array($reply[1]) ? $reply[1] : [];
                $names = [];
                foreach ($keys as $item) {
                    if (is_string($item) && $item !== '') {
                        $names[] = $item;
                    }
                }
                if ($names !== []) {
                    self::command($config, array_merge(['DEL'], $names));
                }
            } while ($cursor !== '0');
        } catch (\Throwable) {
            // A short TTL still expires stale URLs.
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param list<string> $args
     */
    private static function command(array $config, array $args): mixed
    {
        if (!(bool) ($config['delivery']['urlCacheEnabled'] ?? true)) {
            return null;
        }
        $url = (string) ($config['queue']['redisUrl'] ?? '');
        if ($url === '') {
            return null;
        }

        return Resp::command($url, $args);
    }
}
