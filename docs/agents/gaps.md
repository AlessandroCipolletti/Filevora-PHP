# Gaps agents must not paper over

These are real differences from the TypeScript SDK and from a finished reading of the method names. Say them when a user asks. Do not implement around them unless the user asked for that change.

## Queue

`config.queue.driver` is the string `bullmq`. The PHP worker does not read or write BullMQ keys. With `REDIS_URL` or `FILES_REDIS_URL`, jobs are a Redis list `filevora:queue:wait` and keys `filevora:job:{id}`. Without Redis, jobs are `{storageRoot}/.filevora/jobs/{id}.json`. The Redis client does not send `AUTH` when the URL contains a password.

## Processing

`processing.mode = sync` runs the job inside the caller and only when `env` is `test`. The returned job id is `inline_{fileId}_{type}`. A preset job outside sync mode uses `preset_{fileId}`.

`createFromUrl` in sync mode downloads before returning, and the returned record is the snapshot taken when the asset row was created, so `uploadState` can still be `uploading`. In worker mode the method returns immediately and the download is a queued `import` job. The URL is stored in metadata as `filevoraImportUrl`.

`Pipeline::audioFile` stores `recipe_id` as `web-optimized` for audio presets.

## HTTP progress

`GET /files/:fileId/progress` returns one JSON object from `processingSnapshot`. It does not stream `text/event-stream`. `watchProgress` is a PHP generator the host can poll. Upload percentage in that snapshot is always `null`.

## List and search

`ListQuery::parse` accepts more keys than `rowMatches` applies. Applied today: `type`, `visibility`, `preset`, `status`, `filename` (case-insensitive substring), `sizeMin`, `sizeMax`. Not applied: `mime`, `q`, `tags`, `tagsAll`, `tagCategory`, `descriptionStatus`, `hasDescription`, `createdFrom`, `createdTo`, duration, width, height.

`tags`, `tagsAll`, `tagCategory`, `q`, `descriptionStatus`, and `hasDescription` throw `LIST_QUERY_INVALID` unless metadata mode is `stored` and `FILEVORA_GEMINI_API_KEY` is set. After that check they still do not filter rows.

`semanticSearch` returns `nextCursor` as base64url JSON `{"v":1,"id":"..."}`. The method does not read a cursor from the request, so the next page is not implemented. There is no fingerprint or score-micros continuation.

Lite mode does not persist tags. `putEmbedding` throws `DESCRIPTION_REQUIRES_DATABASE`.

## Safety

`safety.exif` defaults to `gps` in config. No code strips JPEG APP1 or PNG eXIf. `Images::orient` rotates JPEG orientations 3, 6, and 8 only.

Doctor's `scanner` check always passes. It does not open a TCP connection to ClamAV.

`Cleanup::orphans` returns an empty list. The retention sweep does not delete unreferenced objects.

## Runtime and adapters

`Config::detectRuntime` returns `long-running`. It does not look at serverless environment variables.

There is no React, Next.js, Express, Fastify, or Hono package. Mount `createFilesHandler` from the host. `Filevora\Client\UploadClient` uploads from PHP over HTTP.

MCP (`php bin/filevora mcp`) answers `initialize`, `tools/list`, and `tools/call` for `manifest_lookup`, `validate_config`, and `doctor`. It has no `list_files` tool.

## Delivery and storage details that are easy to get wrong

Object key: `{sha256(tenantId) hex, first 32 chars}/{assetId}_{safeVersion}.{safeExt}`. Parts are `part-{n}.bin`. The original version token name is `original`. The public path segment is `_original`.

Non-production delivery with no signing secret uses the literal `filevora-test-signing-secret`. Production requires a secret of at least 16 characters.

`GET /content/:token` and `GET /public/:assetId/:version` do not require a principal. `POST /sessions/:id/complete` returns `{ "file": ... }`. Abort returns `{ "aborted": true }`. Delete returns `{ "deleted": true }`.
