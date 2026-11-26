# Descriptions

Descriptions and embeddings require stored mode and `FILEVORA_GEMINI_API_KEY`. Lite mode throws `DESCRIPTION_REQUIRES_DATABASE` at config time if `describeAssets` is true or a key is set, and again if `describeAsset` or `semanticSearch` is called.

`FILEVORA_DESCRIBE_ASSETS=true` asks the worker to describe after processing. Per upload, `describe: true` on the session marks the asset pending. Both still need the key.

`describeAsset($fileId, $ctx)` queues a `describe` job and the HTTP route returns 202. Sync mode runs it before returning.

`Filevora\Descriptions\Gemini` calls `generateContent` and `embedContent` with curl. It retries three times, waiting `retryDelayMs` between attempts. Files larger than 15 MiB are not uploaded. The describe call then sends text only. `embedDocument` is text only. Vectors are L2-normalized little-endian float32 (`pack('g*')`). Query text is prefixed with `task: search result | query: `.

Default model is `gemini-3.5-flash-lite`. Default embedding model is `gemini-embedding-2` at 768 dimensions. Override with `FILEVORA_GEMINI_MODEL`, `FILEVORA_EMBEDDING_MODEL`, and `FILEVORA_EMBEDDING_DIMENSIONS`.

A failed describe job calls `markDescriptionFailed` and does not mark the asset's `processing_state` as failed. Embedding HTTP 429 and 5xx surface as `EMBEDDING_UNAVAILABLE` (retryable). A 400–403 from Gemini is not retryable.

Tags written by a description are rows in `filevora_asset_tags` in stored mode. Lite tag storage is memory-only and is not a supported description path.

This package does not call Google AI Studio for you. The host supplies the key.
