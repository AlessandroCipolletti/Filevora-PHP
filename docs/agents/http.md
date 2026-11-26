# HTTP

`createFilesHandler` requires `files`, `authenticate`, `authorize`, and `policy`.

```php
$handler = createFilesHandler([
    'files' => $files,
    'basePath' => '/api/files',
    'health' => true,
    'authenticate' => static function (\Filevora\Http\Request $request): ?array {
        $id = $request->header('x-user');
        $tenantId = $request->header('x-tenant');
        if (!$id || !$tenantId) {
            return null;
        }
        return ['id' => $id, 'tenantId' => $tenantId];
    },
    'authorize' => static fn (array $args): bool => true,
    'policy' => static fn (\Filevora\Http\Request $request): array => [],
]);

$response = $handler->handle(\Filevora\Http\Request::fromGlobals());
$response->send();
```

Order inside `handle`:

1. Strip `basePath`.
2. `GET /health` when `health` is true. No principal. Runs `doctor()`. 200 when `ok`, otherwise 503.
3. `GET /content/:token` and `GET /public/:assetId/:version`. No principal.
4. `authenticate`. Missing `id` or `tenantId` is `UNAUTHORIZED` (401).
5. Match the route or `NOT_FOUND` (404).
6. `authorize`. `false` is `FORBIDDEN` (403). The callback receives `principal`, `operation`, and `request`.
7. `policy` runs only for `POST /sessions`.

JSON bodies larger than 1000000 bytes are rejected. A missing JSON object becomes `[]`.

## Status codes

| Routes | Status |
| --- | --- |
| `POST /sessions`, `POST /uploads/direct` | 201 |
| `POST /assets/from-url`, `POST /pdf/merge`, `POST /files/:id/split`, `POST /files/:id/describe`, `POST /files/:id/transform` | 202 |
| Everything else that succeeds | 200 |

`POST /sessions/:id/complete` body is `{ "file": { ...record } }`. Abort body is `{ "aborted": true }`. Delete body is `{ "deleted": true }`.

Errors are the `FileSdkError` JSON. The response header `x-request-id` matches `requestId`.

## Routes

Paths are after `basePath`. `:params` are one path segment.

| Method | Path | Operation | Method on `FileService` |
| --- | --- | --- | --- |
| POST | `/sessions` | `session.create` | `createUploadSession` |
| GET | `/sessions/:sessionId` | `session.read` | `getUploadSession` |
| PUT | `/sessions/:sessionId/parts/:partNumber` | `session.write` | `writePart` (raw body) |
| POST | `/sessions/:sessionId/complete` | `session.complete` | `completeUpload` |
| POST | `/sessions/:sessionId/abort` | `session.abort` | `abortUpload` |
| GET | `/assets` | `file.list` | `listAssetIds` |
| POST | `/retention/cleanup` | `retention.run` | `retentionSweep` |
| POST | `/assets/from-url` | `file.import` | `createFromUrl` |
| POST | `/files/batch` | `file.read` | `getMany` (`assetIds`) |
| GET | `/files` | `file.list` | `list` |
| POST | `/files/semantic-search` | `file.list` | `semanticSearch` |
| GET | `/files/:fileId/versions` | `delivery.sign` | `getDeliveryUrls` |
| GET | `/files/:fileId/progress` | `job.read` | `processingSnapshot` |
| POST | `/files/:fileId/delivery` | `delivery.sign` | `getDeliveryUrls` |
| PUT | `/files/:fileId/visibility` | `file.visibility` | `setVisibility` |
| POST | `/files/:fileId/revoke-urls` | `delivery.revoke` | `revokeUrls` |
| POST | `/files/:fileId/split` | `process.request` | `splitPdf` |
| POST | `/files/:fileId/describe` | `process.request` | `describeAsset` |
| POST | `/files/:fileId/transform` | `process.request` | `transform` |
| GET | `/files/:fileId` | `file.read` | `get` |
| DELETE | `/files/:fileId` | `file.delete` | `delete` |
| POST | `/uploads/direct/:sessionId/complete` | `session.complete` | `completeDirectUpload` |
| POST | `/uploads/direct` | `session.create` | `createDirectUpload` |
| POST | `/pdf/merge` | `process.request` | `mergePdfs` |

`POST /sessions` also adds `partUrlTemplate`, `completeUrl`, and `partUrls`.

`GET /content/:token` is `attachment` and `private, no-store`. `GET /public/:assetId/:version` is `inline` and `public, max-age=60`. Range header must be `bytes=START-END` or `bytes=START-`. A bad range is `INVALID_CONFIG`.

`GET /files/:id` passes `detailed: true` in stored mode, or when the query `detailed=true`.

Progress is JSON. See [gaps.md](gaps.md).

Specific paths are registered before `/files/:fileId`, so `/files/batch` is not captured as an id.
