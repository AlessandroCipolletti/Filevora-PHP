<?php

declare(strict_types=1);

namespace Filevora\Search;

use Filevora\Support;

/** Score cursor for semantic search. A cursor only pages the query that created it. */
final class Cursor
{
    public const MISMATCH = 'The search cursor does not match the current query or filters. Keep query, minScore, maxResults, and all filters unchanged when passing nextCursor, or omit cursor to start from the first page.';

    public static function scoreToMicros(float $raw): int
    {
        return max(-1_000_000, min(1_000_000, (int) round($raw * 1_000_000)));
    }

    /** @param array<string, mixed> $parts */
    public static function fingerprint(array $parts): string
    {
        $encoded = json_encode(self::canonical($parts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return substr(hash('sha256', $encoded), 0, 16);
    }

    /** @param array{v:int,s:int,id:string,n:int,qh:string} $payload */
    public static function encode(array $payload): string
    {
        return Support::base64Url(Support::json($payload));
    }

    /** @return array{v:int,s:int,id:string,n:int,qh:string} */
    public static function decode(string $cursor, string $fingerprint): array
    {
        $raw = Support::base64UrlDecode($cursor);
        try {
            $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => self::MISMATCH]);
        }
        if (
            !is_array($parsed)
            || ($parsed['v'] ?? null) !== 1
            || !is_int($parsed['s'] ?? null)
            || !is_string($parsed['id'] ?? null)
            || !is_int($parsed['n'] ?? null)
            || $parsed['n'] < 0
            || ($parsed['qh'] ?? null) !== $fingerprint
        ) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => self::MISMATCH]);
        }

        return [
            'v' => 1,
            's' => $parsed['s'],
            'id' => $parsed['id'],
            'n' => $parsed['n'],
            'qh' => $parsed['qh'],
        ];
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'canonical'], $value);
        }
        ksort($value);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::canonical($item);
        }

        return $out;
    }
}
