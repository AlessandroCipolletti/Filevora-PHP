<?php

declare(strict_types=1);

namespace Filevora;

/** Shared ids, time, encoding, and redaction. */
final class Support
{
    public const VERSION = '0.4.0';
    public const JOB_SCHEMA_VERSION = 1;
    public const METADATA_EXPORT_VERSION = 1;

    public static function createId(string $prefix): string
    {
        return $prefix . '_' . self::base64Url(random_bytes(16));
    }

    public static function sha256(string $bytes): string
    {
        return hash('sha256', $bytes);
    }

    public static function nowIso(): string
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $now->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function addSeconds(string $iso, int $seconds): string
    {
        $at = new \DateTimeImmutable($iso);

        return $at->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds')
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s.v\Z');
    }

    public static function isoToUnix(string $iso): int
    {
        return (new \DateTimeImmutable($iso))->getTimestamp();
    }

    public static function base64Url(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $text): string
    {
        $pad = strlen($text) % 4;
        if ($pad !== 0) {
            $text .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($text, '-_', '+/'), true);

        return $raw === false ? '' : $raw;
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    public static function processEnv(): array
    {
        $env = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }
        foreach ($_ENV as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }
        foreach (array_keys($env) as $key) {
            $live = getenv($key);
            if ($live !== false) {
                $env[$key] = $live;
            }
        }

        return $env;
    }

    public static function redactValue(mixed $value, int $depth = 0): mixed
    {
        if ($value === null || is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }
        if ($depth > 6) {
            return '[truncated]';
        }
        if (is_string($value)) {
            $scrubbed = preg_replace(
                '/(?:sk-[A-Za-z0-9_-]{8,}|AIza[0-9A-Za-z_-]{30,}|AKIA[0-9A-Z]{16}|Bearer\s+[A-Za-z0-9._~+\/-]+=*|postgres(?:ql)?:\/\/[^:\s]+:[^@\s]+@)/i',
                '[redacted]',
                $value,
            ) ?? $value;
            if (strlen($scrubbed) > 180) {
                return substr($scrubbed, 0, 180) . '…';
            }

            return $scrubbed;
        }
        if (!is_array($value)) {
            return '[unsupported]';
        }
        $out = [];
        $count = 0;
        foreach ($value as $key => $item) {
            if ($count >= 40) {
                break;
            }
            $count++;
            if (is_string($key) && preg_match('/key|secret|token|password|authorization|credential|postgres|connectionstring|cookie/i', $key)) {
                $out[$key] = '[redacted]';
                continue;
            }
            $out[$key] = self::redactValue($item, $depth + 1);
        }

        return $out;
    }

    public static function sanitizeFilename(string $name): string
    {
        $base = $name;
        $slash = strrpos($name, '/');
        $back = strrpos($name, '\\');
        $cut = max($slash === false ? -1 : $slash, $back === false ? -1 : $back);
        if ($cut >= 0) {
            $base = substr($name, $cut + 1);
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]/', '', $base) ?? '';
        $clean = trim($clean);
        if (strlen($clean) > 180) {
            $clean = substr($clean, 0, 180);
        }

        return $clean === '' ? 'file' : $clean;
    }

    public static function safeDownloadName(string $name): string
    {
        $clean = str_replace(['"', "\r", "\n", '\\'], '', $name);
        if (strlen($clean) > 180) {
            $clean = substr($clean, 0, 180);
        }

        return $clean === '' ? 'download' : $clean;
    }

    /**
     * Host attribute bag. At most 64 keys. A key starting with `filevora` is reserved.
     *
     * @param mixed $input Null, or a flat object of string values.
     */
    public static function metadataObject(mixed $input): string
    {
        if ($input === null || $input === []) {
            return '{}';
        }
        if (!is_array($input) || array_is_list($input)) {
            throw fail('INVALID_CONFIG', ['message' => 'metadata must be an object of strings.']);
        }
        if (count($input) > 64) {
            throw fail('INVALID_CONFIG', ['message' => 'metadata accepts at most 64 keys.']);
        }
        $out = [];
        foreach ($input as $key => $value) {
            $name = (string) $key;
            if (!preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $name)) {
                throw fail('INVALID_CONFIG', ['message' => 'metadata key "' . $name . '" is not allowed.']);
            }
            if (str_starts_with($name, 'filevora')) {
                throw fail('INVALID_CONFIG', ['message' => 'metadata key "' . $name . '" is reserved.']);
            }
            if (!is_string($value) || strlen($value) > 4000) {
                throw fail('INVALID_CONFIG', ['message' => 'metadata values must be strings of at most 4000 characters.']);
            }
            $out[$name] = $value;
        }
        $json = self::json($out);
        if (strlen($json) > 32768) {
            throw fail('INVALID_CONFIG', ['message' => 'metadata JSON must be at most 32768 characters.']);
        }

        return $json;
    }

    /**
     * Host keys only. SDK keys (`filevora*`) stay internal.
     *
     * @param array<array-key, mixed> $metadata
     * @return array<string, string>
     */
    public static function publicAttrs(array $metadata): array
    {
        $attrs = [];
        foreach ($metadata as $key => $value) {
            if (!is_string($key) || str_starts_with($key, 'filevora') || !is_string($value)) {
                continue;
            }
            $attrs[$key] = $value;
        }

        return $attrs;
    }

    public static function timingEquals(string $known, string $given): bool
    {
        return hash_equals($known, $given);
    }
}
