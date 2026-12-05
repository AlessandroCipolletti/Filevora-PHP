<?php

declare(strict_types=1);

namespace Filevora\Metadata;

use Filevora\Support;

/** Stored mode on SQLite, PostgreSQL, or MySQL. */
final class SqlStore implements Store
{
    private bool $migrated = false;

    private function __construct(private \PDO $pdo, private string $dialect)
    {
    }

    /** @param array<string, mixed> $metadata */
    public static function open(array $metadata): self
    {
        $driver = (string) $metadata['driver'];
        if ($driver === 'sqlite') {
            $path = (string) ($metadata['filename'] !== '' ? $metadata['filename'] : '');
            if ($path === '') {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Stored mode needs FILEVORA_DATABASE_URL.']);
            }
            $dir = dirname($path);
            if ($dir !== '.' && !is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            $pdo = new \PDO('sqlite:' . $path, null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $store = new self($pdo, 'sqlite');
        } else {
            $parsed = self::parseUrl((string) ($metadata['url'] ?? ''));
            if ($driver === 'postgres') {
                $dsn = 'pgsql:host=' . $parsed['host'] . ';port=' . $parsed['port'] . ';dbname=' . $parsed['db'];
                $pdo = new \PDO($dsn, $parsed['user'], $parsed['pass'], [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]);
                $schema = (string) ($metadata['schema'] ?? 'filevora');
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
                    throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The Filevora configuration is invalid.']);
                }
                $pdo->exec('CREATE SCHEMA IF NOT EXISTS "' . $schema . '"');
                $pdo->exec('SET search_path TO "' . $schema . '"');
                $store = new self($pdo, 'postgres');
            } else {
                $dsn = 'mysql:host=' . $parsed['host'] . ';port=' . $parsed['port'] . ';dbname=' . $parsed['db'] . ';charset=utf8mb4';
                $pdo = new \PDO($dsn, $parsed['user'], $parsed['pass'], [
                    \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                ]);
                $store = new self($pdo, 'mysql');
            }
        }
        if ($metadata['autoMigrate'] ?? true) {
            $store->migrate();
        }

        return $store;
    }

    public function migrate(): void
    {
        if ($this->migrated) {
            return;
        }
        $text = static fn (string $default): string => $default;
        $d = static function (string $value) {
            return $value;
        };
        $id = $this->dialect === 'mysql' ? 'VARCHAR(64)' : 'TEXT';
        $tenant = $this->dialect === 'mysql' ? 'VARCHAR(191)' : 'TEXT';
        // MySQL cannot index TEXT without a key length, so indexed columns are VARCHAR there.
        $stamp = $this->dialect === 'mysql' ? 'VARCHAR(64)' : 'TEXT';
        $status = $this->dialect === 'mysql' ? 'VARCHAR(32)' : 'TEXT';
        $def = function (string $sqlDefault) {
            if ($this->dialect === 'mysql' && str_starts_with($sqlDefault, "'")) {
                return 'DEFAULT (' . $sqlDefault . ')';
            }

            return 'DEFAULT ' . $sqlDefault;
        };
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS filevora_assets (
              id ' . $id . ' PRIMARY KEY,
              tenant_id ' . $tenant . ' NOT NULL,
              owner_id ' . $tenant . ' NOT NULL,
              original_name TEXT NOT NULL,
              declared_mime TEXT NOT NULL ' . $def("'application/octet-stream'") . ',
              detected_mime TEXT,
              bytes INTEGER NOT NULL DEFAULT 0,
              checksum TEXT,
              original_object_key TEXT,
              visibility TEXT NOT NULL ' . $def("'private'") . ',
              upload_state TEXT NOT NULL,
              processing_state TEXT NOT NULL,
              preset TEXT,
              metadata_json TEXT NOT NULL ' . $def("'{}'") . ',
              pinned INTEGER NOT NULL DEFAULT 0,
              created_at ' . $stamp . ' NOT NULL ' . $def("''") . ',
              updated_at ' . $stamp . ' NOT NULL ' . $def("''") . ',
              deleted_at TEXT,
              grace_until TEXT,
              last_touch_at TEXT,
              last_accessed_at TEXT,
              url_salt TEXT,
              session_id ' . ($this->dialect === 'mysql' ? 'VARCHAR(64)' : 'TEXT') . ',
              session_status TEXT,
              transport TEXT,
              part_size INTEGER,
              declared_bytes INTEGER,
              part_count INTEGER,
              expires_at TEXT,
              idempotency_key ' . ($this->dialect === 'mysql' ? 'VARCHAR(255)' : 'TEXT') . ',
              session_owner_id ' . $tenant . ',
              storage_upload_id TEXT,
              session_object_key TEXT,
              session_checksum TEXT,
              session_metadata_json TEXT,
              session_created_at TEXT,
              parts_json TEXT,
              description_long TEXT,
              description_short TEXT,
              description_status ' . $status . ',
              description_error TEXT,
              described_at TEXT,
              description_model TEXT,
              describe_requested INTEGER NOT NULL DEFAULT 0,
              library_hidden INTEGER NOT NULL DEFAULT 0,
              text_content TEXT
            )',
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS filevora_asset_versions (
              id ' . $id . ' PRIMARY KEY,
              file_id ' . $id . ' NOT NULL,
              name ' . ($this->dialect === 'mysql' ? 'VARCHAR(255)' : 'TEXT') . ' NOT NULL,
              recipe_id ' . ($this->dialect === 'mysql' ? 'VARCHAR(255)' : 'TEXT') . ' NOT NULL,
              recipe_version INTEGER NOT NULL,
              storage_key TEXT NOT NULL,
              mime TEXT NOT NULL,
              bytes INTEGER NOT NULL,
              width INTEGER,
              height INTEGER,
              duration_ms INTEGER,
              checksum TEXT NOT NULL,
              status ' . $status . ' NOT NULL,
              created_at ' . $stamp . ' NOT NULL ' . $def("''") . '
            )',
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS filevora_asset_tags (
              asset_id ' . $id . ' NOT NULL,
              tag ' . $tenant . ' NOT NULL,
              category ' . $tenant . ' NOT NULL,
              origin ' . ($this->dialect === 'mysql' ? "VARCHAR(32) NOT NULL DEFAULT 'manual'" : "TEXT NOT NULL DEFAULT 'manual'") . ',
              PRIMARY KEY (asset_id, category, tag)
            )',
        );
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS filevora_asset_favorites (
              tenant_id ' . $tenant . ' NOT NULL,
              principal_id ' . $tenant . ' NOT NULL,
              asset_id ' . $id . ' NOT NULL,
              created_at ' . $stamp . ' NOT NULL ' . $def("''") . ',
              PRIMARY KEY (tenant_id, principal_id, asset_id)
            )',
        );
        $blob = $this->dialect === 'postgres' ? 'BYTEA' : 'BLOB';
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS filevora_asset_embeddings (
              asset_id ' . $id . ' PRIMARY KEY,
              tenant_id ' . $tenant . ' NOT NULL,
              model ' . $tenant . ' NOT NULL,
              dimensions INTEGER NOT NULL,
              embedding ' . $blob . ' NOT NULL,
              source ' . $tenant . ' NOT NULL,
              content_hash ' . ($this->dialect === 'mysql' ? 'VARCHAR(64)' : 'TEXT') . ' NOT NULL,
              embedded_at ' . ($this->dialect === 'mysql' ? 'VARCHAR(64)' : 'TEXT') . ' NOT NULL
            )',
        );
        $indexes = [
            'CREATE INDEX IF NOT EXISTS filevora_assets_tenant_created ON filevora_assets (tenant_id, created_at, id)',
            'CREATE UNIQUE INDEX IF NOT EXISTS filevora_assets_session ON filevora_assets (session_id)',
            'CREATE UNIQUE INDEX IF NOT EXISTS filevora_assets_idem ON filevora_assets (tenant_id, idempotency_key)',
            'CREATE UNIQUE INDEX IF NOT EXISTS filevora_asset_versions_recipe ON filevora_asset_versions (file_id, name, recipe_id, recipe_version)',
            'CREATE INDEX IF NOT EXISTS filevora_asset_tags_tag ON filevora_asset_tags (tag)',
            'CREATE INDEX IF NOT EXISTS filevora_assets_tenant_updated ON filevora_assets (tenant_id, updated_at, id)',
            'CREATE INDEX IF NOT EXISTS filevora_asset_versions_file ON filevora_asset_versions (file_id, status)',
            'CREATE INDEX IF NOT EXISTS filevora_assets_description_status ON filevora_assets (description_status)',
        ];
        foreach ($indexes as $sql) {
            $statement = $this->dialect === 'mysql' ? str_replace('IF NOT EXISTS ', '', $sql) : $sql;
            try {
                $this->pdo->exec($statement);
            } catch (\PDOException $error) {
                if (!preg_match('/duplicate|already exists/i', $error->getMessage())) {
                    throw $error;
                }
            }
        }
        foreach ([
            'last_accessed_at TEXT',
            'url_salt TEXT',
            'description_long TEXT',
            'description_short TEXT',
            'description_status TEXT',
            'description_error TEXT',
            'described_at TEXT',
            'description_model TEXT',
            'describe_requested INTEGER DEFAULT 0',
            'library_hidden INTEGER DEFAULT 0',
            'text_content TEXT',
        ] as $column) {
            try {
                $this->pdo->exec('ALTER TABLE filevora_assets ADD COLUMN ' . $column);
            } catch (\PDOException $error) {
                if (!preg_match('/duplicate|already exists/i', $error->getMessage())) {
                    // SQLite says "duplicate column name".
                    if (!str_contains(strtolower($error->getMessage()), 'duplicate column')) {
                        // Ignore add-column races. A missing column would fail the next query.
                    }
                }
            }
        }
        $origin = $this->dialect === 'mysql'
            ? "origin VARCHAR(32) NOT NULL DEFAULT 'manual'"
            : "origin TEXT DEFAULT 'manual'";
        try {
            $this->pdo->exec('ALTER TABLE filevora_asset_tags ADD COLUMN ' . $origin);
        } catch (\PDOException $error) {
            if (!preg_match('/duplicate|already exists/i', $error->getMessage()) && !str_contains(strtolower($error->getMessage()), 'duplicate column')) {
                // A missing column fails the next tag write. Ignore add-column races.
            }
        }
        $this->migrated = true;
        unset($text, $d);
    }

    public function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function insertAsset(array $row): void
    {
        $this->exec(
            'INSERT INTO filevora_assets (
                id, tenant_id, owner_id, original_name, declared_mime, detected_mime, bytes, checksum,
                original_object_key, visibility, upload_state, processing_state, preset, metadata_json,
                pinned, created_at, updated_at, deleted_at, url_salt, describe_requested, description_status, description_error
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $row['id'], $row['tenant_id'], $row['owner_id'], $row['original_name'], $row['declared_mime'],
                $row['detected_mime'], $row['bytes'], $row['checksum'], $row['original_object_key'], $row['visibility'],
                $row['upload_state'], $row['processing_state'], $row['preset'], $row['metadata_json'],
                (int) ($row['pinned'] ?? 0), $row['created_at'], $row['updated_at'], $row['deleted_at'],
                $row['url_salt'] ?? null, (int) ($row['describe_requested'] ?? 0), $row['description_status'] ?? null,
                $row['description_error'] ?? null,
            ],
        );
    }

    public function updateAsset(string $id, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $sets = [];
        $params = [];
        foreach ($fields as $column => $value) {
            if (!preg_match('/^[a-z_]+$/', (string) $column)) {
                continue;
            }
            $sets[] = $column . ' = ?';
            $params[] = $value;
        }
        $params[] = $id;
        $this->exec('UPDATE filevora_assets SET ' . implode(', ', $sets) . ' WHERE id = ?', $params);
    }

    public function getAsset(string $id): ?array
    {
        return $this->one('SELECT * FROM filevora_assets WHERE id = ?', [$id]);
    }

    public function assetsForTenant(string $tenantId): array
    {
        return $this->all('SELECT * FROM filevora_assets WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);
    }

    public function sessionById(string $sessionId): ?array
    {
        $row = $this->one('SELECT * FROM filevora_assets WHERE session_id = ?', [$sessionId]);

        return $row ? $this->sessionFromAsset($row) : null;
    }

    public function sessionForFile(string $fileId): ?array
    {
        $row = $this->one('SELECT * FROM filevora_assets WHERE id = ?', [$fileId]);

        return $row && !empty($row['session_id']) ? $this->sessionFromAsset($row) : null;
    }

    public function sessionByIdempotency(string $tenantId, string $key): ?array
    {
        $row = $this->one('SELECT * FROM filevora_assets WHERE tenant_id = ? AND idempotency_key = ?', [$tenantId, $key]);

        return $row ? $this->sessionFromAsset($row) : null;
    }

    public function saveSession(array $session): void
    {
        $this->updateAsset((string) $session['file_id'], [
            'session_id' => $session['id'],
            'session_status' => $session['status'],
            'transport' => $session['transport'],
            'part_size' => $session['part_size'],
            'declared_bytes' => $session['declared_bytes'],
            'part_count' => $session['part_count'],
            'expires_at' => $session['expires_at'],
            'idempotency_key' => $session['idempotency_key'],
            'session_owner_id' => $session['owner_id'],
            'storage_upload_id' => $session['storage_upload_id'] ?? null,
            'session_object_key' => $session['object_key'] ?? null,
            'session_checksum' => $session['checksum'] ?? null,
            'session_metadata_json' => $session['metadata_json'] ?? null,
            'session_created_at' => $session['created_at'],
        ]);
        if (array_key_exists('parts_json', $session)) {
            $this->updateAsset((string) $session['file_id'], ['parts_json' => $session['parts_json']]);
        }
    }

    public function savePart(string $sessionId, array $part): void
    {
        $row = $this->one('SELECT id, parts_json FROM filevora_assets WHERE session_id = ?', [$sessionId]);
        if (!$row) {
            return;
        }
        $parts = json_decode((string) ($row['parts_json'] ?? '[]'), true);
        if (!is_array($parts)) {
            $parts = [];
        }
        $next = [];
        $replaced = false;
        foreach ($parts as $existing) {
            if ((int) ($existing['part_number'] ?? 0) === (int) $part['part_number']) {
                $next[] = $part;
                $replaced = true;
            } else {
                $next[] = $existing;
            }
        }
        if (!$replaced) {
            $next[] = $part;
        }
        $this->updateAsset((string) $row['id'], ['parts_json' => Support::json($next)]);
    }

    public function parts(string $sessionId): array
    {
        $row = $this->one('SELECT parts_json FROM filevora_assets WHERE session_id = ?', [$sessionId]);
        $parts = json_decode((string) ($row['parts_json'] ?? '[]'), true);
        if (!is_array($parts)) {
            return [];
        }
        usort($parts, static fn ($a, $b) => ($a['part_number'] ?? 0) <=> ($b['part_number'] ?? 0));

        return $parts;
    }

    public function insertVariant(array $variant): void
    {
        $this->exec('DELETE FROM filevora_asset_versions WHERE file_id = ? AND name = ? AND recipe_id = ? AND recipe_version = ?', [
            $variant['file_id'], $variant['name'], $variant['recipe_id'], $variant['recipe_version'],
        ]);
        $this->exec(
            'INSERT INTO filevora_asset_versions (
                id, file_id, name, recipe_id, recipe_version, storage_key, mime, bytes, width, height, duration_ms, checksum, status, created_at
             ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [
                $variant['id'], $variant['file_id'], $variant['name'], $variant['recipe_id'], $variant['recipe_version'],
                $variant['storage_key'], $variant['mime'], $variant['bytes'], $variant['width'], $variant['height'],
                $variant['duration_ms'], $variant['checksum'], $variant['status'], $variant['created_at'],
            ],
        );
    }

    public function variants(string $fileId): array
    {
        return $this->all('SELECT * FROM filevora_asset_versions WHERE file_id = ?', [$fileId]);
    }

    public function markVariantsDeleted(string $fileId): void
    {
        $this->exec("UPDATE filevora_asset_versions SET status = 'deleted' WHERE file_id = ?", [$fileId]);
    }

    public function sumBytes(string $tenantId): int
    {
        $row = $this->one('SELECT COALESCE(SUM(bytes), 0) AS total FROM filevora_assets WHERE tenant_id = ? AND deleted_at IS NULL', [$tenantId]);

        return (int) ($row['total'] ?? 0);
    }

    public function replaceTags(string $assetId, array $tags, string $origin = 'gemini'): void
    {
        if ($origin === 'manual') {
            $this->exec("DELETE FROM filevora_asset_tags WHERE asset_id = ? AND origin = 'manual'", [$assetId]);
            $stored = 'manual';
        } else {
            $this->exec("DELETE FROM filevora_asset_tags WHERE asset_id = ? AND (origin IS NULL OR origin = 'gemini')", [$assetId]);
            $stored = 'gemini';
        }
        foreach ($tags as $tag) {
            $this->insertTag($assetId, (string) $tag['tag'], (string) $tag['category'], $stored);
        }
    }

    public function addManualTags(string $assetId, array $tags): void
    {
        foreach ($tags as $tag) {
            $this->insertTag($assetId, (string) $tag['tag'], (string) $tag['category'], 'manual');
        }
    }

    public function removeManualTags(string $assetId, array $tags): void
    {
        foreach ($tags as $tag) {
            $this->exec(
                "DELETE FROM filevora_asset_tags WHERE asset_id = ? AND category = ? AND tag = ? AND origin = 'manual'",
                [$assetId, $tag['category'], $tag['tag']],
            );
        }
    }

    public function setFavorite(string $tenantId, string $principalId, string $assetId, bool $favorite): void
    {
        if ($favorite) {
            try {
                $this->exec(
                    'INSERT INTO filevora_asset_favorites (tenant_id, principal_id, asset_id, created_at) VALUES (?,?,?,?)',
                    [$tenantId, $principalId, $assetId, Support::nowIso()],
                );
            } catch (\PDOException) {
                // The primary key already records this favorite.
            }

            return;
        }
        $this->exec(
            'DELETE FROM filevora_asset_favorites WHERE tenant_id = ? AND principal_id = ? AND asset_id = ?',
            [$tenantId, $principalId, $assetId],
        );
    }

    public function isFavorite(string $tenantId, string $principalId, string $assetId): bool
    {
        return $this->one(
            'SELECT asset_id FROM filevora_asset_favorites WHERE tenant_id = ? AND principal_id = ? AND asset_id = ?',
            [$tenantId, $principalId, $assetId],
        ) !== null;
    }

    private function insertTag(string $assetId, string $tag, string $category, string $origin): void
    {
        try {
            $this->exec(
                'INSERT INTO filevora_asset_tags (asset_id, tag, category, origin) VALUES (?,?,?,?)',
                [$assetId, $tag, $category, $origin],
            );
        } catch (\PDOException) {
            if ($origin === 'manual') {
                $this->exec(
                    "UPDATE filevora_asset_tags SET origin = 'manual' WHERE asset_id = ? AND category = ? AND tag = ?",
                    [$assetId, $category, $tag],
                );
            }
        }
    }

    public function tags(string $assetId): array
    {
        $rows = $this->all('SELECT tag, category FROM filevora_asset_tags WHERE asset_id = ? ORDER BY category, tag', [$assetId]);
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['tag' => (string) $row['tag'], 'category' => (string) $row['category']];
        }

        return $out;
    }

    public function putEmbedding(array $row): void
    {
        $this->exec('DELETE FROM filevora_asset_embeddings WHERE asset_id = ?', [$row['asset_id']]);
        $statement = $this->pdo->prepare(
            'INSERT INTO filevora_asset_embeddings (asset_id, tenant_id, model, dimensions, embedding, source, content_hash, embedded_at) VALUES (?,?,?,?,?,?,?,?)',
        );
        // The packed vector is binary. Bound as text, PostgreSQL rejects it for a BYTEA column.
        $blob = fopen('php://memory', 'r+');
        if ($blob === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        fwrite($blob, (string) $row['embedding']);
        rewind($blob);
        $statement->bindValue(1, $row['asset_id']);
        $statement->bindValue(2, $row['tenant_id']);
        $statement->bindValue(3, $row['model']);
        $statement->bindValue(4, $row['dimensions'], \PDO::PARAM_INT);
        $statement->bindValue(5, $blob, \PDO::PARAM_LOB);
        $statement->bindValue(6, $row['source']);
        $statement->bindValue(7, $row['content_hash']);
        $statement->bindValue(8, $row['embedded_at']);
        try {
            $statement->execute();
        } finally {
            fclose($blob);
        }
    }

    public function deleteEmbedding(string $assetId): void
    {
        $this->exec('DELETE FROM filevora_asset_embeddings WHERE asset_id = ?', [$assetId]);
    }

    public function scanEmbeddings(string $tenantId, string $model, int $dimensions, ?string $afterId, int $limit): array
    {
        $sql = 'SELECT * FROM filevora_asset_embeddings WHERE tenant_id = ? AND model = ? AND dimensions = ?';
        $params = [$tenantId, $model, $dimensions];
        if ($afterId !== null) {
            $sql .= ' AND asset_id > ?';
            $params[] = $afterId;
        }
        $sql .= ' ORDER BY asset_id ASC LIMIT ' . (int) $limit;

        $rows = $this->all($sql, $params);
        foreach ($rows as &$row) {
            // pdo_pgsql returns BYTEA as a stream. Callers expect the packed bytes.
            if (isset($row['embedding']) && is_resource($row['embedding'])) {
                $row['embedding'] = (string) stream_get_contents($row['embedding']);
            }
        }
        unset($row);

        return $rows;
    }

    public function close(): void
    {
        // PDO closes with the object.
    }

    /** @param array<string, mixed> $row */
    private function sessionFromAsset(array $row): array
    {
        return [
            'id' => $row['session_id'],
            'file_id' => $row['id'],
            'tenant_id' => $row['tenant_id'],
            'owner_id' => $row['session_owner_id'] ?: $row['owner_id'],
            'status' => $row['session_status'],
            'transport' => $row['transport'],
            'part_size' => (int) $row['part_size'],
            'declared_bytes' => (int) $row['declared_bytes'],
            'part_count' => (int) $row['part_count'],
            'expires_at' => $row['expires_at'],
            'idempotency_key' => $row['idempotency_key'],
            'declared_mime' => $row['declared_mime'],
            'filename' => $row['original_name'],
            'preset' => $row['preset'],
            'metadata_json' => $row['session_metadata_json'] ?: $row['metadata_json'],
            'checksum' => $row['session_checksum'],
            'created_at' => $row['session_created_at'] ?: $row['created_at'],
            'storage_upload_id' => $row['storage_upload_id'],
            'object_key' => $row['session_object_key'],
        ];
    }

    /** @return array{host:string,port:string,db:string,user:string,pass:string} */
    private static function parseUrl(string $url): array
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['host'])) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Unsupported database URL. Stored mode supports PostgreSQL (postgres:// or postgresql://), MySQL/MariaDB (mysql:// or mariadb://), and SQLite (sqlite:// or a file path).']);
        }
        $db = isset($parts['path']) ? ltrim((string) $parts['path'], '/') : '';
        $scheme = $parts['scheme'] ?? 'postgres';
        $port = (string) ($parts['port'] ?? (str_starts_with($scheme, 'mysql') ? 3306 : 5432));

        return [
            'host' => $parts['host'],
            'port' => $port,
            'db' => $db,
            'user' => isset($parts['user']) ? rawurldecode($parts['user']) : '',
            'pass' => isset($parts['pass']) ? rawurldecode($parts['pass']) : '',
        ];
    }

    /** @param list<mixed> $params */
    private function exec(string $sql, array $params = []): void
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
    }

    /** @param list<mixed> $params @return array<string, mixed>|null */
    private function one(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @param list<mixed> $params @return list<array<string, mixed>> */
    private function all(string $sql, array $params = []): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement->fetchAll() ?: [];
    }
}
