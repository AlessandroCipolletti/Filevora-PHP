# Troubleshooting

Match the `code` on `FileSdkError`, then the message. Do not retry a code whose catalog `retryable` is false.

| What you see | What to change |
| --- | --- |
| `INVALID_CONFIG` and thumbnail width | Only 320 or 480 |
| `INVALID_CONFIG` and `processing.mode "sync"` | Set `env` to `test`, or use `worker` and run `php bin/filevora worker` |
| `INVALID_CONFIG` and database, Redis, or bucket | Set `FILEVORA_DATABASE_URL`, `REDIS_URL`, and `FILES_S3_BUCKET` with `storage.driver` `s3` |
| `UNSAFE_PRODUCTION_CONFIG` | Set `FILES_SINGLE_HOST_ACK=true` for production SQLite. Use Postgres when more than one machine writes. Object storage is S3 |
| `FEATURE_NOT_AVAILABLE` | Stay on `provider: embedded`. Managed and hybrid are not in this package. Use your own database, Redis, and S3 |
| `FEATURE_REQUIRES_STORED_MODE` | The host database is required. Set `FILEVORA_DATABASE_URL` and run `php bin/filevora migrate` |
| `DESCRIPTION_REQUIRES_DATABASE` | Descriptions are rows in the host database. Set `FILEVORA_DATABASE_URL` |
| `DESCRIPTION_NOT_CONFIGURED` | Set `FILEVORA_GEMINI_API_KEY` |
| `LIST_QUERY_INVALID` | The message names the field. See [list.md](list.md) |
| `UNSUPPORTED_MIME` / `MIME_MISMATCH` | Declare a type in `Mime::DEFAULT_TYPES` that matches the first 64 bytes |
| `CHECKSUM_MISMATCH` | Send 64 hex characters, or omit `checksum` |
| `UPLOAD_SIZE_MISMATCH` | Each part except the last is exactly `partSize`. The last is the remainder |
| `UPLOAD_PART_MISSING` | Write every part number from 1 through `partCount` before complete |
| `IDEMPOTENCY_CONFLICT` | Reuse the key only with the same bytes, MIME, and filename |
| `FORBIDDEN` on visibility | Set `FILES_ALLOW_PUBLIC_FILES=true` before `visibility: public` |
| `DELIVERY_REVOKED` | The asset salt changed. Sign a new URL |
| `DELIVERY_BAD_SIGNATURE` | The signer secret is not in the verifier's secret list |
| `PROCESSOR_UNAVAILABLE` | Install GD with WebP, or Imagick, or the named binary (`pdftoppm`, `qpdf`, `soffice`) |
| `FFMPEG_NOT_FOUND` | Install ffmpeg and ffprobe or set `FILES_FFMPEG_PATH` and `FILES_FFPROBE_PATH` |
| `PDF_ENCRYPTED` | The file contains `/Encrypt`. There is no password argument |
| `STORAGE_UNAVAILABLE` | S3 or the webhook endpoint failed. Retry only when `retryable` is true |
| `WEBHOOK_REJECTED` | Production targets must be `https` unless they are loopback and `allowLoopback` is true |
| Doctor `ok: false` | Read `checks[]` where `required` is true and `status` is not `pass`. Warnings are not the cause |
| Worker does nothing | Start `php bin/filevora worker` with the same `REDIS_URL` the API uses |
| Import looks unfinished | `createFromUrl` returns the pre-download record. `get` the id again after the import job |

`php bin/filevora config validate --json` shows the resolved config with secrets redacted. `php bin/filevora doctor --json` checks S3, Redis, and the database.
