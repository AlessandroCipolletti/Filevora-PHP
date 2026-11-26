# Library methods

`createFiles(array $options = [], ?array $env = null): FileService`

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
| `writePart($sessionId, $partNumber, $body, $ctx)` | `{partNumber, etag, bytes}`. Body length must equal the expected part size |
| `completeUpload($sessionId, $input, $ctx)` | File record. Sniffs bytes, checks checksum, deletes parts, then runs the preset when the family matches |
| `abortUpload($sessionId, $ctx)` | `void` |
| `createDirectUpload($input, $ctx)` | S3 single or multipart grant |
| `completeDirectUpload($sessionId, $input, $ctx)` | File record |
| `createFromUrl($input, $ctx)` | File record. See [gaps.md](gaps.md) for the returned snapshot |

`createUploadSession` input: `filename`, `mimeType`, `bytes` required. Optional: `checksum` (64 hex chars or `CHECKSUM_MISMATCH`), `idempotencyKey`, `preset`, `metadata`, `webhook` (`url` and `secret`), `visibility`, `describe`.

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

A file record includes `id`, `tenantId`, `ownerId`, `originalName`, `declaredMime`, `detectedMime`, `bytes`, `checksum`, `visibility`, `uploadState`, `processingState`, `preset`, `metadata` (webhook secret removed), `variants`, and `asset`. `asset.kind` is `image`, `video`, `audio`, `pdf`, `office`, `tabular`, or `other`. `asset.processingStatus` maps `ready` to `completed`.

## Delivery

| Method | Notes |
| --- | --- |
| `getDeliveryUrls($fileId, $options, $ctx)` | Needs `uploadState === verified`. `options['baseUrl']`, `options['expiresInSeconds']` (30–86400, default 900) |
| `signUrl($assetId, $options, $ctx)` | `{url, expiresAt}`. `version` defaults to `_original`. Optional `download`, `ip`, `expiresIn`, `baseUrl` |
| `openOriginal($token, $range = null, $ip = null)` | Unauthenticated. Range is `{start, end?}` |
| `openPublic($assetId, $version, $range = null)` | `DELIVERY_PRIVATE` unless visibility is `public` |
| `setVisibility($assetId, $visibility, $ctx)` | `public` or `private`. Public requires `defaults.allowPublicFiles` |
| `revokeUrls($assetId, $ctx)` | Rotates `url_salt`. Old tokens throw `DELIVERY_REVOKED` |

## Processing

| Method | HTTP status when called through the handler |
| --- | --- |
| `transform($assetId, $input, $ctx)` | 202 |
| `mergePdfs($assetIds, $ctx, $describe = null)` | 202. 2–20 PDFs |
| `splitPdf($assetId, $ranges, $ctx, $describe = null)` | 202. 1–20 ranges |
| `normalize($fileId, $input, $ctx)` | Not an HTTP route. PDF text, CSV, or XLSX, in process |
| `describeAsset($fileId, $ctx)` | 202 |
| `process($fileId, $input, $ctx)` | Queues a preset or recipe |
| `getJob($jobId, $ctx)` | Job row |
| `cancelJob($jobId, $ctx)` | |
| `processingSnapshot($fileId, $ctx, $options = [])` | One JSON snapshot. Upload percentage is null |
| `watchProgress($fileId, $ctx, $intervalMs = 100)` | Generator |
| `listPresets()` | Name, families, delivery |

`transform` with a versions preset (`pdf-text`, `poster`, …) queues a preset job and returns `replace: false`. A transform-delivery preset (`thumbnail`, `avatar`, …) or raw `operations` replaces the original unless `replace` is `false`, which creates a new asset id.

Sync mode (`env: test`) runs the job before `transform` returns. The return value is still `{launched, jobId, assetId, sourceAssetId, replace}`.

## Operations

`retentionSweep(['dryRun' => bool], $ctx)`, `touch($fileId, $ctx)`, `doctor()`, `migrate()`, `close()`, `ensureWorker()`.

`doctor()` and `migrate()` do not take `$ctx`.
