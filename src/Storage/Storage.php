<?php

declare(strict_types=1);

namespace Filevora\Storage;

use Psr\Http\Message\StreamInterface;

/**
 * Object storage. Large bodies move as files or streams. The string methods
 * (putObject, getObject, getObjectRange) are for small objects such as JSON
 * cards, sniff prefixes, and rendered images.
 */
interface Storage
{
    /** @return array{driver:string,multipart:bool,presignedUpload:bool,presignedDownload:bool,rangeReads:bool} */
    public function capabilities(): array;

    /** @return array{key:string,bytes:int,etag:string,checksum:?string} */
    public function putObject(string $key, string $body, ?string $contentType = null): array;

    /** Copies a local file into the object without loading it into memory. @return array{key:string,bytes:int,etag:string,checksum:string} */
    public function putObjectFile(string $key, string $path, string $contentType): array;

    /** Reads the stream to its end into the object. @return array{key:string,bytes:int,etag:string,checksum:string} */
    public function putObjectStream(string $key, StreamInterface $stream, string $contentType): array;

    /** Small objects only. */
    public function getObject(string $key): string;

    /** Writes the whole object to a local file and returns its size in bytes. */
    public function getObjectToFile(string $key, string $path): int;

    /** The whole object as a readable stream. The caller closes it. */
    public function openRead(string $key): StreamInterface;

    /** Exactly $length bytes starting at byte $start. The caller closes it. */
    public function openRange(string $key, int $start, int $length): StreamInterface;

    /** @return array{key:string,bytes:int,etag:?string,contentType:?string}|null */
    public function headObject(string $key): ?array;

    public function deleteObject(string $key): void;

    /** Small reads only, such as file signatures. */
    public function getObjectRange(string $key, int $start, int $end): string;

    /** @return list<array{key:string,bytes:int,modifiedAt:string}> */
    public function list(string $prefix): array;

    public function localPath(string $key): ?string;

    /** @param list<string> $keys @return array{key:string,bytes:int,etag:string,checksum:string} */
    public function concat(array $keys, string $destKey, string $contentType): array;

    public function close(): void;
}
