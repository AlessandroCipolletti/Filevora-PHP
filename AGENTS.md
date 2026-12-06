# Agents working with Filevora for PHP

This repository is the PHP SDK. Read this file first. Then open only the doc for the task you are doing. Limits and incomplete areas that are easy to over-claim are listed in [docs/agents/gaps.md](docs/agents/gaps.md).

There is no Filevora account, API key, billing, dashboard, or hosted control plane in this package. `provider: "managed"` and `provider: "hybrid"` throw `FEATURE_NOT_AVAILABLE`. Do not add those.

An agent integrating Filevora into another application starts at [llms.txt](llms.txt) and [docs/agents/host-integration.md](docs/agents/host-integration.md). This file is for changing the SDK itself.

## Read order

1. [docs/agents/capabilities.json](docs/agents/capabilities.json) before you tell a user a feature works. `tested` means a PHPUnit test with `#[Group('cap:<name>')]` asserts it. `implemented` means the code path exists and no test asserts it. `partial` means the code is incomplete. `unsupported` means do not offer it.
2. For a host app: [docs/agents/host-integration.md](docs/agents/host-integration.md). For any other task: the matching file under [docs/agents/](docs/agents/README.md).
3. The PHP file named in that doc. The source wins over this prose when they disagree.

## Requirements and commands

PHP 8.2 or newer. Composer is required: the package depends on `guzzlehttp/psr7` and the PSR interfaces. Run these from the package root:

```bash
composer install
composer test                 # PHPUnit: tests/Unit and tests/Feature
composer stan                 # PHPStan level 5 over src/
composer cs                   # php-cs-fixer dry run (@PSR12 and project rules)
composer check                # cs + stan + test. Run this before you say a change works
composer release:dry -- patch # release rehearsal. Maintainers only: see docs/releasing.md
php bin/filevora --help
php bin/filevora --version
php bin/filevora doctor --json
php bin/filevora config validate --json
php bin/filevora capabilities --json
```

**Preferred way to run tests: Docker.** Nothing needs to be installed on the host except Docker. `composer docker:test` (or `docker compose run --rm --build tests`) builds a PHP image with ffmpeg, poppler, and qpdf and starts Postgres, Redis, and MySQL. In that stack (`FILEVORA_TEST_PROFILE=full`) every test runs with stored metadata on PostgreSQL (one schema per test instance), the Redis queue, and the S3 emulator. `composer docker:check` runs `composer check` inside the stack. `composer docker:down` removes the containers and volumes. Docker commands need access to the Docker socket. A sandboxed agent shell may need to lift its sandbox for them.

`composer test` on the host (no Docker) uses the same shape: a SQLite file per instance, Redis, and the S3 emulator. Redis comes from `redis-server` on `PATH`, or from `REDIS_URL` when that server answers `PING`. The suite fails with a clear message when Redis or the emulator cannot start. PostgreSQL and MySQL tests still skip unless `FILEVORA_TEST_POSTGRES_URL` or `FILEVORA_TEST_MYSQL_URL` is set. Media encoding tests cover both a portable `proc_open` stub and real `ffmpeg`/`ffprobe` presets when installed on `PATH`. There is no lite fallback. Run `composer check` in Docker before you say a change works.

Do not start `php bin/filevora worker` unless the user asked for a long-running worker. It loops until the process is killed. `php bin/filevora worker --once` drains the queue and exits (`--max-jobs=N` and `--max-idle-ms=M` also bound execution).

`php bin/filevora init` writes files into the working directory. Do not run it unless the user asked for those files.

## How to call the library

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;
use function Filevora\isFileSdkError;

$files = createFiles([
    'metadata' => ['url' => getenv('FILEVORA_DATABASE_URL') ?: 'sqlite://./.files/filevora.sqlite'],
    'queue' => ['redisUrl' => getenv('REDIS_URL') ?: 'redis://127.0.0.1:6379'],
    'storage' => [
        'driver' => 's3',
        'root' => './.files/objects',
        's3' => [
            'bucket' => getenv('FILES_S3_BUCKET') ?: 'filevora',
            'region' => 'us-east-1',
            'endpoint' => getenv('FILES_S3_ENDPOINT') ?: 'http://127.0.0.1:9000',
            'forcePathStyle' => true,
        ],
    ],
]);

