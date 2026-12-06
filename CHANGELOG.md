# Changelog

## Unreleased

## 0.5.1 - 2026-12-06

### Changed

- `createFiles` requires a host database (`FILEVORA_DATABASE_URL`, or `metadata.url` / `metadata.filename`), Redis (`REDIS_URL` or `FILES_REDIS_URL`), and S3 (`storage.driver` `s3` and a bucket). A missing piece throws `INVALID_CONFIG`.
- Metadata is always stored. SQLite (`sqlite://` or a file path), PostgreSQL, and MySQL remain valid drivers. `FILEVORA_METADATA_MODE` is not read. Production SQLite still needs `singleHostAcknowledged`.
- Object bytes are stored only in S3. The filesystem object store is removed. `storage.root` remains a local directory for the worker lease and temporary files.
- Processing jobs always use the Redis list (`filevora:queue:wait`, `filevora:job:{id}`). The resolved queue driver string stays `bullmq`. The worker does not use a BullMQ key layout. `processing.mode=sync` remains available only when `env` is `test`.
- Gemini descriptions stay optional and run only when `FILEVORA_GEMINI_API_KEY` is set.
- Favorites, tags, list filters, embeddings, and retention cleanup always use the host database. Doctor's descriptions check looks only at the Gemini key. Ready delivery URL maps are cached in Redis under `filevora:delivery:` unless `FILEVORA_DELIVERY_URL_CACHE_ENABLED=false`.
- Error text for `FEATURE_REQUIRES_STORED_MODE`, `DESCRIPTION_REQUIRES_DATABASE`, `FEATURE_NOT_AVAILABLE`, `ASSET_NOT_FOUND`, and `UNSAFE_PRODUCTION_CONFIG` matches the stored-only contract.

## 0.4.0 - 2026-12-05

### Added

- Host attributes on upload, import, direct upload, and text assets. `patchAttrs` merges or replaces them. Keys that start with `filevora` stay internal. A record exposes `attrs`, `libraryHidden`, `textContent`, and `favorited` in stored mode.
- Manual tags: `replaceTags`, `addTags`, and `removeTags`. Stored mode only. Gemini descriptions replace only tags they wrote.
- Favorites (`setFavorite`) and library hiding (`setLibraryHidden`). List filters `favorited` and `includeHidden`. `type=text` matches a text asset.
- `createTextAsset` and `POST /files/text`. No object bytes and no encode job. The original delivery URL serves the stored text. `getDeliveryUrls` works for text assets. `asset.kind` is `text`.
- `signProxyUrl` (`Content-Disposition: inline`) and `mintDownloadTicket` (attachment, 30–600 seconds, default 120). Delivery tokens may carry `disp`.
- Optional Redis cache of ready delivery maps under `filevora:delivery:`. `FILEVORA_DELIVERY_URL_CACHE_ENABLED` and `FILEVORA_DELIVERY_URL_CACHE_TTL_SECONDS`. A cache failure does not fail delivery.
- Preset `media-library`: image HD PNG plus STD and SD WebP, audio MP3 ladder, video MP4 ladder with thumbs, alpha WebM, and an audio-only track. HEIC/HEIF is converted with Imagick. A video container with no picture is treated as audio.
- `filevora_asset_favorites`, plus `library_hidden` and `text_content` on assets and `origin` on tags.
- Agent host-integration guide and `llms.txt` for automatic integrators.

### Changed

- Tag list filters need stored mode and no longer need a Gemini key. `q`, `descriptionStatus`, and `hasDescription` still need the key (`DESCRIPTION_REQUIRES_DATABASE` in lite, `DESCRIPTION_NOT_CONFIGURED` when the key is missing).
- JSON bodies are parsed for PUT and PATCH. `PUT /sessions/:id/parts/:n` stays a streamed upload. `DELETE` parses JSON only for `/tags`.

## 0.3.0 - 2026-12-03

### Added

- `GET /files` filters `updatedFrom`, `updatedTo`, `durationMin`, `durationMax`, `widthMin`, and `heightMin`. `q` matches every word against the short or long description.
- Semantic search honours `cursor`. A cursor belongs to one query, score floor, result cap, and filter set.
- JPEG and PNG GPS metadata is stripped from stored originals when `safety.exif` is `gps` (the default) or `all`.
- Retention deletes old objects that have no original in their folder. A dry run lists them.
- `filevora doctor` checks that ClamAV accepts a connection when scanning is configured.
- MCP tools `list_files` and `semantic_search_assets`.
- `UploadClient::list` and `UploadClient::semanticSearch`.
- Runtime detection for Lambda, Vercel, and edge hosts. Those hosts cannot auto-spawn a worker.

### Fixed

- An asset rejected by the malware scanner is not sent to Gemini.

## 0.2.0 - 2026-11-30

### Descriptions

- A requested description now runs on every path that ends processing usably: the default `web-optimized` preset (it was skipped), presets that do not apply, URL import, transform, merge, split, and sync mode. The trigger is idempotent.
- `transform`, `mergePdfs`, and `splitPdf` honour `describe` and the global `describeAssets` flag (`transform` in place only for `describe: true`).
- The progress snapshot (JSON and SSE) has an optional `description` block (`status`, `terminal`, and `errorCode` on failure). SSE and `watchProgress` stay open until the description is final.
- New signed webhooks `description.completed` and `description.failed`. New error code `DESCRIPTION_FAILED` for the snapshot.
- A retryable description failure stays `pending` until the last attempt. `description_error` holds the catalog message only.
- Fix: embeddings are now stored and read on PostgreSQL (`BYTEA` was bound as text, and the failure was swallowed).

## 0.1.0 - 2026-11-27

### Library

- First release: `createFiles()` returns a `FileService` with resumable uploads, private storage, background derivatives, signed short-lived delivery, listing and filters, PDF and media transforms, retention, and webhooks. Every method takes a host-authenticated `$ctx`.
- PSR-15 HTTP handler (`createFilesHandler`), PSR-7 streaming for uploads and range reads, PSR-3 logging, PSR-18 for Gemini, webhooks, and remote import.
- Storage on the local filesystem or S3-compatible services. Metadata in lite mode (JSON cards) or stored mode (SQLite, PostgreSQL, MySQL).

### Worker and progress

- A queue and worker separate from the request thread: Redis lists (built-in RESP client) or a filesystem queue. `php bin/filevora worker`, with `--once`, `--max-jobs`, and `--max-idle-ms`.
- FFmpeg encoding of several variants with live progress and ETA, delivered over SSE, JSON polling, and signed webhooks.

### Tooling

- `bin/filevora` CLI: `doctor`, `config validate`, `capabilities`, `init`, `worker`, and an MCP server.
- `explainError()` and `verifyWebhookSignature()`.
- Agent docs under `docs/agents/` and a capability manifest whose `tested` entries are tied to PHPUnit groups.
- Docker test stack (Postgres, Redis, MySQL, ffmpeg, poppler, qpdf) and a release script (`composer release`).
