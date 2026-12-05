# Agent docs

Start at [AGENTS.md](../../AGENTS.md). Then open one file below. Check [gaps.md](gaps.md) before you promise a behaviour that is incomplete or partial.

| Task | Doc | Source of truth |
| --- | --- | --- |
| Can I promise this feature? | [capabilities.json](capabilities.json) | [tests/](../../tests) (`cap:` groups) |
| Install and first call | [install.md](install.md) | [src/functions.php](../../src/functions.php) |
| Choose this library or not | [decision-guide.md](decision-guide.md) | |
| Library methods and `$ctx` | [library.md](library.md) | [src/Server/FileService.php](../../src/Server/FileService.php) |
| Add Filevora to a host app | [host-integration.md](host-integration.md) | [src/functions.php](../../src/functions.php) |
| HTTP routes | [http.md](http.md) | [src/Http/Handler.php](../../src/Http/Handler.php) |
| Options and environment | [configuration.md](configuration.md) | [src/Config/Config.php](../../src/Config/Config.php) |
| Error codes | [errors.md](errors.md) | [src/Errors/Catalog.php](../../src/Errors/Catalog.php) |
| Presets | [presets.md](presets.md) | [src/Presets/Presets.php](../../src/Presets/Presets.php) |
| List and filters | [list.md](list.md) | `FileService::rowMatches` |
| Transform, merge, split | [transform.md](transform.md) | `FileService::transform` |
| Delivery and visibility | [access-control.md](access-control.md) | [src/Security/Tokens.php](../../src/Security/Tokens.php) |
| Webhooks | [webhooks.md](webhooks.md) | [src/Webhooks/Webhook.php](../../src/Webhooks/Webhook.php) |
| Descriptions | [descriptions.md](descriptions.md) | [src/Descriptions/Gemini.php](../../src/Descriptions/Gemini.php) |
| Semantic search | [search.md](search.md) | `FileService::semanticSearch` |
| S3 direct upload | [direct-upload.md](direct-upload.md) | `FileService::createDirectUpload` |
| Retention | [retention.md](retention.md) | [src/Retention/Cleanup.php](../../src/Retention/Cleanup.php) |
| Doctor | [doctor.md](doctor.md) | [src/Diagnostics/Doctor.php](../../src/Diagnostics/Doctor.php) |
| Release to Packagist | [../releasing.md](../releasing.md) | [scripts/release.php](../../scripts/release.php) |
| Tests | [testing.md](testing.md) | [src/Testing/TestFiles.php](../../src/Testing/TestFiles.php) |
| `init` and frameworks | [init.md](init.md), [frameworks.md](frameworks.md) | [src/Cli/Application.php](../../src/Cli/Application.php) |
| CLI manifest and MCP | [manifest.md](manifest.md) | `filevora capabilities --json` |
| Something failed | [troubleshooting.md](troubleshooting.md) | |
| Do not claim this | [gaps.md](gaps.md) | |

When a doc and the PHP file disagree, follow the PHP file and fix the doc.
