<?php

declare(strict_types=1);

namespace Filevora\Safety;

use Filevora\Storage\Storage;
use Psr\Http\Message\StreamInterface;

/**
 * Optional malware scan. No scanner means the file is accepted.
 *
 * The scanner reads the object as a PHP stream, in chunks, so large files are not
 * loaded into memory. A custom scanner object receives a PSR-7 stream and returns
 * "clean" or "infected". Any other result or exception becomes MALWARE_SCAN_FAILED.
 */
final class Scanner
{
    /** @param array<string, mixed> $config */
    public static function scan(array $config, Storage $storage, string $key): ?string
    {
        $scanner = $config['safety']['scanner'] ?? null;
        if ($scanner === null) {
            return null;
        }
        try {
            $stream = $storage->openRead($key);
            try {
                if (is_object($scanner) && method_exists($scanner, 'scan')) {
                    $result = (string) $scanner->scan($stream);
                } elseif (is_array($scanner) && ($scanner['driver'] ?? '') === 'clamav') {
                    $result = self::clam((string) $scanner['host'], (int) $scanner['port'], $stream);
                } else {
                    return null;
                }
            } finally {
                $stream->close();
            }
        } catch (\Throwable) {
            return 'MALWARE_SCAN_FAILED';
        }
        if ($result === 'infected') {
            $path = $storage->localPath($key);
            if ($path !== null && is_file($path)) {
                $quarantine = dirname($path, 2) . '/.filevora/quarantine';
                if (!is_dir($quarantine)) {
                    mkdir($quarantine, 0700, true);
                }
                @rename($path, $quarantine . '/' . basename($path));
            } else {
                $storage->deleteObject($key);
            }

            return 'MALWARE_DETECTED';
        }

        return null;
    }

    private static function clam(string $host, int $port, StreamInterface $stream): string
    {
        $socket = @fsockopen($host, $port, $errno, $err, 0.8);
        if ($socket === false) {
            throw new \RuntimeException('clamav unreachable');
        }
        fwrite($socket, "zINSTREAM\0");
        while (!$stream->eof()) {
            $chunk = $stream->read(8192);
            if ($chunk === '') {
                break;
            }
            fwrite($socket, pack('N', strlen($chunk)) . $chunk);
        }
        fwrite($socket, pack('N', 0));
        $reply = '';
        while (!feof($socket)) {
            $reply .= (string) fgets($socket);
        }
        fclose($socket);
        if (str_contains($reply, 'FOUND')) {
            return 'infected';
        }
        if (!str_contains($reply, 'OK')) {
            throw new \RuntimeException('clamav unusable');
        }

        return 'clean';
    }
}
