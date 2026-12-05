# Library methods

`createFiles(array $options = [], ?array $env = null, ?LoggerInterface $logger = null, ?ClientInterface $http = null): FileService`

`$logger` is any PSR-3 logger (default `NullLogger`). `$http` is any PSR-18 client, used for Gemini, webhooks, and remote import (default: cURL). See [install.md](install.md).

The last argument of almost every method is `$ctx`:

```php
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
```

`ctx['policy']` is read only by `createUploadSession`. It may set `maxFileBytes`, `allowedMimeTypes`, and `ownerId`. The HTTP adapter sets policy only on `POST /sessions`.

`ownerId` defaults to `ctx['principal']['id']`. A body field named `ownerId` or `tenantId` is not read.

Catch `Filevora\Errors\FileSdkError`. Use `Filevora\isFileSdkError($error)`.

## Upload

| Method | Returns |
| --- | --- |
| `createUploadSession($input, $ctx)` | Session. `id`, `assetId`, `partSize`, `partCount`, `transport` (`chunked-http` or `s3-multipart`) |
| `getUploadSession($sessionId, $ctx)` | Same shape, including `receivedParts` |
| `partUploadUrls($sessionId, $ctx)` | Map of part number to presigned URL. Empty unless transport is `s3-multipart` |
| `writePart($sessionId, $partNumber, $body, $ctx)` | `{partNumber, etag, bytes}`. `$body` is a string or a PSR-7 `StreamInterface`. Stream bodies are copied to storage without being held in memory. Body length must equal the expected part size (`UPLOAD_SIZE_MISMATCH`) |
| `completeUpload($sessionId, $input, $ctx)` | File record. Sniffs bytes, checks checksum, deletes parts, then runs the preset when the family matches |
| `abortUpload($sessionId, $ctx)` | `void` |
| `createDirectUpload($input, $ctx)` | S3 single or multipart grant |
| `completeDirectUpload($sessionId, $input, $ctx)` | File record |
| `createFromUrl($input, $ctx)` | File record. Sync mode: the record after the download. Worker mode: the queued snapshot, with the download as an `import` job. See [gaps.md](gaps.md) |
| `createTextAsset($input, $ctx)` | File record. `text` required, at most 200000 characters. `bytes` is 0, `processingState` is `ready`, no job. Metadata `filevoraKind` is `text`. Optional `name` (default `note.txt`), `visibility`, `attrs` |

`createUploadSession`, `createDirectUpload`, and `createFromUrl` accept `attrs` or `metadata`. `attrs` wins when both are set. Host keys are stored in `metadata_json`. Keys that start with `filevora` are rejected with `INVALID_CONFIG` and are added only by the library (`filevoraSource`, `filevoraImportUrl`, `filevoraWebhookUrl`, `filevoraWebhookSecret`, `filevoraKind`).

`createUploadSession` input: `filename`, `mimeType`, `bytes` required. Optional: `checksum` (64 hex chars or `CHECKSUM_MISMATCH`), `idempotencyKey`, `preset`, `metadata`, `attrs`, `webhook` (`url` and `secret`), `visibility`, `describe`.

Idempotency conflicts when `bytes`, lowercased MIME, or the sanitized filename differ. Same key and same declaration returns the existing session.

Quota is checked only in `createUploadSession`, against `defaults.tenantQuotaBytes` when set.

Part size default is 8388608. Schema minimum is 65536. Maximum parts is 10000. Session TTL default is 86400 seconds. Expiry is checked on write and complete, not on get.

## Read

| Method | Notes |
| --- | --- |
| `get($fileId, $ctx, $options = [])` | `ASSET_NOT_FOUND` when missing, deleted, or aborted. `options['detailed']` adds width and height |
| `getMany($assetIds, $ctx)` | Skips `ASSET_NOT_FOUND`. Other errors throw |
| `list($query, $ctx)` | `{items, nextCursor}`. See [list.md](list.md) |
| `listAssetIds($query, $ctx)` | Stored mode only. Lite throws `FEATURE_REQUIRES_STORED_MODE` |
| `delete($fileId, $ctx)` | `void`. Marks `deleted_at` and deletes objects under the asset prefix |
| `semanticSearch($input, $ctx)` | Stored mode and a Gemini key. See [search.md](search.md) |

A file record includes `id`, `tenantId`, `ownerId`, `originalName`, `declaredMime`, `detectedMime`, `bytes`, `checksum`, `visibility`, `uploadState`, `processingState`, `preset`, `metadata` (webhook secret removed), `attrs` (host string keys only), `tags` (`{tag, category}`), `libraryHidden`, `textContent`, `variants`, and `asset`. Stored mode with a principal also includes `favorited`. `asset.kind` is `image`, `video`, `audio`, `pdf`, `office`, `tabular`, `text`, or `other`. A text asset is `text`. `asset.processingStatus` maps `ready` to `completed`.

## Delivery

