# Webhooks

Events: `upload.completed`, `processing.completed`, `processing.failed`, `transform.completed`, `description.completed`, `description.failed`.

`description.completed` and `description.failed` fire when an asset's description reaches its final state (see [descriptions.md](descriptions.md)). The body is the progress snapshot with its `description` block. A failed description never changes the processing state, so `processing.completed` is still the processing event.

A global target is `FILEVORA_WEBHOOK_URL` plus `FILEVORA_WEBHOOK_SECRET`. A single upload may pass `webhook: {url, secret}` on `createUploadSession`. Missing url or secret throws `WEBHOOK_REJECTED`. The secret is stored in metadata and removed from `get()` records.

## Signature

Headers:

- `x-filevora-event`
- `x-filevora-timestamp` (unix seconds)
- `x-filevora-signature` (`sha256=` plus hex HMAC-SHA256 of `{timestamp}.{rawBody}`)

Verify with the library function `Filevora\verifyWebhookSignature(['secret' => ..., 'body' => $rawBody, 'timestamp' => $timestampHeader, 'signature' => $signatureHeader, 'toleranceSeconds' => 300])`. Optional `nowSeconds` pins the clock for tests. It delegates to `Filevora\Security\Tokens::verifyWebhook`. It returns false when the secret is empty, the timestamp is missing or non-numeric, the timestamp is outside the tolerance, or the HMAC differs. Pass the raw body, not a re-encoded array.

## Target checks

Loopback hosts `localhost`, `127.0.0.1`, and `::1` are allowed only when `webhooks.allowLoopback` is true (the default outside production). Production non-loopback targets must be `https`. Other hosts go through `Remote::assertUrl` with private addresses blocked. A rejected target is `WEBHOOK_REJECTED`.

The poster uses curl, follows no redirects, and times out at 20 seconds. HTTP 429 and 5xx throw `STORAGE_UNAVAILABLE` and are retryable. HTTP 300–499 throw `WEBHOOK_REJECTED`. In sync mode, webhook job failures are swallowed so the upload can still finish. In worker mode, a failed webhook job retries when the error is retryable.

The worker posts JSON. The signature covers the body, not a queue job id.
