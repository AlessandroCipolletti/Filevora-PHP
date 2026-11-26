# Agents working with Filevora for PHP

This repository is the PHP SDK. Read this file first. Then open only the doc for the task you are doing. Do not read the TypeScript repository and assume this package behaves the same way. Differences that will make an answer wrong are listed in [docs/agents/gaps.md](docs/agents/gaps.md).

There is no Filevora account, API key, billing, dashboard, or hosted control plane in this package. `provider: "managed"` and `provider: "hybrid"` throw `FEATURE_NOT_AVAILABLE`. Do not add those.

## Read order

1. [docs/agents/capabilities.json](docs/agents/capabilities.json) before you tell a user a feature works. `tested` means `php tests/run.php` asserts it. `implemented` means the code path exists and is not in that suite. `partial` means the code is incomplete. `unsupported` means do not offer it.
2. The task doc under `docs/agents/`. The index is [docs/agents/README.md](docs/agents/README.md).
3. The PHP file named in that doc. The source wins over this prose when they disagree.

## Commands

From this directory. PHP 8.2 or newer. Composer is optional.

```bash
php tests/run.php
php bin/filevora --help
php bin/filevora --version
php bin/filevora doctor --json
php bin/filevora config validate --json
php bin/filevora capabilities --json
```

`php tests/run.php` does not need Redis, S3, Postgres, MySQL, ffmpeg, or a network. It uses a temporary directory, lite metadata, and `processing.mode = sync`.

Do not start `php bin/filevora worker` unless the user asked for a long-running worker. It loops until the process is killed.

`php bin/filevora init` writes files into the working directory. Do not run it unless the user asked for those files.

## How to call the library

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;
use function Filevora\isFileSdkError;

$files = createFiles([
    'storage' => ['driver' => 'filesystem', 'root' => './.files/objects'],
]);

$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
```

Every read and write takes `$ctx`. The host authenticates. Filevora does not. `ownerId` and `tenantId` in an HTTP body are ignored. Take the tenant from `authenticate`, never from the JSON body.

Failures throw `Filevora\Errors\FileSdkError`. Read `$error->code`. Stable codes and HTTP statuses are in [src/Errors/Catalog.php](src/Errors/Catalog.php) and [docs/agents/errors.md](docs/agents/errors.md). Do not invent a code. `$error->jsonSerialize()` is the HTTP body. It has no stack trace.

`createFiles($options, $env)` validates immediately and does not open storage until the first file operation. Pass `$env` as an array in tests so the developer's process environment is ignored. `null` uses `getenv` / `$_ENV` / `$_SERVER`. This package does not read `.env` files.

## Layout

| Path | What an agent edits or reads |
| --- | --- |
| [src/functions.php](src/functions.php) | `createFiles`, `fail`, `isFileSdkError`, `redactConfig`, `createFilesHandler`, `createUploadClient` |
| [src/Server/FileService.php](src/Server/FileService.php) | Public library methods |
| [src/Http/Handler.php](src/Http/Handler.php) | Routes, status codes, auth order |
| [src/Config/Config.php](src/Config/Config.php) | Option and environment resolution |
| [src/Errors/Catalog.php](src/Errors/Catalog.php) | Error catalog |
| [src/Presets/Presets.php](src/Presets/Presets.php) | Built-in preset names and operations |
| [src/Worker/Pipeline.php](src/Worker/Pipeline.php) | What a job actually does |
| [src/Worker/Queue.php](src/Worker/Queue.php) | Redis list or filesystem queue |
| [src/Cli/Application.php](src/Cli/Application.php) | `bin/filevora` commands |
| [tests/run.php](tests/run.php) | The assertions you may call `tested` |
| [docs/agents/](docs/agents/README.md) | Task docs |

Composer autoload is PSR-4 `Filevora\` → `src/` plus the file [src/functions.php](src/functions.php). Classes load themselves. Test helpers in [src/Testing/TestFiles.php](src/Testing/TestFiles.php) are functions, so a test must `require` that file. `use function` does not load it.

## Rules that keep the SDK safe

- Do not trust `ownerId` or `tenantId` from a request body.
- Do not log signing secrets, S3 keys, database URLs, or webhook secrets. Use `redactConfig()`.
- Do not pass user strings to a shell. Processors use `proc_open` argument arrays.
- Do not download ffmpeg, poppler, LibreOffice, or qpdf from this package.
- Do not mark a capability `tested` in [docs/agents/capabilities.json](docs/agents/capabilities.json) unless [tests/run.php](tests/run.php) asserts it.
- Do not describe a `partial` or `unsupported` capability as done. Say what the code does today and name the file.
- Preset and transform operations come from the preset catalog or a fixed `op` string. Do not accept a raw ffmpeg argument string.
- `processing.mode = sync` is rejected unless `env` is `test`. Production uploads need `php bin/filevora worker`.
- Queue driver in the resolved config is the string `bullmq` for parity with the TypeScript package. The PHP worker does not read BullMQ keys. See [docs/agents/gaps.md](docs/agents/gaps.md).

## Changing this repository

Match the existing method names, error codes, object-key shape, HMAC token shape, and HTTP paths. A behavior change needs a test in [tests/run.php](tests/run.php) and an update to the agent doc and `capabilities.json` status.

Run `php tests/run.php` before you say the change works. Do not commit unless the user asks.
