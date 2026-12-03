# Changelog

## Unreleased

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

- PHP port of the Filevora SDK: `createFiles()` returns a `FileService` with resumable uploads, private storage, background derivatives, signed short-lived delivery, listing and filters, PDF and media transforms, retention, and webhooks. Every method takes a host-authenticated `$ctx`.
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
