<?php

declare(strict_types=1);

namespace Filevora\Config;

use Filevora\Mime;
use Filevora\Presets\Presets;

/** Resolve options and FILES_* / FILEVORA_* variables into one config array. */
final class Config
{
    /** @param array<string, mixed> $options @param array<string, string> $env */
    public static function resolve(array $options = [], array $env = []): array
    {
        $fromEnv = self::optionsFromEnv($env);
        $merged = self::merge($fromEnv, $options);
        self::rejectUnknown($merged);
        $runtime = $merged['runtime'] ?? self::detectRuntime($env);
        $nodeEnv = ($env['NODE_ENV'] ?? '') === 'production' ? 'production' : (($env['NODE_ENV'] ?? '') === 'test' ? 'test' : 'development');
        $sdkEnv = $merged['env'] ?? $nodeEnv;

        $providerIn = $merged['provider'] ?? null;
        $storageDriverIn = $merged['storage']['driver'] ?? null;
        if ($providerIn === 'managed' || $providerIn === 'hybrid' || $storageDriverIn === 'managed') {
            throw \Filevora\fail('FEATURE_NOT_AVAILABLE', [
                'message' => 'The managed Filevora provider is not available. Use filesystem or your own S3 storage.',
                'context' => ['provider' => $providerIn ?? $storageDriverIn, 'reserved' => true],
            ]);
        }
        if (($merged['processing']['mode'] ?? null) === 'cloud') {
            throw \Filevora\fail('FEATURE_NOT_AVAILABLE', [
                'message' => 'Cloud processing is reserved and not available in this package.',
                'context' => ['mode' => 'cloud'],
            ]);
        }
        if (($merged['processing']['mode'] ?? null) === 'sync' && $sdkEnv !== 'test') {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'processing.mode "sync" runs jobs in the caller and is only available when env is test. Use filevora/testing.',
            ]);
        }

        $provider = $providerIn ?? 'embedded';
        if (!in_array($provider, ['embedded', 'distributed'], true)) {
            throw self::invalid('provider');
        }
        $storageDriver = $storageDriverIn ?? 'filesystem';
        if (!in_array($storageDriver, ['filesystem', 's3'], true)) {
            throw self::invalid('storage.driver');
        }
        $hostFile = $merged['metadata']['filename'] ?? null;
        $hostUrl = $merged['metadata']['url'] ?? null;
        $database = $hostUrl ?: $hostFile;
        if (($merged['metadata']['mode'] ?? null) === 'stored' && !$database) {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'Stored mode needs FILEVORA_DATABASE_URL. Stored mode supports PostgreSQL (postgres:// or postgresql://), MySQL/MariaDB (mysql:// or mariadb://), and SQLite (sqlite:// or a file path). Omit the database URL to run in lite mode.',
            ]);
        }
        $metadataMode = $merged['metadata']['mode'] ?? ($database ? 'stored' : 'lite');
        if (!in_array($metadataMode, ['lite', 'stored'], true)) {
            throw self::invalid('metadata.mode');
        }
        $hostDb = $metadataMode === 'stored' && $database ? self::hostDatabase((string) $database) : null;
        $metadataDriver = $hostDb['driver'] ?? 'sqlite';
        $mode = $merged['processing']['mode'] ?? ($provider === 'distributed' ? 'distributed' : 'worker');
        if (!in_array($mode, ['worker', 'inline', 'distributed', 'sync'], true)) {
            throw self::invalid('processing.mode');
        }
        $spawn = $merged['processing']['spawn'] ?? ($mode === 'worker' ? 'on-demand' : 'never');
        $singleHost = (bool) ($merged['singleHostAcknowledged'] ?? false);
        $root = (string) ($merged['storage']['root'] ?? './.files/objects');
        $allowPublic = (bool) ($merged['defaults']['allowPublicFiles'] ?? false);
        $visibility = (string) ($merged['defaults']['visibility'] ?? 'private');
        if (!in_array($visibility, ['private', 'public'], true)) {
            throw self::invalid('defaults.visibility');
        }
        if ($visibility === 'public' && !$allowPublic) {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'Public visibility requires defaults.allowPublicFiles or FILES_ALLOW_PUBLIC_FILES=true.',
            ]);
        }
        if ($storageDriver === 's3' && empty($merged['storage']['s3']['bucket'])) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'S3 storage requires storage.s3.bucket or FILES_S3_BUCKET.']);
        }
        $retention = $merged['retention'] ?? [];
        if (($retention['enabled'] ?? false) === true && ($retention['maxAgeDays'] ?? null) === null && ($retention['unusedAfterDays'] ?? null) === null) {
            throw \Filevora\fail('RETENTION_POLICY_UNSAFE', [
                'message' => 'Retention is enabled but neither max age nor an inactivity TTL is set.',
            ]);
        }
        $needsAck = $storageDriver === 'filesystem' || ($metadataMode === 'stored' && $metadataDriver === 'sqlite');
        if ($sdkEnv === 'production' && $needsAck && !$singleHost) {
            throw \Filevora\fail('UNSAFE_PRODUCTION_CONFIG', [
                'message' => 'Production filesystem or SQLite storage requires singleHostAcknowledged.',
                'context' => ['storageDriver' => $storageDriver, 'metadataDriver' => $metadataDriver],
            ]);
        }
        if ($sdkEnv === 'production' && $storageDriver === 'filesystem' && self::ephemeral($root)) {
            throw \Filevora\fail('UNSAFE_PRODUCTION_CONFIG', [
                'message' => 'Production filesystem storage cannot use an ephemeral temp directory.',
                'context' => ['root' => $root],
            ]);
        }
        if (($runtime === 'serverless' || $runtime === 'edge') && $mode === 'worker' && $spawn === 'on-demand') {
            throw \Filevora\fail('WORKER_UNSUPPORTED_RUNTIME', ['context' => ['runtime' => $runtime, 'mode' => $mode, 'spawn' => $spawn]]);
        }
        if ($mode === 'distributed' && $spawn === 'on-demand') {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'Distributed processing cannot auto-spawn a worker. Deploy `filevora worker` separately.',
            ]);
        }
        if ($provider === 'distributed' && ($storageDriver !== 's3' || $metadataDriver !== 'postgres')) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Distributed mode requires S3-compatible storage and Postgres metadata.']);
        }

        $presets = Presets::normalizeCustom(is_array($merged['presets'] ?? null) ? $merged['presets'] : []);
        $presetName = (string) ($merged['defaults']['preset'] ?? 'web-optimized');
        Presets::assertConfigured($presetName, $presets);

        $chunkBytes = (int) ($merged['upload']['chunkBytes'] ?? ($merged['storage']['s3']['partSizeBytes'] ?? 8 * 1024 * 1024));
        self::bounds('upload.chunkBytes', $chunkBytes, 64 * 1024, 5 * 1024 * 1024 * 1024);
        if ($chunkBytes < 5 * 1024 * 1024 && $storageDriver === 's3' && $sdkEnv === 'production') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'S3 part size must be at least 5 MiB in production, except the final part.']);
        }
        $signing = self::signingSecrets(
            is_array($merged['signingSecrets'] ?? null) ? $merged['signingSecrets'] : null,
            isset($merged['signingSecret']) ? (string) $merged['signingSecret'] : null,
            $env['FILEVORA_SIGNING_SECRET'] ?? null,
            $env['FILES_SIGNING_SECRET'] ?? null,
        );
        $thumb = (int) ($merged['defaults']['thumbnailWidth'] ?? 480);
        if (!in_array($thumb, [320, 480], true)) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'FILES_THUMBNAIL_WIDTH and defaults.thumbnailWidth must be 320 or 480.']);
        }
        $maxFile = (int) ($merged['defaults']['maxFileBytes'] ?? 100 * 1024 * 1024);
        $s3 = $merged['storage']['s3'] ?? [];
        $gemini = $merged['gemini'] ?? [];
        $resolved = [
            'env' => $sdkEnv,
            'provider' => $provider,
            'runtime' => $runtime,
            'singleHostAcknowledged' => $singleHost,
            'strict' => (bool) ($merged['strict'] ?? true),
            'signingSecrets' => $signing,
            'storage' => [
                'driver' => $storageDriver,
                'root' => $root,
                's3' => [
                    'region' => (string) ($s3['region'] ?? 'us-east-1'),
                    'bucket' => (string) ($s3['bucket'] ?? ''),
                    'forcePathStyle' => (bool) ($s3['forcePathStyle'] ?? !empty($s3['endpoint'])),
                    'multipartThresholdBytes' => (int) ($s3['multipartThresholdBytes'] ?? 16 * 1024 * 1024),
                    'partSizeBytes' => (int) ($s3['partSizeBytes'] ?? $chunkBytes),
                    'signedUrlTtlSeconds' => (int) ($s3['signedUrlTtlSeconds'] ?? 900),
                    'uploadGrantTtlSeconds' => (int) ($s3['uploadGrantTtlSeconds'] ?? 900),
                ],
            ],
            'metadata' => [
                'mode' => $metadataMode,
                'driver' => $metadataDriver,
                'filename' => (string) ($hostDb['filename'] ?? ''),
                'schema' => (string) ($merged['metadata']['schema'] ?? 'filevora'),
                'autoMigrate' => ($merged['metadata']['autoMigrate'] ?? true) !== false,
            ],
            'queue' => [
                'driver' => 'bullmq',
                'redisUrl' => (string) ($merged['queue']['redisUrl'] ?? ($env['REDIS_URL'] ?? ($env['FILES_REDIS_URL'] ?? ''))),
                'pollIntervalMs' => (int) ($merged['queue']['pollIntervalMs'] ?? 1000),
                'maxAttempts' => (int) ($merged['queue']['maxAttempts'] ?? 5),
                'leaseSeconds' => (int) ($merged['queue']['leaseSeconds'] ?? 120),
                'timeoutSeconds' => (int) ($merged['queue']['timeoutSeconds'] ?? 3600),
                'backoffBaseMs' => (int) ($merged['queue']['backoffBaseMs'] ?? 1000),
            ],
            'processing' => [
                'mode' => $mode,
                'spawn' => $spawn,
                'concurrency' => (int) ($merged['processing']['concurrency'] ?? 2),
                'tempDir' => (string) ($merged['processing']['tempDir'] ?? sys_get_temp_dir()),
                'tempMaxBytes' => (int) ($merged['processing']['tempMaxBytes'] ?? 2 * 1024 * 1024 * 1024),
                'shutdownGraceMs' => (int) ($merged['processing']['shutdownGraceMs'] ?? 15000),
                'ffmpegPath' => (string) ($merged['processing']['ffmpegPath'] ?? 'ffmpeg'),
                'ffprobePath' => (string) ($merged['processing']['ffprobePath'] ?? 'ffprobe'),
                'videoMaxDurationSeconds' => (int) ($merged['processing']['videoMaxDurationSeconds'] ?? 600),
                'videoMaxOutputHeight' => (int) ($merged['processing']['videoMaxOutputHeight'] ?? 1080),
                'imageMaxPixels' => (int) ($merged['processing']['imageMaxPixels'] ?? 40000000),
            ],
            'defaults' => [
                'visibility' => $visibility,
                'preserveOriginal' => (bool) ($merged['defaults']['preserveOriginal'] ?? true),
                'preset' => $presetName,
                'thumbnailWidth' => $thumb,
                'maxFileBytes' => $maxFile,
                'allowedMimeTypes' => array_values($merged['defaults']['allowedMimeTypes'] ?? Mime::DEFAULT_TYPES),
                'maxFilesPerBatch' => (int) ($merged['defaults']['maxFilesPerBatch'] ?? 10),
                'allowPublicFiles' => $allowPublic,
            ],
            'presets' => $presets,
            'gemini' => [
                'apiKey' => (string) ($gemini['apiKey'] ?? ''),
                'model' => (string) (($gemini['model'] ?? '') !== '' ? $gemini['model'] : 'gemini-3.5-flash-lite'),
                'embeddingModel' => (string) (($gemini['embeddingModel'] ?? '') !== '' ? $gemini['embeddingModel'] : 'gemini-embedding-2'),
                'embeddingDimensions' => (int) ($gemini['embeddingDimensions'] ?? 768),
                'semanticSearchMinScore' => (float) ($gemini['semanticSearchMinScore'] ?? 0.65),
                'semanticSearchMaxResults' => (int) ($gemini['semanticSearchMaxResults'] ?? 100),
                'describeAssets' => (bool) ($gemini['describeAssets'] ?? false),
                'videoHeight' => (int) ($gemini['videoHeight'] ?? 720),
                'retryDelayMs' => (int) ($gemini['retryDelayMs'] ?? 200),
            ],
            'upload' => [
                'chunkBytes' => $chunkBytes,
                'partConcurrency' => (int) ($merged['upload']['partConcurrency'] ?? 4),
                'fileConcurrency' => (int) ($merged['upload']['fileConcurrency'] ?? 3),
                'retryMaxAttempts' => (int) ($merged['upload']['retryMaxAttempts'] ?? 5),
                'sessionTtlSeconds' => (int) ($merged['upload']['sessionTtlSeconds'] ?? 86400),
            ],
            'retention' => [
                'enabled' => (bool) ($retention['enabled'] ?? false),
                'maxAgeDays' => $retention['maxAgeDays'] ?? null,
                'unusedAfterDays' => $retention['unusedAfterDays'] ?? null,
                'inactivityEvidence' => (string) ($retention['inactivityEvidence'] ?? 'application-touch'),
                'gracePeriodDays' => (int) ($retention['gracePeriodDays'] ?? 7),
                'keepOriginal' => (bool) ($retention['keepOriginal'] ?? true),
                'cleanupIntervalMinutes' => (int) ($retention['cleanupIntervalMinutes'] ?? 60),
            ],
            'delivery' => [
                'urlTtlSeconds' => (int) ($merged['delivery']['urlTtlSeconds'] ?? ($s3['signedUrlTtlSeconds'] ?? 900)),
                'accessLoggingEnabled' => (bool) ($merged['delivery']['accessLoggingEnabled'] ?? false),
                'urlCacheEnabled' => self::deliveryCacheEnabled($merged),
                'urlCacheTtlSeconds' => self::deliveryCacheTtl($merged),
            ],
            'diagnostics' => [
                'format' => 'structured',
                'aiEnabled' => (bool) ($merged['diagnostics']['aiEnabled'] ?? false),
                'aiMaxCostUsd' => (float) ($merged['diagnostics']['aiMaxCostUsd'] ?? 0),
                'aiRedact' => (bool) ($merged['diagnostics']['aiRedact'] ?? true),
            ],
            'cloud' => [],
            'webhooks' => [
                'allowLoopback' => (bool) ($merged['webhooks']['allowLoopback'] ?? $sdkEnv !== 'production'),
            ],
            'safety' => [
                'exif' => (string) ($merged['safety']['exif'] ?? 'gps'),
                'typeMaxBytes' => is_array($merged['safety']['typeMaxBytes'] ?? null) ? $merged['safety']['typeMaxBytes'] : [],
            ],
            'remote' => [
                'maxBytes' => (int) min(
                    $merged['remote']['maxBytes'] ?? $maxFile,
                    $maxFile,
                ),
                'connectTimeoutMs' => (int) ($merged['remote']['connectTimeoutMs'] ?? 10000),
                'timeoutMs' => (int) ($merged['remote']['timeoutMs'] ?? 120000),
                'maxRedirects' => (int) ($merged['remote']['maxRedirects'] ?? 3),
                'allowedPorts' => array_values($merged['remote']['allowedPorts'] ?? [80, 443]),
                'allowPrivate' => (bool) ($merged['remote']['allowPrivate'] ?? false),
                'allowHosts' => array_values($merged['remote']['allowHosts'] ?? []),
                'denyHosts' => array_values($merged['remote']['denyHosts'] ?? []),
            ],
        ];
        self::copyOptional($resolved, $merged, [
            ['publicBaseUrl'],
            ['storage', 's3', 'endpoint'],
            ['storage', 's3', 'accessKeyId'],
            ['storage', 's3', 'secretAccessKey'],
            ['storage', 's3', 'sessionToken'],
            ['metadata', 'url'],
            ['defaults', 'tenantQuotaBytes'],
            ['diagnostics', 'aiProvider'],
            ['diagnostics', 'aiModel'],
            ['cloud', 'apiKey'],
            ['cloud', 'endpoint'],
            ['cloud', 'projectId'],
            ['webhooks', 'url'],
            ['webhooks', 'secret'],
        ]);
        if ($signing !== []) {
            $resolved['signingSecret'] = $signing[0];
        }
        if (!empty($hostDb['url'])) {
            $resolved['metadata']['url'] = $hostDb['url'];
        }
        if (!empty($merged['safety']['scanner'])) {
            $resolved['safety']['scanner'] = $merged['safety']['scanner'];
        } elseif (($env['FILEVORA_MALWARE_SCAN'] ?? '') === 'clamav') {
            $resolved['safety']['scanner'] = [
                'driver' => 'clamav',
                'host' => $env['FILEVORA_CLAMAV_HOST'] ?? '127.0.0.1',
                'port' => (int) ($env['FILEVORA_CLAMAV_PORT'] ?? 3310),
            ];
        }
        if ($resolved['metadata']['mode'] !== 'stored') {
            if ($resolved['gemini']['apiKey'] !== '' || $resolved['gemini']['describeAssets']) {
                throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE', [
                    'message' => 'Descriptions are stored in the database so queries over assets stay fast. Lite mode keeps only asset cards and cannot store them. Set FILEVORA_DATABASE_URL to postgres:// or postgresql://, mysql:// or mariadb://, or sqlite://./filevora.sqlite, then run filevora migrate.',
                ]);
            }
        } elseif ($resolved['gemini']['describeAssets'] && $resolved['gemini']['apiKey'] === '') {
            throw \Filevora\fail('DESCRIPTION_NOT_CONFIGURED', [
                'message' => 'A description cannot be created without a Gemini API key. Set FILEVORA_GEMINI_API_KEY to a key from Google AI Studio. Descriptions stay off until that variable is set.',
            ]);
        }
        if ($resolved['diagnostics']['aiEnabled'] && $resolved['diagnostics']['aiMaxCostUsd'] <= 0) {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'AI diagnostics require diagnostics.aiMaxCostUsd above zero when enabled.',
            ]);
        }
        $schema = $resolved['metadata']['schema'];
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema)) {
            throw self::invalid('metadata.schema');
        }

        return $resolved;
    }

    /** @param array<string, string> $env */
    private static function optionsFromEnv(array $env): array
    {
        $opt = [];
        $set = static function (array &$bag, string $key, mixed $value): void {
            if ($value === null || $value === '') {
                return;
            }
            $bag[$key] = $value;
        };
        $bool = static function (array $env, string $key): ?bool {
            if (!isset($env[$key]) || $env[$key] === '') {
                return null;
            }
            $value = $env[$key];
            if ($value === 'true' || $value === '1') {
                return true;
            }
            if ($value === 'false' || $value === '0') {
                return false;
            }
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The Filevora configuration is invalid.', 'context' => ['issues' => [['path' => $key, 'code' => 'invalid_enum', 'message' => 'Invalid enum value']]]]);
        };
        $int = static function (array $env, string $key): ?int {
            if (!isset($env[$key]) || $env[$key] === '') {
                return null;
            }
            if (!preg_match('/^\d+$/', $env[$key])) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The Filevora configuration is invalid.', 'context' => ['issues' => [['path' => $key, 'code' => 'invalid', 'message' => 'Invalid']]]]);
            }

            return (int) $env[$key];
        };
        $set($opt, 'env', $env['FILES_ENV'] ?? null);
        $set($opt, 'provider', $env['FILES_PROVIDER'] ?? null);
        $set($opt, 'runtime', $env['FILES_RUNTIME'] ?? null);
        $ack = $bool($env, 'FILES_SINGLE_HOST_ACK');
        if ($ack !== null) {
            $opt['singleHostAcknowledged'] = $ack;
        }
        $strict = $bool($env, 'FILES_CONFIG_STRICT');
        if ($strict !== null) {
            $opt['strict'] = $strict;
        }
        $set($opt, 'publicBaseUrl', $env['FILES_PUBLIC_BASE_URL'] ?? null);
        $set($opt, 'signingSecret', $env['FILES_SIGNING_SECRET'] ?? null);
        $storage = [];
        $set($storage, 'driver', $env['FILES_STORAGE_DRIVER'] ?? null);
        $set($storage, 'root', $env['FILES_STORAGE_ROOT'] ?? null);
        $s3 = [];
        foreach ([
            'FILES_S3_ENDPOINT' => 'endpoint',
            'FILES_S3_REGION' => 'region',
            'FILES_S3_BUCKET' => 'bucket',
            'FILES_S3_ACCESS_KEY_ID' => 'accessKeyId',
            'FILES_S3_SECRET_ACCESS_KEY' => 'secretAccessKey',
            'FILES_S3_SESSION_TOKEN' => 'sessionToken',
        ] as $var => $field) {
            $set($s3, $field, $env[$var] ?? null);
        }
        $force = $bool($env, 'FILES_S3_FORCE_PATH_STYLE');
        if ($force !== null) {
            $s3['forcePathStyle'] = $force;
        }
        foreach ([
            'FILES_S3_MULTIPART_THRESHOLD_BYTES' => 'multipartThresholdBytes',
            'FILES_S3_PART_SIZE_BYTES' => 'partSizeBytes',
            'FILES_S3_SIGNED_URL_TTL_SECONDS' => 'signedUrlTtlSeconds',
            'FILES_S3_UPLOAD_GRANT_TTL_SECONDS' => 'uploadGrantTtlSeconds',
        ] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $s3[$field] = $n;
            }
        }
        if ($s3 !== []) {
            $storage['s3'] = $s3;
        }
        if ($storage !== []) {
            $opt['storage'] = $storage;
        }
        $meta = [];
        $set($meta, 'mode', $env['FILEVORA_METADATA_MODE'] ?? null);
        $db = $env['FILEVORA_DATABASE_URL'] ?? ($env['FILES_POSTGRES_URL'] ?? null);
        $set($meta, 'url', $db);
        $auto = $bool($env, 'FILEVORA_AUTO_MIGRATE');
        if ($auto !== null) {
            $meta['autoMigrate'] = $auto;
        }
        $set($meta, 'filename', $env['FILES_SQLITE_PATH'] ?? null);
        $set($meta, 'schema', $env['FILES_POSTGRES_SCHEMA'] ?? null);
        if ($meta !== []) {
            $opt['metadata'] = $meta;
        }
        $queue = [];
        $redis = $env['REDIS_URL'] ?? ($env['FILES_REDIS_URL'] ?? null);
        $set($queue, 'redisUrl', $redis);
        foreach ([
            'FILES_QUEUE_POLL_INTERVAL_MS' => 'pollIntervalMs',
            'FILES_JOB_MAX_ATTEMPTS' => 'maxAttempts',
            'FILES_JOB_LEASE_SECONDS' => 'leaseSeconds',
            'FILES_JOB_TIMEOUT_SECONDS' => 'timeoutSeconds',
            'FILES_JOB_BACKOFF_BASE_MS' => 'backoffBaseMs',
        ] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $queue[$field] = $n;
            }
        }
        if ($queue !== []) {
            $opt['queue'] = $queue;
        }
        $proc = [];
        $set($proc, 'mode', $env['FILES_PROCESSING_MODE'] ?? null);
        $spawn = $bool($env, 'FILES_WORKER_AUTOSPAWN');
        if ($spawn !== null) {
            $proc['spawn'] = $spawn ? 'on-demand' : 'never';
        }
        foreach ([
            'FILES_WORKER_CONCURRENCY' => 'concurrency',
            'FILES_WORKER_TEMP_MAX_BYTES' => 'tempMaxBytes',
            'FILES_WORKER_SHUTDOWN_GRACE_MS' => 'shutdownGraceMs',
            'FILES_VIDEO_MAX_DURATION_SECONDS' => 'videoMaxDurationSeconds',
            'FILES_VIDEO_MAX_OUTPUT_HEIGHT' => 'videoMaxOutputHeight',
            'FILES_IMAGE_MAX_PIXELS' => 'imageMaxPixels',
        ] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $proc[$field] = $n;
            }
        }
        $set($proc, 'tempDir', $env['FILES_WORKER_TEMP_DIR'] ?? null);
        $set($proc, 'ffmpegPath', $env['FILES_FFMPEG_PATH'] ?? null);
        $set($proc, 'ffprobePath', $env['FILES_FFPROBE_PATH'] ?? null);
        if ($proc !== []) {
            $opt['processing'] = $proc;
        }
        $defaults = [];
        $vis = $env['FILEVORA_DEFAULT_VISIBILITY'] ?? ($env['FILES_DEFAULT_VISIBILITY'] ?? null);
        $set($defaults, 'visibility', $vis);
        $keep = $bool($env, 'FILES_KEEP_ORIGINAL');
        if ($keep !== null) {
            $defaults['preserveOriginal'] = $keep;
        }
        $set($defaults, 'preset', $env['FILES_DEFAULT_PRESET'] ?? null);
        if (isset($env['FILES_THUMBNAIL_WIDTH']) && $env['FILES_THUMBNAIL_WIDTH'] !== '') {
            if (!in_array($env['FILES_THUMBNAIL_WIDTH'], ['320', '480'], true)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'FILES_THUMBNAIL_WIDTH and defaults.thumbnailWidth must be 320 or 480.']);
            }
            $defaults['thumbnailWidth'] = (int) $env['FILES_THUMBNAIL_WIDTH'];
        }
        $n = $int($env, 'FILES_MAX_FILE_BYTES');
        if ($n !== null) {
            $defaults['maxFileBytes'] = $n;
        }
        if (!empty($env['FILES_ALLOWED_MIME_TYPES'])) {
            $defaults['allowedMimeTypes'] = array_values(array_filter(array_map('trim', explode(',', $env['FILES_ALLOWED_MIME_TYPES']))));
        }
        foreach (['FILES_MAX_FILES_PER_BATCH' => 'maxFilesPerBatch', 'FILES_TENANT_QUOTA_BYTES' => 'tenantQuotaBytes'] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $defaults[$field] = $n;
            }
        }
        $pub = $bool($env, 'FILES_ALLOW_PUBLIC_FILES');
        if ($pub !== null) {
            $defaults['allowPublicFiles'] = $pub;
        }
        if ($defaults !== []) {
            $opt['defaults'] = $defaults;
        }
        if (!empty($env['FILEVORA_PRESETS'])) {
            try {
                $decoded = json_decode($env['FILEVORA_PRESETS'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'FILEVORA_PRESETS must be a JSON object of custom presets.']);
            }
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'FILEVORA_PRESETS must be a JSON object of custom presets.']);
            }
            $opt['presets'] = $decoded;
        }
        $upload = [];
        foreach (['FILES_UPLOAD_CHUNK_BYTES' => 'chunkBytes', 'FILES_UPLOAD_SESSION_TTL_SECONDS' => 'sessionTtlSeconds'] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $upload[$field] = $n;
            }
        }
        if ($upload !== []) {
            $opt['upload'] = $upload;
        }
        $ret = [];
        $en = $bool($env, 'FILES_RETENTION_ENABLED');
        if ($en !== null) {
            $ret['enabled'] = $en;
        }
        foreach (['FILES_RETENTION_MAX_AGE_DAYS' => 'maxAgeDays', 'FILES_UNUSED_RETENTION_DAYS' => 'unusedAfterDays', 'FILES_RETENTION_GRACE_DAYS' => 'gracePeriodDays', 'FILES_CLEANUP_INTERVAL_MINUTES' => 'cleanupIntervalMinutes'] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $ret[$field] = $n;
            }
        }
        $set($ret, 'inactivityEvidence', $env['FILES_INACTIVITY_EVIDENCE'] ?? null);
        if ($ret !== []) {
            $opt['retention'] = $ret;
        }
        $del = [];
        $n = $int($env, 'FILES_DELIVERY_URL_TTL_SECONDS');
        if ($n !== null) {
            $del['urlTtlSeconds'] = $n;
        }
        $log = $bool($env, 'FILES_ACCESS_LOGGING_ENABLED');
        if ($log !== null) {
            $del['accessLoggingEnabled'] = $log;
        }
        if (isset($env['FILEVORA_DELIVERY_URL_CACHE_ENABLED']) && $env['FILEVORA_DELIVERY_URL_CACHE_ENABLED'] !== '') {
            $flag = strtolower(trim($env['FILEVORA_DELIVERY_URL_CACHE_ENABLED']));
            $del['urlCacheEnabled'] = !in_array($flag, ['0', 'false', 'off', 'no'], true);
        }
        $cacheTtl = $int($env, 'FILEVORA_DELIVERY_URL_CACHE_TTL_SECONDS');
        if ($cacheTtl !== null) {
            $del['urlCacheTtlSeconds'] = $cacheTtl;
        }
        if ($del !== []) {
            $opt['delivery'] = $del;
        }
        $hooks = [];
        $loop = $bool($env, 'FILES_WEBHOOKS_ALLOW_LOOPBACK');
        if ($loop !== null) {
            $hooks['allowLoopback'] = $loop;
        }
        $set($hooks, 'url', $env['FILEVORA_WEBHOOK_URL'] ?? null);
        $set($hooks, 'secret', $env['FILEVORA_WEBHOOK_SECRET'] ?? null);
        if ($hooks !== []) {
            $opt['webhooks'] = $hooks;
        }
        $gem = [];
        $set($gem, 'apiKey', $env['FILEVORA_GEMINI_API_KEY'] ?? null);
        $desc = $bool($env, 'FILEVORA_DESCRIBE_ASSETS');
        if ($desc !== null) {
            $gem['describeAssets'] = $desc;
        }
        $set($gem, 'model', $env['FILEVORA_GEMINI_MODEL'] ?? null);
        $set($gem, 'embeddingModel', $env['FILEVORA_EMBEDDING_MODEL'] ?? null);
        foreach ([
            'FILEVORA_EMBEDDING_DIMENSIONS' => 'embeddingDimensions',
            'FILEVORA_SEMANTIC_SEARCH_MAX_RESULTS' => 'semanticSearchMaxResults',
            'FILEVORA_DESCRIBE_VIDEO_HEIGHT' => 'videoHeight',
        ] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $gem[$field] = $n;
            }
        }
        if (!empty($env['FILEVORA_SEMANTIC_SEARCH_MIN_SCORE']) && is_numeric($env['FILEVORA_SEMANTIC_SEARCH_MIN_SCORE'])) {
            $gem['semanticSearchMinScore'] = (float) $env['FILEVORA_SEMANTIC_SEARCH_MIN_SCORE'];
        }
        if ($gem !== []) {
            $opt['gemini'] = $gem;
        }
        $safety = [];
        $set($safety, 'exif', $env['FILEVORA_EXIF_STRIP'] ?? null);
        if (!empty($env['FILEVORA_TYPE_MAX_BYTES'])) {
            $limits = [];
            foreach (explode(',', $env['FILEVORA_TYPE_MAX_BYTES']) as $pair) {
                $bits = explode('=', trim($pair), 2);
                if (count($bits) === 2 && preg_match('/^\d+$/', trim($bits[1]))) {
                    $limits[strtolower(trim($bits[0]))] = (int) trim($bits[1]);
                }
            }
            $safety['typeMaxBytes'] = $limits;
        }
        if ($safety !== []) {
            $opt['safety'] = $safety;
        }
        $remote = [];
        foreach ([
            'FILEVORA_REMOTE_MAX_BYTES' => 'maxBytes',
            'FILEVORA_REMOTE_CONNECT_TIMEOUT_MS' => 'connectTimeoutMs',
            'FILEVORA_REMOTE_TIMEOUT_MS' => 'timeoutMs',
            'FILEVORA_REMOTE_MAX_REDIRECTS' => 'maxRedirects',
        ] as $var => $field) {
            $n = $int($env, $var);
            if ($n !== null) {
                $remote[$field] = $n;
            }
        }
        if (!empty($env['FILEVORA_REMOTE_ALLOWED_PORTS'])) {
            $ports = [];
            foreach (explode(',', $env['FILEVORA_REMOTE_ALLOWED_PORTS']) as $item) {
                $item = trim($item);
                if (preg_match('/^\d+$/', $item)) {
                    $ports[] = (int) $item;
                }
            }
            $remote['allowedPorts'] = $ports;
        }
        $priv = $bool($env, 'FILEVORA_REMOTE_ALLOW_PRIVATE');
        if ($priv !== null) {
            $remote['allowPrivate'] = $priv;
        }
        if (!empty($env['FILEVORA_REMOTE_HOST_ALLOW'])) {
            $remote['allowHosts'] = array_values(array_filter(array_map('trim', explode(',', $env['FILEVORA_REMOTE_HOST_ALLOW']))));
        }
        if (!empty($env['FILEVORA_REMOTE_HOST_DENY'])) {
            $remote['denyHosts'] = array_values(array_filter(array_map('trim', explode(',', $env['FILEVORA_REMOTE_HOST_DENY']))));
        }
        if ($remote !== []) {
            $opt['remote'] = $remote;
        }

        return $opt;
    }

    /** @return array{driver:string,url:string,filename:string} */
    public static function hostDatabase(string $value): array
    {
        $value = trim($value);
        $lower = strtolower($value);
        if (str_starts_with($lower, 'postgres://') || str_starts_with($lower, 'postgresql://')) {
            return ['driver' => 'postgres', 'url' => $value, 'filename' => ''];
        }
        if (str_starts_with($lower, 'mysql://') || str_starts_with($lower, 'mariadb://')) {
            $url = str_starts_with($lower, 'mariadb://') ? 'mysql://' . substr($value, strlen('mariadb://')) : $value;

            return ['driver' => 'mysql', 'url' => $url, 'filename' => ''];
        }
        if (str_starts_with($lower, 'sqlite://')) {
            return ['driver' => 'sqlite', 'url' => $value, 'filename' => substr($value, strlen('sqlite://'))];
        }
        if (str_starts_with($lower, 'file:')) {
            $filename = preg_replace('/^file:\/\//', '', $value) ?? $value;
            $filename = preg_replace('/^file:/', '', (string) $filename) ?? $filename;

            return ['driver' => 'sqlite', 'url' => $value, 'filename' => (string) $filename];
        }
        if (preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $value)) {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'Unsupported database URL. Stored mode supports PostgreSQL (postgres:// or postgresql://), MySQL/MariaDB (mysql:// or mariadb://), and SQLite (sqlite:// or a file path).',
            ]);
        }

        return ['driver' => 'sqlite', 'url' => $value, 'filename' => $value];
    }

    /** @param list<string>|null $list */
    private static function signingSecrets(?array $list, ?string $single, ?string $filevora, ?string $files): array
    {
        $split = static function (?string $value): array {
            if ($value === null || trim($value) === '') {
                return [];
            }

            return array_values(array_filter(array_map('trim', explode(',', $value)), static fn ($part) => $part !== ''));
        };
        if ($list !== null && $list !== []) {
            $chosen = array_map('strval', $list);
        } elseif ($split($filevora) !== []) {
            $chosen = $split($filevora);
        } elseif ($single !== null && $single !== '') {
            $chosen = [$single];
        } else {
            $chosen = $split($files);
        }
        foreach ($chosen as $secret) {
            if (strlen($secret) < 16) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Each FILEVORA_SIGNING_SECRET entry must be at least 16 characters.']);
            }
        }

        return $chosen;
    }

    /** @param array<string, mixed> $base @param array<string, mixed> $override */
    private static function merge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if ($value === null) {
                continue;
            }
            if (is_array($value) && isset($base[$key]) && is_array($base[$key]) && !array_is_list($value)) {
                $base[$key] = self::merge($base[$key], $value);
                continue;
            }
            $base[$key] = $value;
        }

        return $base;
    }

    /** @param array<string, mixed> $merged */
    private static function deliveryCacheEnabled(array $merged): bool
    {
        $value = $merged['delivery']['urlCacheEnabled'] ?? true;

        return (bool) $value;
    }

    /** @param array<string, mixed> $merged */
    private static function deliveryCacheTtl(array $merged): int
    {
        $parsed = (int) ($merged['delivery']['urlCacheTtlSeconds'] ?? 300);
        if ($parsed >= 30 && $parsed <= 86400) {
            return $parsed;
        }

        return 300;
    }

    /** @param array<string, mixed> $merged */
    private static function rejectUnknown(array $merged): void
    {
        $allowed = [
            'env', 'provider', 'runtime', 'singleHostAcknowledged', 'strict', 'publicBaseUrl',
            'signingSecret', 'signingSecrets', 'storage', 'metadata', 'queue', 'processing',
            'defaults', 'presets', 'upload', 'retention', 'delivery', 'diagnostics', 'cloud',
            'webhooks', 'gemini', 'safety', 'remote',
        ];
        foreach ($merged as $key => $_) {
            if (!in_array($key, $allowed, true)) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'The Filevora configuration is invalid.',
                    'context' => ['issues' => [['path' => (string) $key, 'code' => 'unrecognized_keys', 'message' => 'Unrecognized key(s) in object: \'' . $key . '\'']]],
                ]);
            }
        }
    }

    /** @param array<string, string> $env */
    private static function detectRuntime(array $env): string
    {
        $forced = $env['FILES_RUNTIME'] ?? '';
        if (in_array($forced, ['long-running', 'serverless', 'edge'], true)) {
            return $forced;
        }
        if (($env['NEXT_RUNTIME'] ?? '') === 'edge' || ($env['DENO_DEPLOYMENT_ID'] ?? '') !== '') {
            return 'edge';
        }
        $execution = (string) ($env['AWS_EXECUTION_ENV'] ?? '');
        if (
            ($env['AWS_LAMBDA_FUNCTION_NAME'] ?? '') !== ''
            || ($env['VERCEL'] ?? '') !== ''
            || ($env['FUNCTIONS_WORKER_RUNTIME'] ?? '') !== ''
            || str_contains($execution, 'AWS_Lambda')
        ) {
            return 'serverless';
        }

        return 'long-running';
    }

    private static function ephemeral(string $root): bool
    {
        $tmp = rtrim(sys_get_temp_dir(), '/');
        $path = $root;
        if (is_dir($root)) {
            $real = realpath($root);
            if ($real !== false) {
                $path = $real;
            }
        }
        $path = rtrim($path, '/');

        return $path === $tmp || $path === '/tmp' || str_starts_with($path . '/', $tmp . '/') || str_starts_with($path . '/', '/tmp/');
    }

    private static function bounds(string $path, int $value, int $min, int $max): void
    {
        if ($value < $min || $value > $max) {
            throw \Filevora\fail('INVALID_CONFIG', [
                'message' => 'The Filevora configuration is invalid.',
                'context' => ['issues' => [['path' => $path, 'code' => 'too_small', 'message' => 'Number must be greater than or equal to ' . $min]]],
            ]);
        }
    }

    private static function invalid(string $path): \Filevora\Errors\FileSdkError
    {
        return \Filevora\fail('INVALID_CONFIG', [
            'message' => 'The Filevora configuration is invalid.',
            'context' => ['issues' => [['path' => $path, 'code' => 'invalid_enum', 'message' => 'Invalid enum value']]],
        ]);
    }

    /** @param list<list<string>> $paths */
    private static function copyOptional(array &$resolved, array $merged, array $paths): void
    {
        foreach ($paths as $path) {
            $cursor = $merged;
            $ok = true;
            foreach ($path as $part) {
                if (!is_array($cursor) || !array_key_exists($part, $cursor) || $cursor[$part] === null || $cursor[$part] === '') {
                    $ok = false;
                    break;
                }
                $cursor = $cursor[$part];
            }
            if (!$ok) {
                continue;
            }
            $target = &$resolved;
            $last = array_pop($path);
            foreach ($path as $part) {
                if (!isset($target[$part]) || !is_array($target[$part])) {
                    $target[$part] = [];
                }
                $target = &$target[$part];
            }
            $target[$last] = $cursor;
            unset($target);
        }
    }
}
