# Filevora for PHP

Agents: read [AGENTS.md](AGENTS.md) first, then [docs/agents/README.md](docs/agents/README.md). Do not treat the TypeScript repository as the contract for this package. Feature status is in [docs/agents/capabilities.json](docs/agents/capabilities.json). Limits that are easy to over-claim are in [docs/agents/gaps.md](docs/agents/gaps.md).

Filevora is a headless SDK for the file lifecycle: resumable upload, private storage, background derivatives, and short-lived delivery. This package is the PHP port of the TypeScript SDK. It runs inside your application. There is no Filevora account, API key, or hosted control plane.

Your application keeps users, permissions, and business records. Filevora keeps bytes, versions, and processing jobs.

Requires PHP 8.2 or newer. Image derivatives use Imagick when it is installed, and GD with WebP otherwise. Video, audio, PDF page images, and Office conversion use `ffmpeg`, `ffprobe`, `pdftoppm`, and `soffice` when those binaries are on the host. Filevora does not download them.

## Install

```bash
composer require filevora/filevora
```

From this repository:

```bash
composer install
php bin/filevora --help
php tests/run.php
```

## Quick start

Lite mode keeps a JSON card next to each object. No database is opened.

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;

$files = createFiles([
    'storage' => ['driver' => 'filesystem', 'root' => './.files/objects'],
]);

$handler = createFilesHandler([
    'files' => $files,
    'basePath' => '/api/files',
    'health' => true,
    'authenticate' => static function ($request) {
        $id = $request->header('x-user');
        $tenantId = $request->header('x-tenant');
        if (!$id || !$tenantId) {
            return null;
        }

        return ['id' => $id, 'tenantId' => $tenantId];
    },
    'authorize' => static fn () => true,
    'policy' => static fn () => [],
]);

$handler->serve(\Filevora\Http\Request::fromGlobals());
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

With `REDIS_URL` or `FILES_REDIS_URL`, jobs are stored in Redis and any number of machines can share the queue. Without Redis, jobs are JSON files under the storage root and `filevora worker` drains that directory. This PHP worker does not read BullMQ's Redis layout from the Node package.

```bash
REDIS_URL=redis://127.0.0.1:6379 php bin/filevora worker
```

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

## What this package implements

The HTTP routes, error codes, presets, and library methods follow the TypeScript SDK.

- Resumable chunked upload, abort, checksums, and idempotency keys.
- Filesystem storage and S3-compatible storage with presigned single and multipart upload (AWS Signature V4).
- Presets: `web-optimized`, `thumbnail`, `avatar`, `og-image`, `hero`, `social-square`, `video-480p`, `video-720p`, `video-1080p`, `video-preview`, `poster`, `thumbnails`, `sprites`, `pdf-pages`, `pdf-text`, `pdf-cover`, `audio-mp3`, `audio-aac`, `audio-loudnorm`, `audio-waveform`, `audio-describe`, `office-pdf`.
- Transforms, PDF merge and split (needs `qpdf` or Ghostscript), CSV and XLSX normalize.
- HMAC `/content` URLs, public `/public` URLs, revoke by rotating the asset salt.
- Webhooks for `upload.completed`, `processing.completed`, `processing.failed`, and `transform.completed`.
- Retention sweep, remote URL import with private-address checks, optional ClamAV.
- Gemini descriptions and semantic search in stored mode when `FILEVORA_GEMINI_API_KEY` is set.
- `doctor`, `migrate`, `cleanup`, `init`, `worker`, `manifest`, and a small MCP stdio command.

`provider: "managed"` throws `FEATURE_NOT_AVAILABLE`.

React, Next.js, Express, Fastify, and Hono adapters are not part of this package. Mount `createFilesHandler` from plain PHP, Laravel, or Symfony by adapting the host request into `Filevora\Http\Request`.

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

`GET /files/:fileId/progress` returns one JSON snapshot. It does not stream Server-Sent Events. `watchProgress` is a PHP generator the host can poll.

## CLI

```bash
php bin/filevora --help
php bin/filevora doctor --json
php bin/filevora config validate --json
php bin/filevora migrate
php bin/filevora cleanup --dry-run --tenant acme --json
php bin/filevora init --framework plain --mode lite
php bin/filevora init --profile local-s3
php bin/filevora worker
```

`init` writes `filevora.php` and `filevora.env.example`. It does not overwrite them without `--force`. `--profile local-s3` writes a MinIO Compose file and does not start Docker.

## Tests

```bash
php tests/run.php
```

The suite uses a temporary directory, lite mode, and synchronous processing. It does not need Redis or S3.

## Differences from the TypeScript package

The agent contract for those differences is [docs/agents/gaps.md](docs/agents/gaps.md). The short version:

- The queue is Redis lists plus JSON job documents, or a filesystem queue when Redis is unset. It is not the BullMQ key layout. `config.queue.driver` still says `bullmq`.
- `processing.mode = sync` runs only when `env` is `test`. Production uploads need `php bin/filevora worker`.
- URL import in worker mode returns the asset while the download is queued. In sync mode the download finishes before the method returns, and the returned record is the one captured when the asset was created.
- List tag, date, and description filters are parsed and then not applied. See [docs/agents/list.md](docs/agents/list.md).
- There is no React package. `Filevora\Client\UploadClient` uploads from PHP.
- The doctor runtime check is PHP `>= 8.2` (`php`), in place of the Node version check.
- `FILEVORA_EXIF_STRIP` is accepted and not applied.

License: MIT.
