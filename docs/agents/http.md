# HTTP

`createFilesHandler(array $options)` returns `Filevora\Http\Handler`. It implements PSR-15 `RequestHandlerInterface`. Requests and responses are PSR-7 objects from `psr/http-message`. Bodies are PSR-7 streams.

Required options: `files`, `authenticate`, `authorize`, `policy`. Optional: `basePath`, `health`.

```php
use function Filevora\Http\createFilesHandler;
use Psr\Http\Message\ServerRequestInterface;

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

// Plain PHP: build the request from globals, handle it, and echo the response.
$handler->serveGlobals();

// Any PSR-7 host: pass its request and send the returned response yourself.
$response = $handler->handle($psr7Request);
```

`handle()` never throws for a `FileSdkError`. It converts the error to a JSON response. Other throwables become `INVALID_CONFIG` with a generic message. The message is included only when `env` is `test`.

## Order inside `handle`

1. Strip `basePath`.
2. `GET /health` when `health` is true. No principal. Runs `doctor()`. Returns 200 when `ok`, otherwise 503.
3. `GET /content/:token` and `GET /public/:assetId/:version`. No principal.
4. `authenticate($request)`. It must return an array with non-empty `id` and `tenantId`. Otherwise `UNAUTHORIZED` (401).
5. Match the route, or `NOT_FOUND` (404).
6. `authorize(['principal' => ..., 'operation' => ..., 'request' => ...])`. Returning `false` is `FORBIDDEN` (403).
7. `policy($request)` runs only for `POST /sessions`. Its array is passed as `ctx['policy']`.

The tenant always comes from `authenticate`. A `tenantId` or `ownerId` in the body is ignored. A test asserts this in [tests/Feature/HttpHandlerTest.php](../../tests/Feature/HttpHandlerTest.php).

JSON bodies larger than 1,000,000 bytes are refused with `FILE_TOO_LARGE`. Part uploads are not JSON. They are streamed to storage, so they have no such limit. A missing JSON object becomes `[]`. GET and HEAD do not parse a body. PUT and PATCH parse JSON, except `PUT /sessions/:id/parts/:n`, which stays a stream. DELETE parses JSON only when the path ends in `/tags`.

## Status codes

| Routes | Status |
| --- | --- |
| `POST /sessions`, `POST /uploads/direct`, `POST /files/text` | 201 |
| `POST /assets/from-url`, `POST /pdf/merge`, `POST /files/:id/split`, `POST /files/:id/describe`, `POST /files/:id/transform` | 202 |
| Everything else that succeeds | 200 |

`POST /sessions/:id/complete` body is `{ "file": { ...record } }`. Abort body is `{ "aborted": true }`. Delete body is `{ "deleted": true }`.

Errors are the `FileSdkError` JSON: `code`, `message`, `category`, `retryable`, `requestId`, and optionally `context` and `resolution`. The response header `x-request-id` matches `requestId`.

## Routes

Paths are after `basePath`. `:params` are one path segment.

| Method | Path | Operation | Method on `FileService` |
| --- | --- | --- | --- |
| POST | `/sessions` | `session.create` | `createUploadSession` |
| GET | `/sessions/:sessionId` | `session.read` | `getUploadSession` |
| PUT | `/sessions/:sessionId/parts/:partNumber` | `session.write` | `writePart` (PSR-7 body stream) |
| POST | `/sessions/:sessionId/complete` | `session.complete` | `completeUpload` |
| POST | `/sessions/:sessionId/abort` | `session.abort` | `abortUpload` |
| GET | `/assets` | `file.list` | `listAssetIds` |
| POST | `/retention/cleanup` | `retention.run` | `retentionSweep` |
| POST | `/assets/from-url` | `file.import` | `createFromUrl` |
| POST | `/files/text` | `file.import` | `createTextAsset` (`text`, optional `name`, `visibility`, `attrs`) |
| POST | `/files/batch` | `file.read` | `getMany` (`assetIds`) |
| GET | `/files` | `file.list` | `list` |
| POST | `/files/semantic-search` | `file.list` | `semanticSearch` |
| GET | `/files/:fileId/versions` | `delivery.sign` | `getDeliveryUrls` |
| GET | `/files/:fileId/progress` | `job.read` | `watchProgress` (SSE) or `processingSnapshot` (JSON) |
| POST | `/files/:fileId/delivery` | `delivery.sign` | `getDeliveryUrls` |
| PATCH | `/files/:fileId/attrs` | `file.visibility` | `patchAttrs` merge (`attrs` or `metadata`) |
| PUT | `/files/:fileId/attrs` | `file.visibility` | `patchAttrs` replace |
| PUT | `/files/:fileId/tags` | `file.visibility` | `replaceTags` |
| POST | `/files/:fileId/tags` | `file.visibility` | `addTags` |
| DELETE | `/files/:fileId/tags` | `file.visibility` | `removeTags` |
| PUT | `/files/:fileId/favorite` | `file.visibility` | `setFavorite` body `{ "favorite": true\|false }` |
| PUT | `/files/:fileId/library-hidden` | `file.visibility` | `setLibraryHidden` body `{ "hidden": true\|false }` |
| POST | `/files/:fileId/proxy` | `delivery.sign` | `signProxyUrl` body `{ "version"?, "expiresIn"? }` |
| POST | `/files/:fileId/download-ticket` | `delivery.sign` | `mintDownloadTicket` body `{ "version"?, "filename"?, "expiresIn"? }` |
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

`GET /content/:token` uses the token `disp` (`inline` or `attachment`). A token with no `disp` is `attachment`. The response is `private, no-store`. `GET /public/:assetId/:version` is `inline` and `public, max-age=60`. A `Range` header must be `bytes=START-END` or `bytes=START-`. A bad range is `INVALID_CONFIG`. A range response streams only the requested bytes through `openRange`. A text asset's original version is the stored text.

`GET /files/:id` passes `detailed: true` in stored mode, or when the query `detailed=true`.

`GET /files/:fileId/progress` verifies asset access upfront (so `404` and `403` remain standard JSON errors), then negotiates content type:

- Browser `EventSource`, `Accept: text/event-stream`, `*/*`, or omitted `Accept`: responds `200 text/event-stream; charset=utf-8` with `cache-control: no-store` and `x-accel-buffering: no`, streaming `data: {...}\n\n` frames from `SseStream` until processing is over and, when the asset requested a description, until `description.terminal` is true. A snapshot has an optional `description` block (`status`, `terminal`, and `errorCode` on failure) only for assets that requested a description. See [descriptions.md](descriptions.md). `Emitter` drains output buffers and flushes every frame immediately.
- `Accept: application/json` (without `text/event-stream`) or `?format=json`: responds `200 application/json` with a single `processingSnapshot`. See [gaps.md](gaps.md) for PHP-FPM concurrency considerations.

Specific paths are matched before `/files/:fileId`, so `/files/batch` is not captured as an id.

## Writing a PSR-7 body

The part route reads `$request->getBody()` directly. The host must not parse the body first. A framework that reads the body into a string before the handler runs still works, but it loses streaming. Check that the bytes match the declared part size: a wrong length returns `UPLOAD_SIZE_MISMATCH`.
