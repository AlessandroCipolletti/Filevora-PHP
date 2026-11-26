<?php

declare(strict_types=1);

namespace Filevora\Storage;

use Psr\Http\Message\StreamInterface;

/** Copies PHP streams in fixed-size chunks while hashing, so large bodies never sit in memory. */
final class Streams
{
    public const CHUNK = 1048576;

    /**
     * @param resource $out
     * @return array{bytes:int,sha256:string}
     */
    public static function copy(StreamInterface $in, mixed $out, ?int $maxBytes = null): array
    {
        $ctx = hash_init('sha256');
        $bytes = 0;
        while (!$in->eof()) {
            $chunk = $in->read(self::CHUNK);
            if ($chunk === '') {
                break;
            }
            $bytes += strlen($chunk);
            if ($maxBytes !== null && $bytes > $maxBytes) {
                throw new \RuntimeException('stream exceeded ' . $maxBytes . ' bytes');
            }
            hash_update($ctx, $chunk);
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw new \RuntimeException('short write');
            }
        }

        return ['bytes' => $bytes, 'sha256' => hash_final($ctx)];
    }
}
