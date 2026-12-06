# Filevora for PHP

Agents: start at [llms.txt](llms.txt) or [AGENTS.md](AGENTS.md). To add Filevora to another app, read [docs/agents/host-integration.md](docs/agents/host-integration.md). The task index is [docs/agents/README.md](docs/agents/README.md). Feature status is in [docs/agents/capabilities.json](docs/agents/capabilities.json). Limits that are easy to over-claim are in [docs/agents/gaps.md](docs/agents/gaps.md).

Filevora is a headless PHP SDK for the file lifecycle: resumable upload, private storage, background derivatives, and short-lived delivery. It runs inside your application. There is no Filevora account, API key, or hosted control plane.

Your application keeps users, permissions, and business records. Filevora keeps bytes, versions, and processing jobs.

Requires PHP 8.2 or newer and Composer. Image derivatives use Imagick when it is installed, and GD with WebP otherwise. Video, audio, PDF page images, and Office conversion use `ffmpeg`, `ffprobe`, `pdftoppm`, and `soffice` when those binaries are on the host. Filevora does not download them.

## Install

```bash
composer require filevora/filevora
```

From this repository:

```bash
composer install
composer check          # php-cs-fixer, PHPStan, PHPUnit
php bin/filevora --help
```

## Quick start

Database, Redis, and S3 are required. MinIO is a local S3. `storage.root` is only a local directory for the worker lease.

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;
use Psr\Http\Message\ServerRequestInterface;

$files = createFiles([
    'metadata' => ['url' => getenv('FILEVORA_DATABASE_URL') ?: 'sqlite://./.files/filevora.sqlite'],
    'queue' => ['redisUrl' => getenv('REDIS_URL') ?: 'redis://127.0.0.1:6379'],
    'storage' => [
        'driver' => 's3',
        'root' => './.files/objects',
        's3' => [
            'endpoint' => getenv('FILES_S3_ENDPOINT') ?: 'http://127.0.0.1:9000',
            'region' => 'us-east-1',
            'bucket' => getenv('FILES_S3_BUCKET') ?: 'filevora',
            'accessKeyId' => getenv('FILES_S3_ACCESS_KEY_ID') ?: 'filevora',
            'secretAccessKey' => getenv('FILES_S3_SECRET_ACCESS_KEY') ?: 'filevora-secret',
            'forcePathStyle' => true,
        ],
    ],
]);

$handler = createFilesHandler([
    'files' => $files,
    'basePath' => '/api/files',
    'health' => true,
    'authenticate' => static function (ServerRequestInterface $request): ?array {
        $id = $request->getHeaderLine('x-user');
        $tenantId = $request->getHeaderLine('x-tenant');
        if ($id === '' || $tenantId === '') {
            return null;
        }

        return ['id' => $id, 'tenantId' => $tenantId];
    },
    'authorize' => static fn (array $args): bool => true,
    'policy' => static fn (ServerRequestInterface $request): array => [],
]);

$handler->serveGlobals();   // plain PHP; any PSR-7 host can call $handler->handle($request) instead
```

`createFiles` validates configuration and does not start a worker. A missing database, Redis URL, or bucket throws `INVALID_CONFIG`. The host authenticates the caller. `ownerId` and `tenantId` in a request body are ignored.

Upload from PHP with the same HTTP API the browser client uses:

```php
use function Filevora\Client\createUploadClient;

$client = createUploadClient([
    'endpoint' => 'https://app.example/api/files',
    'headers' => ['x-user' => 'user-1', 'x-tenant' => 'acme'],
]);
$uploaded = $client->upload('photo.png', 'image/png', file_get_contents('photo.png'));
```

Or call the service in process:

```php
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
$session = $files->createUploadSession([
    'filename' => 'photo.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($bytes),
    'preset' => 'thumbnail',
], $ctx);
$files->writePart($session['id'], 1, $bytes, $ctx);
$file = $files->completeUpload($session['id'], [], $ctx);
```

`completeUpload` means the original is stored. Encoding runs in the worker unless `processing.mode` is `sync` (test only).

## Worker

Jobs are stored in Redis. Any number of machines can share `REDIS_URL`. The worker uses Filevora Redis list keys (`filevora:queue:wait` and `filevora:job:{id}`), not a BullMQ key layout, even though `config.queue.driver` is the string `bullmq`.

```bash
REDIS_URL=redis://127.0.0.1:6379 php bin/filevora worker
php bin/filevora worker --once          # drain the queue and exit
```

The long-running form loops until it is killed. Do not start it from an agent unless the user asked.

## Required services

| Piece | Required |
| --- | --- |
| Metadata | `FILEVORA_DATABASE_URL`: `postgres://`, `postgresql://`, `mysql://`, `mariadb://`, `sqlite://`, or a SQLite file path |
| Queue | `REDIS_URL`. Jobs are Filevora Redis lists. Asset ids are not stored in Redis |
| Objects | S3. `FILES_S3_BUCKET`, plus region, endpoint, and keys. Use MinIO locally |
| Worker | `php bin/filevora worker` in a separate process |

