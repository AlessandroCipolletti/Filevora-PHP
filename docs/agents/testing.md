# Testing

Run the suite from the package root:

```bash
composer install
composer test        # PHPUnit
composer check       # php-cs-fixer dry run, PHPStan level 5, and PHPUnit
```

The suite needs no network and no cloud account. Two kinds of test start local services when they can: Redis tests start `redis-server` when it is on `PATH`, and S3 tests start a path-style emulator (`tests/Support/s3-emulator-router.php`) with `php -S`. The PostgreSQL and MySQL stored-mode tests run only when `FILEVORA_TEST_POSTGRES_URL` or `FILEVORA_TEST_MYSQL_URL` is set, and skip otherwise. CI sets all of these. Media encoding tests include a portable `proc_open` stub test that runs everywhere plus a real `ffmpeg`/`ffprobe` video & audio preset suite that runs whenever `ffmpeg` and `ffprobe` are on `PATH`. A change to upload, delivery, HTTP, presets, config, storage, worker, or webhooks is not done until `composer check` exits 0.

## Layout

| Path | What it covers |
| --- | --- |
| [tests/TestCase.php](../../tests/TestCase.php) | Base class. `assertFileSdkCode($code, $fn)`, `tempDir()` (removed after each test), the default principal in `$ctx` |
| `tests/Unit/` | Config, MIME sniffing, tokens, ETA/FFmpeg progress parsing (`ProgressAndMediaUnitTest`), and the capability manifest |
| `tests/Feature/UploadLifecycleTest.php` | Upload, parts, checksum, idempotency, list, delivery, revoke, visibility, PDF text |
| `tests/Feature/HttpHandlerTest.php` | PSR-15 handler: health, auth, session flow, tenant from headers only |
| `tests/Feature/StoredModeTest.php` | SQLite stored mode, asset id listing, doctor |
| `tests/Feature/StreamingTest.php` | `openRange` exact bytes, streamed writes and reads of a 3 MiB object, the byte cap in `Streams::copy` |
| `tests/Feature/WorkerTest.php` | `Worker::run(once: true)` drains the filesystem queue |
| `tests/Feature/ProgressSseAndAsyncWorkerTest.php` | Detached auto-spawned background worker, cross-process `LiteStore` sync, live SSE `text/event-stream` progress & ETA, and `Accept: application/json` negotiation |
| `tests/Feature/FfmpegEncodingTest.php` | Live FFmpeg `-progress pipe:1` streaming via portable stub binary + real `ffmpeg`/`ffprobe` multi-version video (`thumbnail`, `optimized`, `hd`) and audio (`waveform`, `waveform-json`) encoding |
| `tests/Feature/WebhookTest.php` | Signed delivery, retryable 5xx, rejected 4xx, transport failure, with a fake PSR-18 client |
| `tests/Unit/ExplainAndWebhookSignatureTest.php` | `explainError` (code never changes, failing explainer ignored) and `verifyWebhookSignature` (tampering, wrong secret, stale timestamp) |
| `tests/Feature/S3StorageTest.php` | `S3Storage` over the emulator: put, get, HEAD, ranges, `openRead`/`openRange`, a 3 MiB file checksum, list, delete, multipart with presigned part URLs, presigned PUT |
| `tests/Feature/RedisQueueTest.php` | RESP queue against a real `redis-server`: push, reserve (no double claim), ack, shared progress, and a worker draining an upload |
| `tests/Feature/SqlStoreServerTest.php` | Stored mode on PostgreSQL (fresh schema per test) and MySQL, from `FILEVORA_TEST_POSTGRES_URL` / `FILEVORA_TEST_MYSQL_URL`. Skipped when the URL is unset |
| `tests/Support/` | `S3EmulatorServer`, `RedisServer`, and the S3 emulator router. Test-only |
| `tests/Feature/CliTest.php` | `bin/filevora` version, help, capabilities, config validate, doctor |
| [phpunit.xml.dist](../../phpunit.xml.dist) | Suites and bootstrap |

Test helpers are in [src/Testing/TestFiles.php](../../src/Testing/TestFiles.php). Composer loads them only for development (`autoload-dev.files`). A production consumer does not get them.

```php
use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

$files = createTestFiles();
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
$uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $ctx, ['preset' => 'thumbnail']);
```

`createTestFiles()` sets `env` to `test`, filesystem storage in a new temp directory, `processing.mode` to `sync`, `spawn` to `never`, and the test signing secret. It passes an explicit env array, so the developer's `FILEVORA_DATABASE_URL` cannot switch the instance into stored mode.

`processing.mode = sync` outside `env = test` throws `INVALID_CONFIG`. Do not use sync in production examples.

`samplePng()` is a small truecolor PNG. `thumbnail` keeps the original and adds a WebP variant named `thumbnail`. `samplePdf()` is a one-page PDF whose text is `Hello Filevora`. `pdf-text` adds a JSON variant named `text`.

Chunk size cannot be below 65536. A multipart test sets `upload.chunkBytes` to 65536 and uses a payload larger than that.

## Capability traceability

Every test that asserts a `tested` capability carries an attribute such as `#[Group('cap:delivery-hmac')]`. `Unit/CapabilityManifestTest` checks two things:

- every feature with status `tested` in [capabilities.json](capabilities.json) has at least one `cap:<name>` group in the tests;
- every `cap:<name>` group in the tests names a feature in the manifest.

This check confirms the link, not the behaviour. The named tests still have to pass.

To add a capability:

1. Write the test with the `#[Group('cap:<name>')]` attribute.
2. Run `composer test`.
3. Only then change the status to `tested` in `capabilities.json`.

## Assertions

Assert error codes with `assertFileSdkCode('CODE', fn () => ...)`. Do not match exception messages when the code is enough.

There is no progress assertion helper. Call `processingSnapshot` or `get` and read `processingState`.

## What is not tested

- Gemini descriptions and semantic search: they need a Gemini key and a network. The code is `implemented`, not `tested`.
- Real AWS S3, Cloudflare R2, and MinIO: the S3 tests use the local emulator, which does not check SigV4 signatures. The emulator covers the request shapes the code sends. It does not prove compatibility with a real provider.
- PostgreSQL and MySQL stored mode: the tests exist but are skipped locally unless a URL is set. `stored-postgres` and `stored-mysql` stay `implemented` until CI runs them green.
- LibreOffice (`soffice`), Poppler (`pdftoppm`), and `qpdf`: not required in the test suite (`office-pdf`, `pdf-pages`, and PDF merge/split are `implemented`). Video and audio FFmpeg presets are `tested` (`FfmpegEncodingTest`).
- ClamAV: `implemented` only.

## Continuous integration

[.github/workflows/ci.yml](../../.github/workflows/ci.yml) runs `composer validate`, `composer cs`, `composer stan`, and `composer test` on PHP 8.2 to 8.5. The workflow file has not been executed from this checkout. Confirm it on a real runner before you say CI passes.
