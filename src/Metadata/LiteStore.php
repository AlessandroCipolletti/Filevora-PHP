<?php

declare(strict_types=1);

namespace Filevora\Metadata;

use Filevora\Storage\Keys;
use Filevora\Storage\Storage;
use Filevora\Support;

/**
 * Lite mode keeps JSON cards beside the objects.
 * files, sessions, parts, and variants each live under .filevora/.
 */
final class LiteStore implements Store
{
    /** @var array<string, array<string, mixed>> */
    private array $files = [];
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];
    /** @var array<string, list<array<string, mixed>>> */
    private array $parts = [];
    /** @var array<string, array<string, mixed>> */
    private array $variants = [];
    /** @var array<string, list<array{tag:string,category:string,origin?:string|null}>> */
    private array $tags = [];
    private bool $loaded = false;
    private ?string $generation = null;

    public function __construct(private Storage $storage)
    {
    }

    public function migrate(): void
    {
    }

    public function transaction(callable $fn): mixed
    {
        return $fn();
    }

    public function insertAsset(array $row): void
    {
        $this->load();
        $this->files[$row['id']] = $row;
        $this->flushFiles();
    }

    public function updateAsset(string $id, array $fields): void
    {
        $this->load();
        if (!isset($this->files[$id])) {
            return;
        }
        $this->files[$id] = array_merge($this->files[$id], $fields);
        $this->flushFiles();
    }

    public function getAsset(string $id): ?array
    {
        $this->load();

        return $this->files[$id] ?? null;
    }

    public function assetsForTenant(string $tenantId): array
    {
        $this->load();
        $rows = [];
        foreach ($this->files as $row) {
            if (($row['tenant_id'] ?? '') === $tenantId) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function sessionById(string $sessionId): ?array
    {
        $this->load();

        return $this->sessions[$sessionId] ?? null;
    }

    public function sessionForFile(string $fileId): ?array
    {
        $this->load();
        foreach ($this->sessions as $session) {
            if (($session['file_id'] ?? '') === $fileId) {
                return $session;
            }
        }

        return null;
    }

    public function sessionByIdempotency(string $tenantId, string $key): ?array
    {
        $this->load();
        foreach ($this->sessions as $session) {
            if (($session['tenant_id'] ?? '') === $tenantId && ($session['idempotency_key'] ?? null) === $key) {
                return $session;
            }
        }

        return null;
    }

    public function saveSession(array $session): void
    {
        $this->load();
        $this->sessions[$session['id']] = $session;
        $this->flush('sessions', $this->sessions, false);
    }

    public function savePart(string $sessionId, array $part): void
    {
        $this->load();
        $list = $this->parts[$sessionId] ?? [];
        $next = [];
        $replaced = false;
        foreach ($list as $existing) {
            if ((int) $existing['part_number'] === (int) $part['part_number']) {
                $next[] = $part;
                $replaced = true;
            } else {
                $next[] = $existing;
            }
        }
        if (!$replaced) {
            $next[] = $part;
        }
        usort($next, static fn ($a, $b) => $a['part_number'] <=> $b['part_number']);
        $this->parts[$sessionId] = $next;
        $this->flush('parts', $this->parts, true);
    }

    public function parts(string $sessionId): array
    {
        $this->load();
        $list = $this->parts[$sessionId] ?? [];
        usort($list, static fn ($a, $b) => $a['part_number'] <=> $b['part_number']);

        return $list;
    }

    public function insertVariant(array $variant): void
    {
        $this->load();
        foreach ($this->variants as $id => $existing) {
            if ($existing['file_id'] === $variant['file_id'] && $existing['name'] === $variant['name'] && $existing['recipe_id'] === $variant['recipe_id'] && (int) $existing['recipe_version'] === (int) $variant['recipe_version']) {
                unset($this->variants[$id]);
            }
        }
        $this->variants[$variant['id']] = $variant;
        $this->flush('variants', $this->variants, true);
    }

    public function variants(string $fileId): array
    {
        $this->load();
        $out = [];
        foreach ($this->variants as $variant) {
            if (($variant['file_id'] ?? '') === $fileId) {
                $out[] = $variant;
            }
        }

        return $out;
    }

    public function markVariantsDeleted(string $fileId): void
    {
        $this->load();
        foreach ($this->variants as $id => $variant) {
            if (($variant['file_id'] ?? '') === $fileId) {
                $this->variants[$id]['status'] = 'deleted';
            }
        }
        $this->flush('variants', $this->variants, true);
    }

    public function sumBytes(string $tenantId): int
    {
        $sum = 0;
        foreach ($this->assetsForTenant($tenantId) as $row) {
            if (empty($row['deleted_at'])) {
                $sum += (int) ($row['bytes'] ?? 0);
            }
        }

        return $sum;
    }

    public function replaceTags(string $assetId, array $tags, string $origin = 'gemini'): void
    {
        $stored = $origin === 'manual' ? 'manual' : 'gemini';
        $kept = [];
        foreach ($this->tags[$assetId] ?? [] as $existing) {
            $origin = $existing['origin'] ?? null;
            $current = $origin === 'manual' || $origin === 'gemini' ? $origin : 'gemini';
            if ($current === $stored) {
                continue;
            }
            $kept[] = $existing;
        }
        foreach ($tags as $tag) {
            $kept[] = [
                'tag' => (string) $tag['tag'],
                'category' => (string) $tag['category'],
                'origin' => $stored,
            ];
        }
        $this->tags[$assetId] = $kept;
    }

    public function addManualTags(string $assetId, array $tags): void
    {
        throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', ['message' => 'Tags requires stored metadata mode.']);
    }

    public function removeManualTags(string $assetId, array $tags): void
    {
        throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', ['message' => 'Tags requires stored metadata mode.']);
    }

    public function setFavorite(string $tenantId, string $principalId, string $assetId, bool $favorite): void
    {
        throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', ['message' => 'Favorites requires stored metadata mode.']);
    }

    public function isFavorite(string $tenantId, string $principalId, string $assetId): bool
    {
        return false;
    }

    public function tags(string $assetId): array
    {
        $out = [];
        foreach ($this->tags[$assetId] ?? [] as $tag) {
            $out[] = ['tag' => (string) $tag['tag'], 'category' => (string) $tag['category']];
        }

        return $out;
    }

    public function putEmbedding(array $row): void
    {
        throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE');
    }

    public function deleteEmbedding(string $assetId): void
    {
    }

    public function scanEmbeddings(string $tenantId, string $model, int $dimensions, ?string $afterId, int $limit): array
    {
        throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE');
    }

    public function close(): void
    {
    }

    private function load(): void
    {
        $gen = $this->readGeneration();
        if ($this->loaded && $this->generation === $gen) {
            return;
        }
        $this->files = $this->readTable('files', false);
        $this->sessions = $this->readTable('sessions', false);
        $this->parts = $this->readTable('parts', true);
        $this->variants = $this->readVariants();
        $this->loaded = true;
        $this->generation = $gen;
    }

    private function readGeneration(): string
    {
        try {
            if ($this->storage->headObject('.filevora/generation') === null) {
                return '0';
            }

            return trim($this->storage->getObject('.filevora/generation')) ?: '0';
        } catch (\Throwable) {
            return '0';
        }
    }

    /** @return array<string, mixed> */
    private function readTable(string $table, bool $list): array
    {
        $prefix = '.filevora/' . $table . '/';
        $out = [];
        try {
            $objects = $this->storage->list($prefix);
        } catch (\Throwable) {
            return [];
        }
        foreach ($objects as $object) {
            if (!str_ends_with($object['key'], '.json')) {
                continue;
            }
            $raw = $this->storage->getObject($object['key']);
            if ($raw === '') {
                continue;
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                continue;
            }
            $id = basename($object['key'], '.json');
            if ($list) {
                $out[$id] = array_is_list($decoded) ? $decoded : [$decoded];
            } else {
                $out[$decoded['id'] ?? $id] = $decoded;
            }
        }

        return $out;
    }

    private function flushFiles(): void
    {
        $this->flush('files', $this->files, false);
    }

    /** @return array<string, array<string, mixed>> */
    private function readVariants(): array
    {
        $out = [];
        try {
            $objects = $this->storage->list('.filevora/variants/');
        } catch (\Throwable) {
            return [];
        }
        foreach ($objects as $object) {
            if (!str_ends_with($object['key'], '.json')) {
                continue;
            }
            $decoded = json_decode($this->storage->getObject($object['key']), true);
            if (!is_array($decoded)) {
                continue;
            }
            $rows = array_is_list($decoded) ? $decoded : [$decoded];
            foreach ($rows as $row) {
                if (is_array($row) && isset($row['id'])) {
                    $out[$row['id']] = $row;
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $rows */
    private function flush(string $table, array $rows, bool $list): void
    {
        $keep = [];
        foreach ($rows as $id => $row) {
            $key = Keys::cardKey($table, (string) $id);
            $keep[$key] = true;
            if ($table === 'variants') {
                $body = [$row];
            } elseif ($list) {
                $body = array_values(is_array($row) ? $row : []);
            } else {
                $body = $row;
            }
            $this->storage->putObject($key, Support::json($body), 'application/json');
        }
        try {
            foreach ($this->storage->list('.filevora/' . $table . '/') as $object) {
                if (!isset($keep[$object['key']]) && !str_contains(substr($object['key'], strlen('.filevora/' . $table . '/')), '/')) {
                    $this->storage->deleteObject($object['key']);
                }
            }
        } catch (\Throwable) {
            // A missing prefix is an empty table.
        }
        $current = '0';
        $genKey = '.filevora/generation';
        try {
            $head = $this->storage->headObject($genKey);
            if ($head) {
                $current = trim($this->storage->getObject($genKey));
            }
        } catch (\Throwable) {
            $current = '0';
        }
        $next = (string) (((int) $current) + 1);
        $this->storage->putObject($genKey, $next, 'text/plain');
        $this->generation = $next;
    }
}
