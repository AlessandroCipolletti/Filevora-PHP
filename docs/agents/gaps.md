# Gaps agents must not paper over

These are places where the PHP code is incomplete, limited, or easy to over-claim. Say them when a user asks. Do not implement around them unless the user asked for that change.

## Queue and worker

`config.queue.driver` is the string `bullmq`. The worker does not use BullMQ's Redis key layout.

With `REDIS_URL` or `FILES_REDIS_URL`, jobs are a Redis list `filevora:queue:wait` with keys `filevora:job:{id}`. The client is built in (RESP over a socket, [src/Worker/Queue.php](../../src/Worker/Queue.php)). It sends `AUTH` (user and password, or password only) and `SELECT` from the URL, and opens one connection per command. It does not support TLS (`rediss://`). `ext-redis` is not required and not used.

Without Redis, jobs are `{storageRoot}/.filevora/jobs/{id}.json`, and each job is locked with `flock` while it is reserved. Live encoding progress and active FFmpeg runner PIDs live under `{storageRoot}/.filevora/progress/{fileId}.json` (or `filevora:progress:{fileId}` in Redis).

When `processing.spawn` is `auto` or `on-demand` with filesystem storage, `FileService::ensureWorker()` writes `{storageRoot}/.filevora/worker-config.json` (`0600`), checks the heartbeat lease in `{storageRoot}/.filevora/worker-lease.json`, and spawns a detached background `php bin/filevora worker --detach --config=...` daemon so the HTTP request thread never blocks on encoding. In multi-node or S3/Redis production deployments, run `php bin/filevora worker` under systemd/Supervisor/Docker instead of relying on on-demand local spawning.

`processing.shutdownGraceMs` is read and stored, but not enforced when stopping the worker loop: on SIGTERM or SIGINT the worker stops after the current job finishes. Cancelling an individual job via `cancelJob($jobId, $ctx)` marks the job `cancelled` and sends `SIGTERM` to any active FFmpeg child PID recorded for that file. See [src/Worker/Worker.php](../../src/Worker/Worker.php) and [src/Worker/Pipeline.php](../../src/Worker/Pipeline.php).

`php bin/filevora worker --once` and `Worker::run(once: true)` drain the queue and exit. `--max-jobs=N` and `--max-idle-ms=M` bound worker runs. The default form loops until it is killed.

## Processing

`processing.mode = sync` runs the job inside the caller and only when `env` is `test`. The returned job id is `inline_{fileId}_{type}`. A preset job outside sync mode uses `preset_{fileId}`.

`createFromUrl` in sync mode downloads before it returns, and the returned record is read again after the download. In worker mode it returns right away with the queued snapshot, and the download is a queued `import` job that streams live byte progress. The URL is stored in metadata as `filevoraImportUrl`.

Image derivatives, `pdf.text`, and `normalize` load their input into memory. Large images and large PDFs can exhaust `memory_limit`. Video and audio run `ffmpeg` and `ffprobe` through `proc_open` with an argument array ([src/Processors/Media.php](../../src/Processors/Media.php)), never through a shell string, passing `-progress pipe:1 -nostats` so `out_time_us` updates live progress and ETA.

With S3, `openRead` and `openRange` download the object to a temporary file first. They then return a stream over that file. This is not a true network stream.

## Progress

`GET /files/:fileId/progress` negotiates by `Accept` header (and `?format=json`):

- Default / `Accept: text/event-stream` (including browser `EventSource`): returns `200 text/event-stream; charset=utf-8` with `cache-control: no-store` and `x-accel-buffering: no`, streaming `data: {...}\n\n` snapshots via [src/Http/SseStream.php](../../src/Http/SseStream.php) until `phase` reaches `completed` or `failed`. For an asset that requested a description it also waits for `description.terminal`.
- `Accept: application/json` or `?format=json`: returns a single `200 application/json` snapshot from `processingSnapshot`.

Keep PHP's execution model in mind: under classic PHP-FPM, each open SSE request occupies one FPM worker process until encoding finishes or the client disconnects. When FPM worker slots are scarce and encodings are long, poll `GET /files/:fileId/progress` with `Accept: application/json` or pair uploads with signed webhooks (`upload.completed`, `processing.completed`, `processing.failed`, `transform.completed`, `description.completed`, `description.failed`).

`percentage` and `etaMs` are populated during chunked HTTP uploads, remote URL imports (when `Content-Length` is known), and FFmpeg video/audio transcodes (when input duration is known via `ffprobe`). Image, PDF, and Office jobs emit state transitions (`queued` → `processing` → `completed` / `failed`) with `quiet: true` and `percentage: null`. Direct S3 uploads (`s3-presigned`, `s3-multipart`) have `uploadPercentage: null` because bytes go straight to S3.

## Descriptions

Descriptions run automatically and report progress (see [descriptions.md](descriptions.md)). These points are easy to get wrong:

- The tests stub Gemini. The real API, its prompts, models and embedding quality are not covered. `gemini-descriptions` stays `implemented`.
- An asset left `pending` by an older version is not backfilled. It stays `pending` until `POST /files/:fileId/describe` is called for it.
- A `pending` description that no job will ever finish keeps an SSE stream open until the client disconnects. This can only happen when a request was recorded without a trigger, for example after a queue loss. Poll with `Accept: application/json` if that matters.
- A safety scan that rejects an asset does not call `maybeDescribe`. Those bytes are never sent to Gemini.

