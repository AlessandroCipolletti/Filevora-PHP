# Webhooks

Events: `upload.completed`, `processing.completed`, `processing.failed`, `transform.completed`.

A global target is `FILEVORA_WEBHOOK_URL` plus `FILEVORA_WEBHOOK_SECRET`. A single upload may pass `webhook: {url, secret}` on `createUploadSession`. Missing url or secret throws `WEBHOOK_REJECTED`. The secret is stored in metadata and removed from `get()` records.

## Signature

Headers:

- `x-filevora-event`
- `x-filevora-timestamp` (unix seconds)
- `x-filevora-signature` (`sha256=` plus hex HMAC-SHA256 of `{timestamp}.{rawBody}`)

Verify with `Filevora\Security\Tokens::verifyWebhook($secret, $rawBody, $timestamp, $signature, $toleranceSeconds = 300)`. It returns false when the timestamp is missing, non-numeric, outside the tolerance, or the HMAC differs. Compare using the raw body, not a re-encoded array.

## Target checks

Loopback hosts `localhost`, `127.0.0.1`, and `::1` are allowed only when `webhooks.allowLoopback` is true (the default outside production). Production non-loopback targets must be `https`. Other hosts go through `Remote::assertUrl` with private addresses blocked. A rejected target is `WEBHOOK_REJECTED`.

The poster uses curl, follows no redirects, and times out at 20 seconds. HTTP 429 and 5xx throw `STORAGE_UNAVAILABLE` and are retryable. HTTP 300–499 throw `WEBHOOK_REJECTED`. In sync mode, webhook job failures are swallowed so the upload can still finish. In worker mode, a failed webhook job retries when the error is retryable.

The worker posts JSON. Do not expect a BullMQ job id in the signature.
