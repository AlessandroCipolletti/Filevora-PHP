<?php

declare(strict_types=1);

namespace Filevora\Worker;

/**
 * One Redis command over a fresh TCP connection. AUTH and SELECT run first when
 * the URL carries credentials or a database number. TLS (rediss://) is not supported.
 */
final class Resp
{
    /**
     * @param list<string> $args
     */
    public static function command(string $url, array $args): mixed
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'REDIS_URL is not a valid URL.']);
        }
        $socket = @fsockopen((string) $parts['host'], (int) ($parts['port'] ?? 6379), $errno, $err, 2.0);
        if ($socket === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis is unavailable.', 'context' => ['errno' => $errno]]);
        }
        stream_set_timeout($socket, 2);
        try {
            if (isset($parts['pass'])) {
                $auth = isset($parts['user']) && $parts['user'] !== ''
                    ? ['AUTH', (string) $parts['user'], (string) $parts['pass']]
                    : ['AUTH', (string) $parts['pass']];
                self::exchange($socket, $auth);
            }
            $database = trim((string) ($parts['path'] ?? ''), '/');
            if ($database !== '' && ctype_digit($database)) {
                self::exchange($socket, ['SELECT', $database]);
            }

            return self::exchange($socket, $args);
        } finally {
            fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param list<string> $args
     */
    private static function exchange($socket, array $args): mixed
    {
        $payload = '*' . count($args) . "\r\n";
        foreach ($args as $arg) {
            $payload .= '$' . strlen($arg) . "\r\n" . $arg . "\r\n";
        }
        fwrite($socket, $payload);

        return self::read($socket);
    }

    /** @param resource $socket */
    private static function read($socket): mixed
    {
        $line = fgets($socket);
        if ($line === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis closed the connection.']);
        }
        $line = rtrim($line, "\r\n");
        $prefix = $line[0] ?? '';
        $rest = substr($line, 1);

        return match ($prefix) {
            '+' => $rest,
            '-' => throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Redis returned an error.']),
            ':' => (int) $rest,
            '$' => $rest === '-1' ? null : self::readBulk($socket, (int) $rest),
            '*' => (int) $rest < 0 ? null : self::readArray($socket, (int) $rest),
            default => $rest,
        };
    }

    /**
     * @param resource $socket
     * @return list<mixed>
     */
    private static function readArray($socket, int $count): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = self::read($socket);
        }

        return $items;
    }

    /** @param resource $socket */
    private static function readBulk($socket, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = fread($socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        fread($socket, 2);

        return $data;
    }
}
