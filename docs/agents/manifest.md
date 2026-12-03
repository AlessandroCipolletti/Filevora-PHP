# Manifest and MCP

`php bin/filevora capabilities --json` and `php bin/filevora manifest --json` print the same document:

- `name`: `filevora`
- `version`: `Filevora\Support::VERSION` (`0.1.0`)
- `language`: `php`
- `routes`: `Filevora\Http\Handler::routes()` (`method`, `path`, `name`, `operation`)
- `errors`: the keys of `Catalog::CODES`
- `presets`: `Presets::BUILT_IN_NAMES`

This is the route and error inventory. It is not [capabilities.json](capabilities.json). That file is the status an agent must read before promising a feature (`tested`, `implemented`, `partial`, `unsupported`).

`php bin/filevora mcp` reads one JSON-RPC message per line on stdin and writes one line on stdout. Methods: `initialize`, `tools/list`, `tools/call`. Tools: `manifest_lookup` (version and error codes), `validate_config` (redacted resolved config), `doctor`, `list_files` (validates a `GET /files` query and returns it; it does not open the database), and `semantic_search_assets` (live search; `tenantId` and `query` are required). A tool error is `isError: true` with `CODE: message`.
