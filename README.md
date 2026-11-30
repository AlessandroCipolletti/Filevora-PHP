# Filevora for PHP

Agents: read [AGENTS.md](AGENTS.md) first, then [docs/agents/README.md](docs/agents/README.md). Do not treat the TypeScript repository as the contract for this package. Feature status is in [docs/agents/capabilities.json](docs/agents/capabilities.json). Limits that are easy to over-claim are in [docs/agents/gaps.md](docs/agents/gaps.md).

Filevora is a headless SDK for the file lifecycle: resumable upload, private storage, background derivatives, and short-lived delivery. This package is the PHP port of the TypeScript SDK. It runs inside your application. There is no Filevora account, API key, or hosted control plane.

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

Lite mode keeps a JSON card next to each object. No database is opened.

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;
use Psr\Http\Message\ServerRequestInterface;

$files = createFiles([
    'storage' => ['driver' => 'filesystem', 'root' => './.files/objects'],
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

`createFiles` validates configuration and does not start a worker. The host authenticates the caller. `ownerId` and `tenantId` in a request body are ignored.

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

With `REDIS_URL` or `FILES_REDIS_URL`, jobs are stored in Redis and any number of machines can share the queue. Without Redis, jobs are JSON files under the storage root. This PHP worker does not read BullMQ's Redis layout from the Node package.

```bash
REDIS_URL=redis://127.0.0.1:6379 php bin/filevora worker
php bin/filevora worker --once          # drain the queue and exit
```

The long-running form loops until it is killed. Do not start it from an agent unless the user asked.

## Lite and stored

| | Lite | Stored |
| --- | --- | --- |
| When | No database URL | `postgres://`, `postgresql://`, `mysql://`, `mariadb://`, `sqlite://`, or a SQLite path |
| Metadata | JSON cards under `.filevora/` | `filevora_assets` and `filevora_asset_versions`, plus tag and embedding tables |
| `GET /assets` | `FEATURE_REQUIRES_STORED_MODE` | Id list |
| Object key | `{tenantHash}/{assetId}_{version}.{ext}` | Same |

`mariadb://` is opened with the MySQL driver. Auto-migrate is on unless `FILEVORA_AUTO_MIGRATE` turns it off.

Stored mode:

```php
$files = createFiles([
    'metadata' => ['url' => 'sqlite://./.files/filevora.sqlite'],
]);
$files->migrate();
```

PostgreSQL uses `FILES_POSTGRES_SCHEMA` (default `filevora`).

## Streaming

Bodies are PSR-7 streams. Uploaded parts stream to storage without a full in-memory copy. Downloads and ranges stream from storage. `openRange` returns exactly the requested bytes. With S3, `openRead` and `openRange` download the object to a temporary file first, so they are not true network streams. See [docs/agents/gaps.md](docs/agents/gaps.md).

## What this package implements

The HTTP routes, error codes, presets, and library methods follow the TypeScript SDK.

- Resumable chunked upload, abort, checksums, and idempotency keys.
- Filesystem storage and S3-compatible storage with presigned single and multipart upload (AWS Signature V4).
- Presets: `web-optimized`, `thumbnail`, `avatar`, `og-image`, `hero`, `social-square`, `video-480p`, `video-720p`, `video-1080p`, `video-preview`, `poster`, `thumbnails`, `sprites`, `pdf-pages`, `pdf-text`, `pdf-cover`, `audio-mp3`, `audio-aac`, `audio-loudnorm`, `audio-waveform`, `audio-describe`, `office-pdf`.
- Transforms, PDF merge and split (needs `qpdf` or Ghostscript), CSV and XLSX normalize.
- HMAC `/content` URLs, public `/public` URLs, revoke by rotating the asset salt.
- Webhooks for `upload.completed`, `processing.completed`, `processing.failed`, `transform.completed`, `description.completed`, and `description.failed`. `Filevora\verifyWebhookSignature()` checks received ones against the raw body.
- `Filevora\explainError()` returns the redacted error body and can add an AI `suggestion` through an optional `Explainer`. The error code never changes.
- Retention sweep, remote URL import with private-address checks, optional ClamAV.
- Gemini descriptions and semantic search in stored mode when `FILEVORA_GEMINI_API_KEY` is set. These are not covered by the test suite.
- `doctor`, `migrate`, `cleanup`, `init`, `worker`, `manifest`, and a small MCP stdio command.

`provider: "managed"` throws `FEATURE_NOT_AVAILABLE`.

React, Next.js, Express, Fastify, and Hono adapters are not part of this package. Mount `createFilesHandler` from any PSR-7 host. Filevora does not install a Laravel or Symfony bridge. See [docs/agents/frameworks.md](docs/agents/frameworks.md).

Environment variable names match the TypeScript SDK (`FILES_*` and `FILEVORA_*`). `php bin/filevora config validate --json` prints the resolved config with secrets removed.

## Library methods

Instance methods take a context array as the last argument:

```php
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
```

`ctx['policy']` may set `maxFileBytes`, `allowedMimeTypes`, and `ownerId` for `createUploadSession` only.

Failures throw `Filevora\Errors\FileSdkError`. `Filevora\isFileSdkError($error)` narrows it. `$error->code` is stable. The JSON body matches the TypeScript error catalog.

| Method | Role |
| --- | --- |
| `createUploadSession`, `writePart`, `completeUpload`, `abortUpload`, `getUploadSession`, `partUploadUrls` | Resumable upload |
| `createDirectUpload`, `completeDirectUpload` | S3 presigned upload |
| `createFromUrl` | Import an http(s) URL |
| `get`, `getMany`, `list`, `listAssetIds`, `delete` | Read and list |
| `semanticSearch`, `describeAsset` | Gemini search and descriptions (stored mode) |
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
php bin/filevora init --framework plain --mode lite
php bin/filevora init --profile local-s3
php bin/filevora worker [--once] [--max-jobs=N] [--max-idle-ms=M] [--config=path]
```

`init` writes `filevora.php` and `filevora.env.example`. It does not overwrite them without `--force`. `--profile local-s3` writes a MinIO Compose file and does not start Docker.

## Tests

```bash
composer docker:test    # full profile in Docker: stored Postgres, Redis queue, MySQL, ffmpeg. Nothing to install on the host
composer docker:check   # cs + stan + tests inside the same stack
composer docker:down    # remove containers and volumes
composer test           # lite fallback on the host: only PHP needed, DB/Redis tests skip
```

The suite is PHPUnit (`tests/Unit`, `tests/Feature`). In Docker every test runs against PostgreSQL in stored mode with the Redis queue. On the host it uses a temporary directory, lite mode, and synchronous processing. See [docs/agents/testing.md](docs/agents/testing.md).

## Releasing

Maintainers publish with `composer release -- patch|minor|major|<version>` (rehearse with `composer release:dry`). PHP packages go to Packagist, not npm: a release is a `vX.Y.Z` git tag. See [docs/releasing.md](docs/releasing.md).

## Differences from the TypeScript package

The agent contract for those differences is [docs/agents/gaps.md](docs/agents/gaps.md). The short version:

- The queue is Redis lists plus JSON job documents (plus `filevora:progress:{fileId}` hashes for live progress/PIDs), or a filesystem queue when Redis is unset. It is not the BullMQ key layout. `config.queue.driver` still says `bullmq`.
- `processing.mode = sync` runs only when `env` is `test`. Production uploads run in a separate background worker (`php bin/filevora worker`, or auto-spawned when `processing.spawn` is `auto`/`on-demand` on filesystem storage).
- URL import in worker mode returns the asset while the download is queued. In sync mode the download finishes before the method returns.
- List filters for `mime`, dates, and text and tags apply. Tag, text, and description filters need stored mode and a Gemini key, and no test covers them. See [docs/agents/list.md](docs/agents/list.md).
- `shutdownGraceMs` is not enforced on worker stop, though `cancelJob` sends `SIGTERM` to any active FFmpeg runner PID recorded for the file.
- There is no React package. `Filevora\Client\UploadClient` uploads from PHP and supports `progress($fileId)` and `watchProgress($fileId, $onEvent)`.
- The doctor runtime check is PHP `>= 8.2` (`php`), in place of the Node version check.
- `FILEVORA_EXIF_STRIP` is accepted and not applied.

License: MIT.
