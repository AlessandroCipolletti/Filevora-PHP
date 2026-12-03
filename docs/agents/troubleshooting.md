# Troubleshooting

Match the `code` on `FileSdkError`, then the message. Do not retry a code whose catalog `retryable` is false.

| What you see | What to change |
| --- | --- |
| `INVALID_CONFIG` and thumbnail width | Only 320 or 480 |
| `INVALID_CONFIG` and `processing.mode "sync"` | Set `env` to `test`, or use `worker` and run `php bin/filevora worker` |
| `INVALID_CONFIG` and stored mode | Set `FILEVORA_DATABASE_URL` or force `metadata.mode` to `lite` |
| `UNSAFE_PRODUCTION_CONFIG` | Set `FILES_SINGLE_HOST_ACK=true` for one machine with filesystem or SQLite. Use S3 and Postgres when more than one machine writes |
| `FEATURE_NOT_AVAILABLE` | Stay on `provider: embedded`. Managed and hybrid are not in this package |
| `FEATURE_REQUIRES_STORED_MODE` | `GET /assets` and `migrate` need a database. `GET /files` works in lite |
| `DESCRIPTION_REQUIRES_DATABASE` | Descriptions and semantic search need stored mode |
| `DESCRIPTION_NOT_CONFIGURED` | Set `FILEVORA_GEMINI_API_KEY` |
| `LIST_QUERY_INVALID` | The message names the field. Tag and `q` filters also throw this until stored mode and a Gemini key are set, and then they still do not filter. See [list.md](list.md) |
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
| Worker does nothing | `REDIS_URL` unset uses `{storageRoot}/.filevora/jobs`. Start `php bin/filevora worker` against the same storage root |
| Import looks unfinished | `createFromUrl` returns the pre-download record. `get` the id again after the import job |

`php bin/filevora config validate --json` shows the resolved config with secrets redacted. `php bin/filevora doctor --json` checks storage and, in stored mode, the database.
