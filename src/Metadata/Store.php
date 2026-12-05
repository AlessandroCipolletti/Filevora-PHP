<?php

declare(strict_types=1);

namespace Filevora\Metadata;

interface Store
{
    public function migrate(): void;

    public function transaction(callable $fn): mixed;

    /** @param array<string, mixed> $row */
    public function insertAsset(array $row): void;

    /** @param array<string, mixed> $fields */
    public function updateAsset(string $id, array $fields): void;

    /** @return array<string, mixed>|null */
    public function getAsset(string $id): ?array;

    /** @return list<array<string, mixed>> */
    public function assetsForTenant(string $tenantId): array;

    /** @return array<string, mixed>|null */
    public function sessionById(string $sessionId): ?array;

    /** @return array<string, mixed>|null */
    public function sessionByIdempotency(string $tenantId, string $key): ?array;

    /** The upload session attached to an asset, if any. @return array<string, mixed>|null */
    public function sessionForFile(string $fileId): ?array;

    /** @param array<string, mixed> $session */
    public function saveSession(array $session): void;

    /** @param array<string, mixed> $part */
    public function savePart(string $sessionId, array $part): void;

    /** @return list<array<string, mixed>> */
    public function parts(string $sessionId): array;

    /** @param array<string, mixed> $variant */
    public function insertVariant(array $variant): void;

    /** @return list<array<string, mixed>> */
    public function variants(string $fileId): array;

    public function markVariantsDeleted(string $fileId): void;

    public function sumBytes(string $tenantId): int;

    /**
     * Replaces tags of one origin. `gemini` deletes rows whose origin is null or gemini.
     * `manual` deletes only origin `manual`. The other origin is left in place.
     *
     * @param list<array{tag:string,category:string}> $tags
     */
    public function replaceTags(string $assetId, array $tags, string $origin = 'gemini'): void;

    /** @param list<array{tag:string,category:string}> $tags */
    public function addManualTags(string $assetId, array $tags): void;

    /** @param list<array{tag:string,category:string}> $tags */
    public function removeManualTags(string $assetId, array $tags): void;

    /** @return list<array{tag:string,category:string}> */
    public function tags(string $assetId): array;

    public function setFavorite(string $tenantId, string $principalId, string $assetId, bool $favorite): void;

    public function isFavorite(string $tenantId, string $principalId, string $assetId): bool;

    /** @param array<string, mixed> $row embedding is a binary string */
    public function putEmbedding(array $row): void;

    public function deleteEmbedding(string $assetId): void;

    /** @return list<array<string, mixed>> */
    public function scanEmbeddings(string $tenantId, string $model, int $dimensions, ?string $afterId, int $limit): array;

    public function close(): void;
}