`mariadb://` is opened with the MySQL driver. Auto-migrate is on unless `FILEVORA_AUTO_MIGRATE` turns it off. `php bin/filevora migrate` creates `filevora_assets`, `filevora_asset_versions`, `filevora_asset_tags`, `filevora_asset_favorites`, and `filevora_asset_embeddings`. Object keys are `{tenantHash}/{assetId}_{version}.{ext}`. PostgreSQL uses `FILES_POSTGRES_SCHEMA` (default `filevora`). Production SQLite needs `singleHostAcknowledged` or `FILES_SINGLE_HOST_ACK=true`.

## Streaming

Bodies are PSR-7 streams. Uploaded parts stream to storage without a full in-memory copy. Downloads and ranges stream from storage. `openRange` returns exactly the requested bytes. With S3, `openRead` and `openRange` download the object to a temporary file first, so they are not true network streams. See [docs/agents/gaps.md](docs/agents/gaps.md).

## What this package implements

- Resumable chunked upload, abort, checksums, and idempotency keys.
- S3-compatible storage with presigned single and multipart upload (AWS Signature V4).
- Presets: `web-optimized`, `thumbnail`, `avatar`, `og-image`, `hero`, `social-square`, `video-480p`, `video-720p`, `video-1080p`, `video-preview`, `poster`, `thumbnails`, `sprites`, `pdf-pages`, `pdf-text`, `pdf-cover`, `audio-mp3`, `audio-aac`, `audio-loudnorm`, `audio-waveform`, `audio-describe`, `office-pdf`.
- Transforms, PDF merge and split (needs `qpdf` or Ghostscript), CSV and XLSX normalize.
- HMAC `/content` URLs, public `/public` URLs, revoke by rotating the asset salt.
- Webhooks for `upload.completed`, `processing.completed`, `processing.failed`, `transform.completed`, `description.completed`, and `description.failed`. `Filevora\verifyWebhookSignature()` checks received ones against the raw body.
- `Filevora\explainError()` returns the redacted error body and can add an AI `suggestion` through an optional `Explainer`. The error code never changes.
- Retention sweep, remote URL import with private-address checks, optional ClamAV, and JPEG/PNG EXIF strip (`FILEVORA_EXIF_STRIP`, default `gps`).
- Gemini descriptions and semantic search when `FILEVORA_GEMINI_API_KEY` is set. Live Gemini calls stay `implemented` in the capability manifest; list filters, search cursor, and description automation are covered by tests.
- `doctor`, `migrate`, `cleanup`, `init`, `worker`, `manifest`, and a small MCP stdio command.

`provider: "managed"` throws `FEATURE_NOT_AVAILABLE`.

This package mounts through PSR-7 / PSR-15. There is no Laravel or Symfony bridge and no React or frontend adapter. See [docs/agents/frameworks.md](docs/agents/frameworks.md).

Configuration uses `FILES_*` and `FILEVORA_*` environment variables. `php bin/filevora config validate --json` prints the resolved config with secrets removed.

## Library methods

Instance methods take a context array as the last argument:

```php
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
```

`ctx['policy']` may set `maxFileBytes`, `allowedMimeTypes`, and `ownerId` for `createUploadSession` only.

Failures throw `Filevora\Errors\FileSdkError`. `Filevora\isFileSdkError($error)` narrows it. `$error->code` is stable. The JSON body is flat: `code`, `message`, `category`, `retryable`, `requestId`.

| Method | Role |
| --- | --- |
| `createUploadSession`, `writePart`, `completeUpload`, `abortUpload`, `getUploadSession`, `partUploadUrls` | Resumable upload |
| `createDirectUpload`, `completeDirectUpload` | S3 presigned upload |
| `createFromUrl` | Import an http(s) URL |
| `get`, `getMany`, `list`, `listAssetIds`, `delete` | Read and list |
| `semanticSearch`, `describeAsset` | Gemini search and descriptions (need `FILEVORA_GEMINI_API_KEY`) |
| `transform`, `mergePdfs`, `splitPdf`, `normalize`, `process` | Derivatives |
| `getDeliveryUrls`, `signUrl`, `openOriginal`, `openPublic`, `setVisibility`, `revokeUrls` | Delivery |
| `processingSnapshot`, `watchProgress`, `getJob`, `cancelJob` | Progress |
| `retentionSweep`, `touch`, `doctor`, `migrate`, `listPresets`, `close` | Operations |

## HTTP API

Paths are relative to `basePath`. `GET /health` is served only when `health` is true and does not require a principal. `GET /content/:token` and `GET /public/:assetId/:version` do not require a principal.

