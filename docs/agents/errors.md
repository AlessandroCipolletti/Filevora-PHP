# Errors

Throw and catch `Filevora\Errors\FileSdkError`. Construct with `Filevora\fail($code, ['message' => '...', 'context' => [...]])`. Unknown codes still throw, with HTTP 500 and category `internal`.

`$error->code` is the stable string. `$error->httpStatus`, `$error->category`, `$error->retryable`, and `$error->requestId` are the other public fields. `jsonSerialize()` is the response body: `code`, `message`, `category`, `retryable`, `requestId`, optional `context`, optional `resolution`. Context values pass through `redactValue`. There is no stack in the JSON.

Do not invent a code. The catalog is [src/Errors/Catalog.php](../../src/Errors/Catalog.php). HTTP status, category, retryable, default message:

| Code | HTTP | Category | Retry | When |
| --- | --- | --- | --- | --- |
| `UNAUTHORIZED` | 401 | auth | no | No principal |
| `FORBIDDEN` | 403 | auth | no | `authorize` returned false, or public files are disabled |
| `NOT_FOUND` | 404 | internal | no | Session or other missing row in this tenant |
| `ASSET_NOT_FOUND` | 404 | storage | no | The id is missing from `filevora_assets` for this tenant. Redis is not an asset registry |
| `QUOTA_EXCEEDED` | 429 | quota | no | Tenant quota on session create |
| `FILE_TOO_LARGE` | 413 | upload | no | Over `maxFileBytes` or over 10000 parts |
| `UNSUPPORTED_MIME` | 415 | upload | no | MIME not on the allow-list |
| `MIME_MISMATCH` | 415 | upload | no | Declared type incompatible with sniffed bytes |
| `UPLOAD_SESSION_EXPIRED` | 410 | upload | no | Aborted, expired, or past `expires_at` on write/complete |
| `UPLOAD_PART_MISSING` | 409 | upload | yes | Part number or etag missing |
| `UPLOAD_SIZE_MISMATCH` | 422 | upload | no | Part or total size differs |
| `CHECKSUM_MISMATCH` | 422 | upload | no | Bad digest, or digest does not match the bytes |
| `IDEMPOTENCY_CONFLICT` | 409 | upload | no | Same key, different bytes, MIME, or filename |
| `STORAGE_UNAVAILABLE` | 503 | storage | yes | Storage or webhook transport failure |
| `INVALID_STORAGE_KEY` | 400 | storage | no | Key failed `Keys::assertSafe` |
| `WORKER_NOT_RUNNING` | 503 | processing | yes | Reserved |
| `WORKER_UNSUPPORTED_RUNTIME` | 501 | processing | no | Reserved |
| `FFMPEG_NOT_FOUND` | 501 | processing | no | ffmpeg or ffprobe missing for a video or audio job |
| `FFMPEG_FAILED` | 422 | processing | no | ffmpeg exited non-zero |
| `PROCESSING_TIMEOUT` | 504 | processing | yes | Job exceeded `timeoutSeconds` |
| `PDF_ENCRYPTED` | 422 | processing | no | PDF contains `/Encrypt` |
| `OCR_NOT_CONFIGURED` | 422 | processing | no | Reserved. Text extraction does not call OCR |
| `SCHEMA_VALIDATION_FAILED` | 422 | processing | no | CSV schema |
| `PROCESSOR_UNAVAILABLE` | 501 | processing | no | GD/WebP, qpdf, pdftoppm, or soffice missing |
| `TRANSFORM_REJECTED` | 400 | processing | no | Bad transform, merge, or split input |
| `INVALID_RECIPE` | 400 | processing | no | Unknown job type, pixel cap, or video too long |
| `JOB_VERSION_UNSUPPORTED` | 409 | processing | no | `schemaVersion` greater than 1, except describe, retention, webhook, and `test.hold` |
| `CANCELLED` | 409 | processing | no | Job cancelled |
| `FEATURE_NOT_AVAILABLE` | 501 | config | no | Managed provider, managed storage, or cloud processing. Use your own database, Redis, and S3 |
| `FEATURE_REQUIRES_STORED_MODE` | 400 | config | no | The call needs the host database. Set `FILEVORA_DATABASE_URL` |
| `INVALID_CONFIG` | 500 | config | no | Bad options, missing database, Redis, or bucket, missing upload fields, bad range |
| `UNSAFE_PRODUCTION_CONFIG` | 500 | config | no | Production SQLite without `singleHostAcknowledged`. Object storage is S3 |
| `RETENTION_POLICY_UNSAFE` | 400 | config | no | Retention on without an age or unused rule |
| `LIST_QUERY_INVALID` | 400 | config | no | Bad list parameter |
| `DESCRIPTION_FAILED` | 500 | processing | no | Progress and webhook `description.errorCode` when a description ends `failed`. Never thrown. The asset stays `ready` |
| `DESCRIPTION_NOT_CONFIGURED` | 422 | config | no | No `FILEVORA_GEMINI_API_KEY` |
| `DESCRIPTION_REQUIRES_DATABASE` | 422 | config | no | Descriptions are stored in the host database. Set `FILEVORA_DATABASE_URL` |
| `SEMANTIC_SEARCH_QUERY_INVALID` | 400 | config | no | Bad search field |
| `EMBEDDING_UNAVAILABLE` | 503 | processing | yes | Gemini embedding failed |
| `WEBHOOK_REJECTED` | 400 | config | no | Target or per-upload webhook rejected |
| `MALWARE_DETECTED` | 422 | upload | no | Scanner reported an infection |
| `MALWARE_SCAN_FAILED` | 503 | upload | yes | Scanner threw |
| `REMOTE_URL_SCHEME` | 400 | upload | no | Not http or https |
| `REMOTE_URL_CREDENTIALS` | 400 | upload | no | Userinfo in the URL |
| `REMOTE_URL_PORT` | 400 | upload | no | Port not in `remote.allowedPorts` (default 80 and 443) |
| `REMOTE_URL_HOST` | 400 | upload | no | Host not allowed |
| `REMOTE_URL_BLOCKED` | 400 | upload | no | Private, link-local, multicast, or metadata address |
| `REMOTE_URL_REDIRECT` | 400 | upload | no | Redirect failed the same checks |
| `REMOTE_URL_TIMEOUT` | 504 | upload | yes | Download timed out |
| `DELIVERY_MALFORMED` | 403 | auth | no | Token shape |
| `DELIVERY_BAD_SIGNATURE` | 403 | auth | no | HMAC mismatch |
| `DELIVERY_EXPIRED` | 403 | auth | no | `exp` in the past |
| `DELIVERY_REVOKED` | 403 | auth | no | `url_salt` mismatch |
| `DELIVERY_IP_DENIED` | 403 | auth | no | Token `ip` differs |
| `DELIVERY_PRIVATE` | 403 | auth | no | `/public` on a private or missing asset |
| `DELIVERY_NOT_FOUND` | 403 | auth | no | Asset or version missing for a token |

Retry only when `retryable` is true. A 4xx delivery or config error is not a retry.
