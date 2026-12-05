# Descriptions

Descriptions and embeddings require stored mode and `FILEVORA_GEMINI_API_KEY`. Lite mode throws `DESCRIPTION_REQUIRES_DATABASE` at config time if `describeAssets` is true or a key is set, and again if `describeAsset` or `semanticSearch` is called.

`FILEVORA_DESCRIBE_ASSETS=true` asks the worker to describe after processing. Per upload, `describe: true` on the session marks the asset pending. Both still need the key.

## When a description runs

A description runs on its own once a request exists for the asset (`describe_requested`, set by `describe: true` or the global flag). Nothing else needs to call `describeAsset`. `FileService::maybeDescribe($fileId, true)` is the single trigger. It runs on every path that ends processing usably:

- the preset job (`Pipeline::preset`), for every preset including the default `web-optimized`;
- upload completion and URL import when the preset does not apply to the file, so no processing job exists;
- `transform` jobs, `pdf.merge` jobs, and each output of `pdf.split` jobs;
- sync mode, where the description runs inline right after processing.

The trigger is idempotent. It does nothing when no description was requested, when the status is already `done`, or (worker mode) when a `describe_{fileId}` job is queued or has been running for less than 15 minutes. A failure to queue it never fails the caller.

`describe: true` is honoured by `transform` (an in-place transform and a preset transform mark the asset pending, a `replace: false` copy follows `describe` and the global flag), `mergePdfs` and `splitPdf` (both also follow the global flag). Asking for a description without a Gemini key or in lite mode throws `DESCRIPTION_NOT_CONFIGURED` or `DESCRIPTION_REQUIRES_DATABASE` before anything is created.

## Failure and retry

A failed description never changes `processing_state`. Only `description_status` becomes `failed`, and `description_error` holds the catalog message, never a raw exception text or a key. A retryable error (HTTP 429, 5xx, transport) with attempts left leaves the status `pending` while the worker retries. The status becomes `failed` on a non-retryable error, on the last attempt, and in sync mode. `POST /files/:fileId/describe` retries a failed description.

Assets that were left `pending` before this behaviour existed stay `pending`. Call `describeAsset` once for each of them.

## Progress and webhooks

When a description was requested, the progress snapshot (JSON and SSE) carries a `description` block: `{"status":"pending|done|failed","terminal":bool}`, plus `"errorCode":"DESCRIPTION_FAILED"` only on failure. Assets that never asked for a description have no `description` key. `phase`, `state`, `terminal` and `percentage` keep their processing-only meaning, so `terminal: true` with `description.status: "pending"` is normal.

The SSE stream and `watchProgress` stay open until `description.terminal` is true, and close at the end of processing for assets without a request. They also close when processing ends as `failed`, `quarantined` or `deleted`, because no description follows. A client that stops reading simply disconnects as before.

Two signed webhooks report the end of the description: `description.completed` and `description.failed`. They use the same target, signature and retry rules as the other events (see [webhooks.md](webhooks.md)), and the body is the progress snapshot including `description`. A description that is `done` always has its tags and embedding stored. Gemini replaces only tags whose `origin` is null or `gemini`, then inserts `origin=gemini`. Manual tags stay. An embedding failure does not fail the description. The asset then has no embedding and `semanticSearch` skips it.

A safety scan that rejects an asset (`MALWARE_DETECTED` or `MALWARE_SCAN_FAILED`) does not call `maybeDescribe`. The bytes are never sent to Gemini.

`describeAsset($fileId, $ctx)` queues a `describe` job and the HTTP route returns 202. Sync mode runs it before returning.

`Filevora\Descriptions\Gemini` calls `generateContent` and `embedContent` with curl. It retries three times, waiting `retryDelayMs` between attempts. Files larger than 15 MiB are not uploaded. The describe call then sends text only. `embedDocument` is text only. Vectors are L2-normalized little-endian float32 (`pack('g*')`). Query text is prefixed with `task: search result | query: `.

Default model is `gemini-3.5-flash-lite`. Default embedding model is `gemini-embedding-2` at 768 dimensions. Override with `FILEVORA_GEMINI_MODEL`, `FILEVORA_EMBEDDING_MODEL`, and `FILEVORA_EMBEDDING_DIMENSIONS`.

A failed describe job calls `markDescriptionFailed` and does not mark the asset's `processing_state` as failed. Embedding HTTP 429 and 5xx surface as `EMBEDDING_UNAVAILABLE` (retryable). A 400–403 from Gemini is not retryable.

Tags written by a description are rows in `filevora_asset_tags` in stored mode. Lite tag storage is memory-only and is not a supported description path.

This package does not call Google AI Studio for you. The host supplies the key.