| Method | Path | Library method |
| --- | --- | --- |
| `POST` | `/sessions` | `createUploadSession` |
| `GET` | `/sessions/:sessionId` | `getUploadSession` |
| `PUT` | `/sessions/:sessionId/parts/:partNumber` | `writePart` |
| `POST` | `/sessions/:sessionId/complete` | `completeUpload` |
| `POST` | `/sessions/:sessionId/abort` | `abortUpload` |
| `GET` | `/assets` | `listAssetIds` |
| `POST` | `/retention/cleanup` | `retentionSweep` |
| `POST` | `/assets/from-url` | `createFromUrl` |
| `POST` | `/files/batch` | `getMany` |
| `GET` | `/files` | `list` |
| `POST` | `/files/semantic-search` | `semanticSearch` |
| `GET` | `/files/:fileId` | `get` |
| `DELETE` | `/files/:fileId` | `delete` |
| `GET` | `/files/:fileId/versions` | `getDeliveryUrls` |
| `POST` | `/uploads/direct` | `createDirectUpload` |
| `POST` | `/uploads/direct/:sessionId/complete` | `completeDirectUpload` |
| `POST` | `/pdf/merge` | `mergePdfs` |
| `POST` | `/files/:fileId/split` | `splitPdf` |
| `POST` | `/files/:fileId/describe` | `describeAsset` |
| `POST` | `/files/:fileId/transform` | `transform` |
| `GET` | `/files/:fileId/progress` | `processingSnapshot` |
| `POST` | `/files/:fileId/delivery` | `getDeliveryUrls` |
| `GET` | `/content/:token` | `openOriginal` |
| `GET` | `/public/:assetId/:version` | `openPublic` |
| `PUT` | `/files/:fileId/visibility` | `setVisibility` |
| `POST` | `/files/:fileId/revoke-urls` | `revokeUrls` |

`POST /sessions/:id/complete` returns `{ "file": { ... } }`. Abort and delete return `{ "aborted": true }` and `{ "deleted": true }`.

`GET /files/:fileId/progress` streams Server-Sent Events (`text/event-stream; charset=utf-8`, `x-accel-buffering: no`) until processing reaches `completed` or `failed`, reporting live `percentage` and `etaMs` during FFmpeg encoding (`-progress pipe:1`), chunked uploads, and remote imports. Pass `Accept: application/json` (or `?format=json`) when the frontend prefers polling single JSON snapshots instead of holding an open SSE connection.

## CLI

```bash
php bin/filevora --help
php bin/filevora doctor --json
php bin/filevora config validate --json
php bin/filevora migrate
php bin/filevora cleanup --dry-run --tenant acme --json
php bin/filevora init --framework plain --database-url 'sqlite://./.files/filevora.sqlite'
php bin/filevora init --profile local-s3
php bin/filevora worker [--once] [--max-jobs=N] [--max-idle-ms=M] [--config=path]
```

`init` writes `filevora.php` and `filevora.env.example`. It does not overwrite them without `--force`. `--profile local-s3` writes a MinIO Compose file and does not start Docker.

## Tests

```bash
composer docker:test    # full profile in Docker: stored Postgres, Redis queue, MySQL, ffmpeg. Nothing to install on the host
composer docker:check   # cs + stan + tests inside the same stack
composer docker:down    # remove containers and volumes
composer test           # host: SQLite, Redis, and the S3 emulator. Needs redis-server or REDIS_URL
```

The suite is PHPUnit (`tests/Unit`, `tests/Feature`). In Docker every test runs against PostgreSQL with the Redis queue and the S3 emulator. On the host, metadata is a SQLite file, the queue is Redis, and objects go to the same emulator. See [docs/agents/testing.md](docs/agents/testing.md).

## Releasing

Maintainers publish with `composer release -- patch|minor|major|<version>` (rehearse with `composer release:dry`). A release is a `vX.Y.Z` git tag; Packagist picks it up from the GitHub webhook. See [docs/releasing.md](docs/releasing.md).

## Behaviour that is easy to over-claim

The full list is [docs/agents/gaps.md](docs/agents/gaps.md). The short version:

- The queue is Redis lists plus JSON job documents (plus `filevora:progress:{fileId}` hashes for live progress and runner PIDs). `config.queue.driver` is the string `bullmq`, but the worker does not use a BullMQ key layout.
- `processing.mode = sync` runs only when `env` is `test`. Production uploads run in a separate background worker (`php bin/filevora worker`). `ensureWorker()` can still spawn that process when `processing.spawn` is `auto` or `on-demand`. The lease files live under `storage.root`.
- URL import in worker mode returns the asset while the download is queued. In sync mode the download finishes before the method returns.
- List filters for mime, dates, duration, dimensions, text, and tags apply. Description search needs a Gemini key. See [docs/agents/list.md](docs/agents/list.md).
- `shutdownGraceMs` is not enforced on worker stop, though `cancelJob` sends `SIGTERM` to any active FFmpeg runner PID recorded for the file.
- `Filevora\Client\UploadClient` uploads from PHP and supports `list`, `semanticSearch`, `progress($fileId)`, and `watchProgress($fileId, $onEvent)`.
- Doctor checks PHP `>= 8.2` among other host dependencies.

License: MIT.
