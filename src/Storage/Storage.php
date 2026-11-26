<?php

declare(strict_types=1);

namespace Filevora\Storage;

interface Storage
{
    /** @return array{driver:string,multipart:bool,presignedUpload:bool,presignedDownload:bool,rangeReads:bool} */
    public function capabilities(): array;

    /** @return array{key:string,bytes:int,etag:string,checksum:?string} */
    public function putObject(string $key, string $body, ?string $contentType = null): array;

    public function getObject(string $key): string;

    /** @return array{key:string,bytes:int,etag:?string,contentType:?string}|null */
    public function headObject(string $key): ?array;

    public function deleteObject(string $key): void;

    public function getObjectRange(string $key, int $start, int $end): string;

    /** @return list<array{key:string,bytes:int,modifiedAt:string}> */
    public function list(string $prefix): array;

    public function localPath(string $key): ?string;

    /** @param list<string> $keys @return array{key:string,bytes:int,etag:string,checksum:string} */
    public function concat(array $keys, string $destKey, string $contentType): array;

    public function close(): void;
}
