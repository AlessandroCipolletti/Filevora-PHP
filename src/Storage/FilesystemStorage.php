<?php

declare(strict_types=1);

namespace Filevora\Storage;

use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\StreamInterface;

/** Local disk. Writes go to a partial file first and are renamed into place. */
final class FilesystemStorage implements Storage
{
    public function __construct(private string $root)
    {
    }

    public function capabilities(): array
    {
        return [
            'driver' => 'filesystem',
            'multipart' => false,
            'presignedUpload' => false,
            'presignedDownload' => false,
            'rangeReads' => true,
        ];
    }

    public function putObject(string $key, string $body, ?string $contentType = null): array
    {
        $full = $this->path($key);
        $tmp = $this->partial($full);
        if (file_put_contents($tmp, $body) === false) {
            @unlink($tmp);
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $this->publish($tmp, $full);
        $sum = hash('sha256', $body);

        return ['key' => $key, 'bytes' => strlen($body), 'etag' => $sum, 'checksum' => $sum];
    }

    public function putObjectFile(string $key, string $path, string $contentType): array
    {
        $full = $this->path($key);
        $tmp = $this->partial($full);
        if (!copy($path, $tmp)) {
            @unlink($tmp);
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $this->publish($tmp, $full);
        $sum = hash_file('sha256', $full);

        return ['key' => $key, 'bytes' => (int) filesize($full), 'etag' => $sum, 'checksum' => $sum];
    }

    public function putObjectStream(string $key, StreamInterface $stream, string $contentType): array
    {
        $full = $this->path($key);
        $tmp = $this->partial($full);
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        try {
            $copied = Streams::copy($stream, $out);
        } catch (\RuntimeException) {
            fclose($out);
            @unlink($tmp);
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        fclose($out);
        $this->publish($tmp, $full);

        return ['key' => $key, 'bytes' => $copied['bytes'], 'etag' => $copied['sha256'], 'checksum' => $copied['sha256']];
    }

    public function getObject(string $key): string
    {
        $full = $this->path($key, false);
        $body = @file_get_contents($full);
        if ($body === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return $body;
    }

    public function getObjectToFile(string $key, string $path): int
    {
        $full = $this->path($key, false);
        if (!copy($full, $path)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return (int) filesize($path);
    }

    public function openRead(string $key): StreamInterface
    {
        return new Stream($this->handle($key));
    }

    public function openRange(string $key, int $start, int $length): StreamInterface
    {
        $fh = $this->handle($key);
        if (fseek($fh, $start) !== 0) {
            fclose($fh);
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        // The stream is already at $start, so LimitStream does not seek.
        return new LimitStream(new Stream($fh), $length, $start);
    }

    /** @return resource */
    private function handle(string $key): mixed
    {
        $fh = @fopen($this->path($key, false), 'rb');
        if ($fh === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return $fh;
    }

    public function headObject(string $key): ?array
    {
        try {
            $full = $this->path($key, false);
        } catch (\Filevora\Errors\FileSdkError) {
            return null;
        }
        if (is_link($full) || !is_file($full)) {
            return null;
        }

        return ['key' => $key, 'bytes' => (int) filesize($full), 'etag' => null, 'contentType' => null];
    }

    public function deleteObject(string $key): void
    {
        try {
            $full = $this->path($key, false);
        } catch (\Filevora\Errors\FileSdkError) {
            return;
        }
        if (is_file($full) && !is_link($full)) {
            @unlink($full);
        }
    }

    public function getObjectRange(string $key, int $start, int $end): string
    {
        $fh = $this->handle($key);
        fseek($fh, $start);
        $data = stream_get_contents($fh, $end - $start + 1);
        fclose($fh);

        return $data === false ? '' : $data;
    }

    public function list(string $prefix): array
    {
        Keys::assertSafe($prefix === '' ? 'x' : (str_contains($prefix, '/') ? explode('/', $prefix)[0] . '/x' : $prefix));
        $root = $this->ensureRoot();
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink()) {
                continue;
            }
            $full = $file->getPathname();
            $key = ltrim(substr($full, strlen($root)), '/');
            if (!str_starts_with($key, $prefix)) {
                continue;
            }
            $mtime = (new \DateTimeImmutable('@' . $file->getMTime()))->setTimezone(new \DateTimeZone('UTC'));
            $out[] = [
                'key' => $key,
                'bytes' => $file->getSize(),
                'modifiedAt' => $mtime->format('Y-m-d\TH:i:s.000\Z'),
            ];
        }

        return $out;
    }

    public function localPath(string $key): string
    {
        return $this->path($key, false);
    }

    public function concat(array $keys, string $destKey, string $contentType): array
    {
        $dest = $this->path($destKey);
        $tmp = $this->partial($dest);
        $out = fopen($tmp, 'wb');
        if ($out === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $bytes = 0;
        try {
            foreach ($keys as $key) {
                $in = $this->openRead($key);
                $copied = Streams::copy($in, $out);
                $in->close();
                $bytes += $copied['bytes'];
            }
        } catch (\Throwable $error) {
            fclose($out);
            @unlink($tmp);

            throw $error instanceof \Filevora\Errors\FileSdkError ? $error : \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        fclose($out);
        $this->publish($tmp, $dest);
        $sum = hash_file('sha256', $dest);

        return ['key' => $destKey, 'bytes' => $bytes, 'etag' => $sum, 'checksum' => $sum];
    }

    public function close(): void
    {
    }

    public function root(): string
    {
        return $this->ensureRoot();
    }

    private function partial(string $full): string
    {
        return $full . '.partial-' . getmypid() . '-' . bin2hex(random_bytes(4));
    }

    private function publish(string $tmp, string $full): void
    {
        chmod($tmp, 0600);
        if (!rename($tmp, $full)) {
            @unlink($tmp);
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
    }

    private function path(string $key, bool $create = true): string
    {
        Keys::assertSafe($key);
        $root = $this->ensureRoot();
        $full = $root . '/' . $key;
        $parent = dirname($full);
        if ($create && !is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $parentReal = realpath($create ? $parent : dirname($full));
        if ($parentReal === false || !str_starts_with($parentReal, $root)) {
            throw \Filevora\fail('INVALID_STORAGE_KEY');
        }
        if (is_link($full)) {
            throw \Filevora\fail('INVALID_STORAGE_KEY');
        }

        return $full;
    }

    private function ensureRoot(): string
    {
        if (!is_dir($this->root) && !mkdir($this->root, 0700, true) && !is_dir($this->root)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $real = realpath($this->root);
        if ($real === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return $real;
    }
}