## List and search

`ListQuery::parse` accepts the keys in [docs/agents/list.md](list.md). Applied without a description gate: `type` (including `text`), `visibility`, `preset`, `status`, `filename`, `sizeMin`, `sizeMax`, `mime`, `createdFrom`, `createdTo`, `updatedFrom`, `updatedTo`, `durationMin`, `durationMax`, `widthMin`, `heightMin`, `includeHidden`, `sort`, `order`, `limit`, and `cursor`. `favorited` is the same list, and lite throws `FEATURE_REQUIRES_STORED_MODE`.

`tags`, `tagsAll`, and `tagCategory` need stored mode and throw `DESCRIPTION_REQUIRES_DATABASE` in lite. They do not need a Gemini key. `q`, `descriptionStatus`, and `hasDescription` need stored mode and `FILEVORA_GEMINI_API_KEY`. Lite throws `DESCRIPTION_REQUIRES_DATABASE`. Stored mode without a key throws `DESCRIPTION_NOT_CONFIGURED`. `q` requires every word to match the short or long description.

`semanticSearch` reads `cursor`. The cursor is tied to the query, `minScore`, `maxResults`, filters, model, and dimensions. A mismatch throws `SEMANTIC_SEARCH_QUERY_INVALID`. It needs stored mode and a Gemini key. The tests stub the embedding call.

Lite mode does not persist tags. `putEmbedding` throws `DESCRIPTION_REQUIRES_DATABASE`.

## Safety

`safety.exif` defaults to `gps`. JPEG APP1 and PNG `eXIf` GPS data are removed from stored originals (`all` drops the whole block, `none` leaves the bytes). `Images::orient` still rotates JPEG orientations 3, 6, and 8.

Doctor's `scanner` check opens a TCP connection when the configured scanner is ClamAV. ClamAV scanning (`FILEVORA_MALWARE_SCAN=clamav`) speaks INSTREAM in [src/Safety/Scanner.php](../../src/Safety/Scanner.php).

`Cleanup::orphans` deletes unreferenced objects that are older than the cleanup interval and that sit in a folder with no original. A dry run lists them.

## Runtime and adapters

`Config::detectRuntime` honours `FILES_RUNTIME` and otherwise treats Lambda, Vercel, and a Functions worker as `serverless`, and `NEXT_RUNTIME=edge` or Deno Deploy as `edge`. Serverless and edge reject `processing.mode = worker` with `spawn = on-demand`.

There is no React, Next.js, Express, Fastify, or Hono package. Mount `createFilesHandler` from the host through PSR-7. `Filevora\Client\UploadClient` uploads from PHP over HTTP and can `list` and `semanticSearch`.

MCP (`php bin/filevora mcp`) answers `initialize`, `tools/list`, and `tools/call` for `manifest_lookup`, `validate_config`, `doctor`, `list_files`, and `semantic_search_assets`.

## Static analysis

PHPStan runs at level 5 with no baseline, and `composer stan` is clean at that level. Level 6 is not clean. It reports about 148 `missingType.iterableValue` findings on array docblocks, and one `missingType.property` on `FileSdkError::$code`. That property cannot be typed on PHP 8.5, because `Exception::$code` cannot be redeclared with a type. These are documented debt, not suppressed.

## Delivery and storage details that are easy to get wrong

Object key: `{sha256(tenantId) hex, first 32 chars}/{assetId}_{safeVersion}.{safeExt}`. Parts are `part-{n}.bin`. The original version token name is `original`. The public path segment is `_original`.

Non-production delivery with no signing secret uses the literal `filevora-test-signing-secret`. Production requires a secret of at least 16 characters.

`GET /content/:token` and `GET /public/:assetId/:version` do not require a principal. `POST /sessions/:id/complete` returns `{ "file": ... }`. Abort returns `{ "aborted": true }`. Delete returns `{ "deleted": true }`.

`signProxyUrl` is always an HMAC `/content` URL with `Content-Disposition: inline`. `mintDownloadTicket` is an attachment URL whose TTL is 30–600 seconds (default 120). A claim without `disp` stays `attachment`.

Ready `getDeliveryUrls` maps may be cached in Redis under `filevora:delivery:` when `delivery.urlCacheEnabled` is true (the default) and `REDIS_URL` is set. TTL is the smaller of the request TTL and `delivery.urlCacheTtlSeconds` (default 300, allowed 30–86400; anything else becomes 300). The cache is dropped on revoke, visibility change, delete, and when a preset finishes. A Redis error or a missing URL does not fail delivery. `rediss://` is not supported. The cache is off when `FILEVORA_DELIVERY_URL_CACHE_ENABLED` is `0`, `false`, `off`, or `no`.

HEIC and HEIF need Imagick built with libheif. Otherwise ingest throws `PROCESSOR_UNAVAILABLE`. The image `media-library` ladder is covered by a test. The video and audio ladders are implemented in [src/Processors/MediaLibrary.php](../../src/Processors/MediaLibrary.php) and are not asserted against a real ffmpeg encode. Alpha detection walks a GD thumbnail. A video MIME with no picture size and an audio codec is treated as audio.
