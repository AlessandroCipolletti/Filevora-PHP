<?php

declare(strict_types=1);

namespace Filevora;

/** Byte sniffing and MIME allow-lists. The first 64 bytes are enough. */
final class Mime
{
    /** @var list<string> */
    public const DEFAULT_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'image/gif',
        'image/avif',
        'image/heic',
        'image/heif',
        'video/mp4',
        'video/quicktime',
        'video/webm',
        'audio/mpeg',
        'audio/mp4',
        'audio/wav',
        'audio/webm',
        'audio/ogg',
        'application/pdf',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'text/csv',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    /** @var array<string, string> */
    private const EXTENSIONS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'image/avif' => 'avif',
        'image/heic' => 'heic',
        'image/heif' => 'heif',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/wav' => 'wav',
        'audio/ogg' => 'ogg',
        'audio/webm' => 'weba',
        'application/pdf' => 'pdf',
        'text/csv' => 'csv',
        'application/json' => 'json',
        'text/vtt' => 'vtt',
        'image/x-png' => 'png',
    ];

    public static function extensionForMime(string $mime): string
    {
        return self::EXTENSIONS[strtolower($mime)] ?? 'bin';
    }

    public static function sniff(string $bytes): ?string
    {
        $len = strlen($bytes);
        $ascii = static function (int $start, int $count) use ($bytes, $len): string {
            if ($start >= $len) {
                return '';
            }

            return substr($bytes, $start, min($count, $len - $start));
        };
        if ($len >= 12 && $ascii(0, 4) === 'RIFF' && $ascii(8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if ($len >= 12 && $ascii(0, 4) === 'RIFF' && $ascii(8, 4) === 'WAVE') {
            return 'audio/wav';
        }
        if ($len >= 4 && substr($bytes, 0, 4) === "\x89PNG") {
            return 'image/png';
        }
        if ($len >= 3 && substr($bytes, 0, 3) === "\xFF\xD8\xFF") {
            return 'image/jpeg';
        }
        $gif = $ascii(0, 6);
        if ($gif === 'GIF87a' || $gif === 'GIF89a') {
            return 'image/gif';
        }
        if ($ascii(0, 5) === '%PDF-') {
            return 'application/pdf';
        }
        if ($len >= 4 && substr($bytes, 0, 4) === "\x1A\x45\xDF\xA3") {
            return 'video/webm';
        }
        if ($ascii(0, 4) === 'OggS') {
            return 'audio/ogg';
        }
        if ($len >= 4 && substr($bytes, 0, 4) === "PK\x03\x04") {
            return 'application/zip';
        }
        if ($len >= 12 && $ascii(4, 4) === 'ftyp') {
            $brand = $ascii(8, 4);
            if (in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true)) {
                return 'image/heic';
            }
            if (str_starts_with($brand, 'qt')) {
                return 'video/quicktime';
            }
            if ($brand === 'M4A ' || $brand === "M4A\0") {
                return 'audio/mp4';
            }

            return 'video/mp4';
        }
        if ($len >= 3 && ($ascii(0, 3) === 'ID3' || (ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0))) {
            return 'audio/mpeg';
        }

        return null;
    }

    /** @param list<string> $allow */
    public static function allowed(string $mime, array $allow): bool
    {
        foreach ($allow as $pattern) {
            if (str_ends_with($pattern, '/*')) {
                $prefix = substr($pattern, 0, -1);
                if (str_starts_with($mime, $prefix)) {
                    return true;
                }
                continue;
            }
            if ($pattern === $mime) {
                return true;
            }
        }

        return false;
    }

    public static function compatible(string $declared, string $detected): bool
    {
        if ($declared === $detected) {
            return true;
        }
        if ($detected === 'image/heic' && ($declared === 'image/heic' || $declared === 'image/heif')) {
            return true;
        }
        if ($detected !== 'application/zip') {
            return false;
        }

        return in_array($declared, [
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ], true);
    }

    public static function family(string $mime): string
    {
        if (str_starts_with($mime, 'image/')) {
            return 'image';
        }
        if (str_starts_with($mime, 'video/')) {
            return 'video';
        }
        if (str_starts_with($mime, 'audio/')) {
            return 'audio';
        }
        if ($mime === 'application/pdf') {
            return 'pdf';
        }
        if (self::isOffice($mime)) {
            return 'office';
        }
        if ($mime === 'text/csv' || str_contains($mime, 'spreadsheetml')) {
            return 'tabular';
        }

        return 'other';
    }

    public static function isOffice(string $mime): bool
    {
        return in_array($mime, [
            'application/msword',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ], true);
    }

    public static function kind(string $mime): string
    {
        return match (self::family($mime)) {
            'image' => 'image',
            'video' => 'video',
            'audio' => 'audio',
            'pdf' => 'pdf',
            'tabular' => 'tabular',
            default => 'other',
        };
    }

    /** @param array<string, int> $limits */
    public static function maxBytes(string $mime, array $limits, int $fallback): int
    {
        if (isset($limits[$mime])) {
            return $limits[$mime];
        }
        $slash = strpos($mime, '/');
        if ($slash !== false) {
            $wild = substr($mime, 0, $slash) . '/*';
            if (isset($limits[$wild])) {
                return $limits[$wild];
            }
        }

        return $fallback;
    }
}
