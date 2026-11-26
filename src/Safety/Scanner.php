<?php

declare(strict_types=1);

namespace Filevora\Safety;

use Filevora\Storage\Storage;

/** Optional ClamAV INSTREAM scan. No scanner means the file is accepted. */
final class Scanner
{
    /** @param array<string, mixed> $config */
    public static function scan(array $config, Storage $storage, string $key): ?string
    {
        $scanner = $config['safety']['scanner'] ?? null;
        if ($scanner === null) {
            return null;
        }
        $path = $storage->localPath($key);
        $bytes = $path && is_file($path) ? (string) file_get_contents($path) : $storage->getObject($key);
        try {
            if (is_object($scanner) && method_exists($scanner, 'scan')) {
                $result = $scanner->scan($bytes);
            } elseif (is_array($scanner) && ($scanner['driver'] ?? '') === 'clamav') {
                $result = self::clam((string) $scanner['host'], (int) $scanner['port'], $bytes);
            } else {
                return null;
            }
        } catch (\Throwable) {
            return 'MALWARE_SCAN_FAILED';
        }
        if ($result === 'infected') {
            if ($path && is_file($path)) {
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

    private static function clam(string $host, int $port, string $bytes): string
    {
        $socket = @fsockopen($host, $port, $errno, $err, 0.8);
        if ($socket === false) {
            throw new \RuntimeException('clamav unreachable');
        }
        fwrite($socket, "zINSTREAM\0");
        $offset = 0;
        $length = strlen($bytes);
        while ($offset < $length) {
            $chunk = substr($bytes, $offset, 8192);
            $offset += strlen($chunk);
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
