# Changelog

## Unreleased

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