| Method | Notes |
| --- | --- |
| `getDeliveryUrls($fileId, $options, $ctx)` | Needs `uploadState === verified` and either a checksum or stored text. `options['baseUrl']`, `options['expiresInSeconds']` (30–86400, default 900), `options['proxy']` (skip S3 presign). Ready results may be cached. See [access-control.md](access-control.md) |
| `signUrl($assetId, $options, $ctx)` | `{url, expiresAt}`. `version` defaults to `_original`. Optional `download`, `ip`, `expiresIn`, `baseUrl`, `disposition` (`inline` or `attachment`) |
| `signProxyUrl($assetId, $options, $ctx)` | Same return. Always HMAC, `disposition` forced to `inline` |
| `mintDownloadTicket($assetId, $options, $ctx)` | Attachment URL. TTL 30–600, default 120. `filename` or the original name |
| `openOriginal($token, $range = null, $ip = null)` | Unauthenticated. Range is `{start, end?}`. `body` is a PSR-7 `StreamInterface`; a range opens an exact-length stream with `openRange`. Text assets return `text_content` for the original version. The array includes `disposition` |
| `openPublic($assetId, $version, $range = null)` | `DELIVERY_PRIVATE` unless visibility is `public` |
| `setVisibility($assetId, $visibility, $ctx)` | `public` or `private`. Public requires `defaults.allowPublicFiles` |
| `revokeUrls($assetId, $ctx)` | Rotates `url_salt`. Old tokens throw `DELIVERY_REVOKED`. Drops the delivery URL cache |
| `patchAttrs($assetId, $attrs, $ctx, $mode = 'merge')` | Merge or replace host attributes. At most 64 keys. Key `/^[A-Za-z0-9_.:-]{1,64}$/`, must not start with `filevora`. Each value is a string of at most 4000 characters. The JSON object is at most 32768 bytes. A bad bag is `INVALID_CONFIG` |
| `replaceTags($assetId, $tags, $ctx)` | Stored mode. Replaces `origin=manual` tags only. See the tag rules below |
| `addTags($assetId, $tags, $ctx)` | Stored mode. Inserts manual tags. A matching Gemini tag becomes manual |
| `removeTags($assetId, $tags, $ctx)` | Stored mode. Deletes matching manual tags |
| `setFavorite($assetId, $favorite, $ctx)` | Stored mode. Per principal inside the tenant |
| `setLibraryHidden($assetId, $hidden, $ctx)` | Hides the asset from the default list |

Manual tags: the name is lowercased and must match `/^[a-z0-9][a-z0-9_-]*$/` with length at most 64. Category defaults to `custom`. Allowed categories: `subject`, `action`, `style`, `purpose`, `emotion`, `kind`, `language`, `custom`. At most 32 tags. Duplicates collapse on `category:tag`. A bad tag is `INVALID_CONFIG`. Lite throws `FEATURE_REQUIRES_STORED_MODE`.

## Processing

| Method | HTTP status when called through the handler |
| --- | --- |
| `transform($assetId, $input, $ctx)` | 202 |
| `mergePdfs($assetIds, $ctx, $describe = null)` | 202. 2–20 PDFs |
| `splitPdf($assetId, $ranges, $ctx, $describe = null)` | 202. 1–20 ranges |
| `normalize($fileId, $input, $ctx)` | Not an HTTP route. PDF text, CSV, or XLSX, in process |
| `describeAsset($fileId, $ctx)` | 202. Retries or forces a description. Descriptions otherwise run automatically for a requested asset |
| `process($fileId, $input, $ctx)` | Queues a preset or recipe |
| `getJob($jobId, $ctx)` | Job row |
| `cancelJob($jobId, $ctx)` | Marks job `cancelled`, clears live progress, and sends `SIGTERM` to any recorded FFmpeg runner PID |
| `processingSnapshot($fileId, $ctx, $options = [])` | Single progress snapshot (`phase`, `percentage`, `etaMs`, `quiet`, `uploadPercentage`, `processingState`, `variants`, `error`) |
| `watchProgress($fileId, $ctx, $options = [])` | Generator yielding deduplicated snapshots until processing is final and, when a description was requested, the description is final (`description.terminal`). Backing source for `GET /files/:fileId/progress` SSE (`SseStream`) |
| `listPresets()` | Name, families, delivery |

`transform` with a versions preset (`pdf-text`, `poster`, …) queues a preset job and returns `replace: false`. A transform-delivery preset (`thumbnail`, `avatar`, …) or raw `operations` replaces the original unless `replace` is `false`, which creates a new asset id.

Sync mode (`env: test`) runs the job before `transform` returns. The return value is still `{launched, jobId, assetId, sourceAssetId, replace}`.

## Operations

`retentionSweep(['dryRun' => bool], $ctx)`, `touch($fileId, $ctx)`, `doctor()`, `migrate()`, `close()`, `ensureWorker()`.

`ensureWorker()` spawns a detached background `bin/filevora worker` process (writing `{storageRoot}/.filevora/worker-config.json` and checking `{storageRoot}/.filevora/worker-lease.json`) when `processing.mode === 'worker'`, `processing.spawn` is `auto` or `on-demand`, and storage is `filesystem`.

`doctor()` and `migrate()` do not take `$ctx`.

Two helpers are plain functions, not methods:

- `Filevora\explainError(FileSdkError $error, ?Explainer $explainer = null): array` returns the redacted error body with the original `code`. An optional `Filevora\Diagnostics\Explainer` (one `explain(array $report): ?array` method) may add a `suggestion`. It cannot change the code. A failing explainer is ignored.
- `Filevora\verifyWebhookSignature(array $input): bool` checks a received webhook. See [webhooks.md](webhooks.md).

## PHP HTTP client (`Filevora\Client\UploadClient`)

`Filevora\Client\createUploadClient(['endpoint' => 'https://app.example/api/files', 'headers' => [...]])` returns `UploadClient`:

- `upload($filename, $mimeType, $bytes, $extra = [], $onProgress = null)` — resumable session creation, part uploads, and completion.
- `get($fileId)`, `delete($fileId)` — read or delete a file record over HTTP.
- `progress($fileId)` — single JSON snapshot (`Accept: application/json`).
- `watchProgress($fileId, $onEvent)` — consumes the `text/event-stream` SSE feed and invokes `$onEvent(array $snapshot)` as frames arrive.
