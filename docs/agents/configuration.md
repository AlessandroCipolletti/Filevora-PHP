# Configuration

`Config::resolve($options, $env)` builds one array. Precedence: explicit options, then `$env`, then defaults. Objects deep-merge. Arrays replace. `null` does not override a default.

`createFiles($options)` reads the process environment. `createFiles($options, $envArray)` uses only `$envArray`. Tests must pass the second argument. This package does not load `.env` files.

`php bin/filevora config validate --json` prints the resolved config after `redactConfig`. Do not print the unredacted array.

## Defaults agents hit most often

| Field | Default |
| --- | --- |
| `env` | `development`, unless `FILES_ENV` or `NODE_ENV` is `production` or `test` |
| `provider` | `embedded` |
| `storage.driver` | `s3` (any other driver is `INVALID_CONFIG`) |
| `storage.root` | `./.files/objects` (worker lease and temp files; object bytes are in S3) |
| `metadata.mode` | `stored`. A database URL or SQLite filename is required |
| `upload.chunkBytes` | `8388608` (min 65536) |
| `defaults.maxFileBytes` | 100 MiB |
| `defaults.preset` | `web-optimized` |
| `defaults.thumbnailWidth` | `480` (only `320` or `480`) |
| `defaults.visibility` | `private` |
| `defaults.allowPublicFiles` | `false` |
| `processing.mode` | `worker` |
| `processing.spawn` | `on-demand` when worker mode, else `never` |
| `processing.concurrency` | `2` |
| `delivery.urlTtlSeconds` | `900` (allowed 30–86400) |
| `delivery.urlCacheEnabled` | `true`. `FILEVORA_DELIVERY_URL_CACHE_ENABLED` of `0`, `false`, `off`, or `no` turns it off |
| `delivery.urlCacheTtlSeconds` | `300` (allowed 30–86400; any other value becomes 300) |
| `gemini.model` | `gemini-3.5-flash-lite` |
| `gemini.embeddingModel` | `gemini-embedding-2` |
| `gemini.embeddingDimensions` | `768` |
| `gemini.semanticSearchMinScore` | `0.65` |
| `gemini.semanticSearchMaxResults` | `100` |
| `gemini.describeAssets` | `false` |
| `retention.enabled` | `false` |
| `retention.gracePeriodDays` | `7` |
| `webhooks.allowLoopback` | `true` unless `env` is `production` |

## Environment names

The resolver accepts both `FILES_*` and the `FILEVORA_*` names below. Common ones:

- `FILES_ENV`, `FILES_PROVIDER`, `FILES_STORAGE_DRIVER`, `FILES_STORAGE_ROOT`
- `FILES_S3_ENDPOINT`, `FILES_S3_REGION`, `FILES_S3_BUCKET`, `FILES_S3_ACCESS_KEY_ID`, `FILES_S3_SECRET_ACCESS_KEY`, `FILES_S3_SESSION_TOKEN`, `FILES_S3_FORCE_PATH_STYLE`
- `FILEVORA_DATABASE_URL`, `FILES_POSTGRES_URL`, `FILES_SQLITE_PATH`, `FILES_POSTGRES_SCHEMA`, `FILEVORA_AUTO_MIGRATE` (`FILEVORA_METADATA_MODE` is not read)
- `REDIS_URL`, `FILES_REDIS_URL`
- `FILEVORA_DELIVERY_URL_CACHE_ENABLED`, `FILEVORA_DELIVERY_URL_CACHE_TTL_SECONDS`
- `FILES_PROCESSING_MODE`, `FILES_WORKER_AUTOSPAWN`, `FILES_FFMPEG_PATH`, `FILES_FFPROBE_PATH`
- `FILES_DEFAULT_PRESET`, `FILES_THUMBNAIL_WIDTH`, `FILES_MAX_FILE_BYTES`, `FILES_ALLOWED_MIME_TYPES`, `FILES_ALLOW_PUBLIC_FILES`, `FILEVORA_DEFAULT_VISIBILITY`
- `FILEVORA_SIGNING_SECRET` or `FILES_SIGNING_SECRET` (one secret, or comma-separated; each at least 16 characters; index 0 signs, all verify)
- `FILEVORA_PRESETS` (JSON object of custom presets)
- `FILEVORA_WEBHOOK_URL`, `FILEVORA_WEBHOOK_SECRET`
- `FILEVORA_GEMINI_API_KEY`, `FILEVORA_GEMINI_MODEL`, `FILEVORA_EMBEDDING_MODEL`, `FILEVORA_EMBEDDING_DIMENSIONS`, `FILEVORA_DESCRIBE_ASSETS`, `FILEVORA_SEMANTIC_SEARCH_MIN_SCORE`, `FILEVORA_SEMANTIC_SEARCH_MAX_RESULTS`
- `FILEVORA_EXIF_STRIP` is stored on the config. Nothing reads it to strip metadata. See [gaps.md](gaps.md)
- `FILEVORA_MALWARE_SCAN=clamav`, `FILEVORA_CLAMAV_HOST`, `FILEVORA_CLAMAV_PORT`
- `FILES_RETENTION_ENABLED`, `FILES_RETENTION_MAX_AGE_DAYS`, `FILES_UNUSED_RETENTION_DAYS`, `FILES_RETENTION_GRACE_DAYS`
- `FILES_SINGLE_HOST_ACK`, `FILES_PUBLIC_BASE_URL`

## Cross-checks

- `processing.mode = sync` throws `INVALID_CONFIG` unless `env` is `test`.
- A missing database URL, Redis URL, or S3 bucket throws `INVALID_CONFIG`.
- Production SQLite requires `singleHostAcknowledged` or `FILES_SINGLE_HOST_ACK=true`. Object storage is S3.
- S3 in production requires chunk size `>= 5 MiB`.
- Retention enabled with neither `maxAgeDays` nor `unusedAfterDays` throws `RETENTION_POLICY_UNSAFE`.
- `describeAssets` without an API key throws `DESCRIPTION_NOT_CONFIGURED`. Gemini stays off until `FILEVORA_GEMINI_API_KEY` is set.
- Public default visibility without `allowPublicFiles` throws `INVALID_CONFIG`.
- `provider` `managed` or `hybrid`, managed storage, and cloud processing throw `FEATURE_NOT_AVAILABLE`.

Signing secret order: non-empty `signingSecrets`, else comma-split `FILEVORA_SIGNING_SECRET`, else one `signingSecret` option or the whole `FILES_SIGNING_SECRET`, else comma-split `FILES_SIGNING_SECRET`. When none are set and `env` is not `production`, delivery uses `filevora-test-signing-secret` at sign time. The resolved `signingSecrets` array can still be empty, and doctor then warns `DOCTOR_SIGNING_SECRET`.
