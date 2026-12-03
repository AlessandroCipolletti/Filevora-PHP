<?php

declare(strict_types=1);

namespace Filevora\Safety;

/**
 * Strip location metadata from a JPEG or PNG. `all` drops the whole EXIF block.
 * `none` returns the same bytes. Other containers are unchanged.
 */
final class Exif
{
    public static function strip(string $bytes, string $mode): string
    {
        if ($mode === 'none' || $mode === '') {
            return $bytes;
        }
        if (self::isPng($bytes)) {
            return self::stripPng($bytes, $mode);
        }
        if (self::isJpeg($bytes)) {
            return self::stripJpeg($bytes, $mode);
        }

        return $bytes;
    }

    private static function isJpeg(string $bytes): bool
    {
        return strlen($bytes) > 4 && $bytes[0] === "\xFF" && $bytes[1] === "\xD8";
    }

    private static function isPng(string $bytes): bool
    {
        return strlen($bytes) > 8 && str_starts_with($bytes, "\x89PNG");
    }

    private static function stripJpeg(string $bytes, string $mode): string
    {
        $parts = [substr($bytes, 0, 2)];
        $offset = 2;
        $length = strlen($bytes);
        while ($offset + 4 < $length) {
            if ($bytes[$offset] !== "\xFF") {
                break;
            }
            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xDA || $marker === 0xD9) {
                $parts[] = substr($bytes, $offset);
                $offset = $length;
                break;
            }
            $size = (ord($bytes[$offset + 2]) << 8) | ord($bytes[$offset + 3]);
            $end = $offset + 2 + $size;
            if ($end > $length) {
                break;
            }
            $segment = substr($bytes, $offset, $end - $offset);
            if ($marker === 0xE1 && substr($segment, 4, 4) === 'Exif') {
                if ($mode !== 'all') {
                    $cleaned = self::stripGpsTiff(substr($segment, 10));
                    $next = substr($segment, 0, 10) . $cleaned;
                    $segmentLength = strlen($next) - 2;
                    $next[2] = chr(($segmentLength >> 8) & 0xFF);
                    $next[3] = chr($segmentLength & 0xFF);
                    $parts[] = $next;
                }
            } else {
                $parts[] = $segment;
            }
            $offset = $end;
        }
        if ($offset < $length) {
            $parts[] = substr($bytes, $offset);
        }

        return implode('', $parts);
    }

    private static function stripPng(string $bytes, string $mode): string
    {
        $parts = [substr($bytes, 0, 8)];
        $offset = 8;
        $length = strlen($bytes);
        while ($offset + 12 <= $length) {
            $chunkLength = self::u32($bytes, $offset, false);
            $end = $offset + 12 + $chunkLength;
            if ($end > $length) {
                break;
            }
            $type = substr($bytes, $offset + 4, 4);
            $chunk = substr($bytes, $offset, $end - $offset);
            if ($type === 'eXIf') {
                if ($mode !== 'all') {
                    $cleaned = self::stripGpsTiff(substr($chunk, 8, $chunkLength));
                    $parts[] = self::pngChunk('eXIf', $cleaned);
                }
            } else {
                $parts[] = $chunk;
            }
            $offset = $end;
        }
        if ($offset < $length) {
            $parts[] = substr($bytes, $offset);
        }

        return implode('', $parts);
    }

    /** Drop the GPS IFD pointer (tag 0x8825) and the IFD it points at. */
    public static function stripGpsTiff(string $tiff): string
    {
        if (strlen($tiff) < 8) {
            return $tiff;
        }
        $little = $tiff[0] === 'I' && $tiff[1] === 'I';
        $ifd = self::u32($tiff, 4, $little);
        if ($ifd + 2 > strlen($tiff)) {
            return $tiff;
        }
        $count = self::u16($tiff, $ifd, $little);
        $gps = null;
        $kept = [];
        for ($index = 0; $index < $count; $index++) {
            $entry = $ifd + 2 + $index * 12;
            if ($entry + 12 > strlen($tiff)) {
                return $tiff;
            }
            $tag = self::u16($tiff, $entry, $little);
            if ($tag === 0x8825) {
                $gps = self::u32($tiff, $entry + 8, $little);
            } else {
                $kept[] = substr($tiff, $entry, 12);
            }
        }
        if ($gps === null) {
            return $tiff;
        }
        $next = $tiff;
        self::p16($next, $ifd, count($kept), $little);
        $cursor = $ifd + 2;
        foreach ($kept as $entry) {
            $next = substr_replace($next, $entry, $cursor, 12);
            $cursor += 12;
        }
        $nextIfd = $ifd + 2 + $count * 12;
        if ($nextIfd + 4 <= strlen($next)) {
            self::p32($next, $cursor, self::u32($tiff, $nextIfd, $little), $little);
        }
        if ($gps > 0 && $gps < strlen($next)) {
            $gpsCount = $gps + 2 <= strlen($next) ? self::u16($next, $gps, $little) : 0;
            $gpsEnd = min(strlen($next), $gps + 2 + $gpsCount * 12 + 4);
            for ($i = $gps; $i < $gpsEnd; $i++) {
                $next[$i] = "\0";
            }
        }

        return $next;
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', self::crc32($type . $data));
    }

    private static function crc32(string $bytes): int
    {
        $crc = 0xFFFFFFFF;
        $length = strlen($bytes);
        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($bytes[$i]);
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 1) ? (($crc >> 1) ^ 0xEDB88320) : ($crc >> 1);
            }
        }

        return ($crc ^ 0xFFFFFFFF) & 0xFFFFFFFF;
    }

    private static function u16(string $bytes, int $offset, bool $little): int
    {
        $chunk = substr($bytes, $offset, 2);
        if (strlen($chunk) < 2) {
            return 0;
        }
        $value = unpack($little ? 'v' : 'n', $chunk);

        return (int) ($value[1] ?? 0);
    }

    private static function u32(string $bytes, int $offset, bool $little): int
    {
        $chunk = substr($bytes, $offset, 4);
        if (strlen($chunk) < 4) {
            return 0;
        }
        $value = unpack($little ? 'V' : 'N', $chunk);

        return (int) ($value[1] ?? 0);
    }

    private static function p16(string &$bytes, int $offset, int $value, bool $little): void
    {
        $bytes = substr_replace($bytes, pack($little ? 'v' : 'n', $value), $offset, 2);
    }

    private static function p32(string &$bytes, int $offset, int $value, bool $little): void
    {
        $bytes = substr_replace($bytes, pack($little ? 'V' : 'N', $value), $offset, 4);
    }
}