$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
```

`createFiles($options, $env, $logger, $http)` validates immediately and does not open storage until the first file operation. Pass `$env` as an array in tests so the developer's process environment is ignored. `null` uses `getenv` / `$_ENV` / `$_SERVER`. This package does not read `.env` files. `$logger` is any PSR-3 logger (default `NullLogger`). `$http` is any PSR-18 client, used for Gemini, webhooks, and remote import (default: a cURL client).

The HTTP adapter is PSR-15. `createFilesHandler([...])->handle(ServerRequestInterface): ResponseInterface`. Plain PHP can call `$handler->serveGlobals()`. Bodies are PSR-7 streams. Uploaded parts are streamed, not held in memory.

Every read and write takes `$ctx`. The host authenticates. Filevora does not. `ownerId` and `tenantId` in an HTTP body are ignored. Take the tenant from `authenticate`, never from the JSON body.

Failures throw `Filevora\Errors\FileSdkError`. Read `$error->code`. Stable codes and HTTP statuses are in [src/Errors/Catalog.php](src/Errors/Catalog.php) and [docs/agents/errors.md](docs/agents/errors.md). Do not invent a code. `$error->jsonSerialize()` is the HTTP body (flat: `code`, `message`, `category`, `retryable`, `requestId`). It has no stack trace.

Storage methods that return bytes return PSR-7 streams: `openRead($key)` and `openRange($key, $start, $length)` (an exact-length stream). `getObject()` and `getObjectRange()` return strings. Do not use them for large files.

## Layout

| Path | What an agent edits or reads |
| --- | --- |
| [src/functions.php](src/functions.php) | `createFiles`, `fail`, `isFileSdkError`, `redactConfig`, `Http\createFilesHandler`, `Client\createUploadClient` |
| [src/Server/FileService.php](src/Server/FileService.php) | Public library methods |
| [src/Http/Handler.php](src/Http/Handler.php) | PSR-15 routes, status codes, auth order, SSE / JSON progress negotiation |
| [src/Http/SseStream.php](src/Http/SseStream.php) | Unbuffered PSR-7 `text/event-stream` stream over `watchProgress` |
| [src/Http/CurlClient.php](src/Http/CurlClient.php) | Default PSR-18 client (cURL) |
| [src/Http/Emitter.php](src/Http/Emitter.php) | Writes a PSR-7 response to PHP's output (flushes SSE frames immediately) |
| [src/Progress/Estimate.php](src/Progress/Estimate.php) | Live ETA calculation (`remainingMs`) and detailed progress rules |
| [src/Storage/](src/Storage) | `Storage` interface, S3 backend, `Streams::copy` |
| [src/Config/Config.php](src/Config/Config.php) | Option and environment resolution |
| [src/Errors/Catalog.php](src/Errors/Catalog.php) | Error catalog |
| [src/Presets/Presets.php](src/Presets/Presets.php) | Built-in preset names and operations |
| [src/Worker/Pipeline.php](src/Worker/Pipeline.php) | What a job actually does |
| [src/Worker/Queue.php](src/Worker/Queue.php) | Redis list (RESP over a socket, AUTH and SELECT) |
| [src/Worker/Worker.php](src/Worker/Worker.php) | Worker loop: `run(maxJobs, once, idleMs)` |
| [src/Model/](src/Model) | Typed value objects and enums: `Principal`, `Job`, `Visibility`, `UploadState`, `ProcessingState`, `JobState` |
| [src/Cli/Application.php](src/Cli/Application.php) | `bin/filevora` commands |
| [tests/](tests) | PHPUnit suites (`tests/Unit`, `tests/Feature`) and `TestCase` |
| [phpunit.xml.dist](phpunit.xml.dist) | PHPUnit configuration |
| [.php-cs-fixer.dist.php](.php-cs-fixer.dist.php) | Code style rules |
| [scripts/release.php](scripts/release.php) | `composer release`: checks, version bump, tag, push, Packagist. Never run it unless the user asked for a release |
| [.github/workflows/ci.yml](.github/workflows/ci.yml) | CI matrix PHP 8.2 to 8.5: cs, stan, test |
| [docs/agents/](docs/agents/README.md) | Task docs |

Composer autoload is PSR-4 `Filevora\` → `src/` plus the file [src/functions.php](src/functions.php). Dev autoload maps `Filevora\Tests\` → `tests/` and loads [src/Testing/TestFiles.php](src/Testing/TestFiles.php), so tests can call `createTestFiles()`, `samplePng()`, `samplePdf()`, and `uploadBytes()`. Production code does not load those helpers.

## Rules that keep the SDK safe

- Do not trust `ownerId` or `tenantId` from a request body.
- Do not log signing secrets, S3 keys, database URLs, or webhook secrets. Use `redactConfig()` or `Support::redactValue()`.
- Do not pass user strings to a shell. Processors use `proc_open` argument arrays.
- Do not download ffmpeg, poppler, LibreOffice, or qpdf from this package.
- Do not mark a capability `tested` in [docs/agents/capabilities.json](docs/agents/capabilities.json) unless a test with the matching `#[Group('cap:<name>')]` asserts it. `CapabilityManifestTest` enforces the link in both directions.
- Do not describe a `partial` or `unsupported` capability as done. Say what the code does today and name the file.
- Preset and transform operations come from the preset catalog or a fixed `op` string. Do not accept a raw ffmpeg argument string.
- `processing.mode = sync` is rejected unless `env` is `test`. Production uploads need `php bin/filevora worker`.
- Queue driver in the resolved config is the string `bullmq`. The worker uses Filevora Redis list keys, not a BullMQ key layout. See [docs/agents/gaps.md](docs/agents/gaps.md).

## Changing this repository

Match the existing method names, error codes, object-key shape, HMAC token shape, and HTTP paths. A behavior change needs a test in `tests/Unit` or `tests/Feature` and an update to the agent doc and `capabilities.json` status.

Run `composer check` before you say the change works. Do not commit unless the user asks.

Known static-analysis debt: PHPStan runs at level 5 with no baseline. Level 6 reports `missingType.iterableValue` on array docblocks, and `FileSdkError::$code` must stay untyped because PHP 8.5 forbids a typed redeclaration of `Exception::$code`. Do not add blanket ignores to hide these.
