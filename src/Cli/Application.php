<?php

declare(strict_types=1);

namespace Filevora\Cli;

use Filevora\Config\Config;

use function Filevora\createFiles;

use Filevora\Errors\Catalog;
use Filevora\Errors\FileSdkError;
use Filevora\Http\Handler;
use Filevora\Server\ListQuery;
use Filevora\Support;
use Filevora\Worker\Worker;

final class Application
{
    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $args = array_slice($argv, 1);
        $json = in_array('--json', $args, true);
        $args = array_values(array_filter($args, static fn ($arg) => $arg !== '--json'));
        $command = $args[0] ?? '--help';
        try {
            return match ($command) {
                '--help', '-h', 'help' => self::help(),
                '--version', '-v' => self::version(),
                'capabilities', 'manifest' => self::manifest($json || $command === 'capabilities'),
                'config' => self::config($args, $json),
                'doctor' => self::doctor($json),
                'migrate' => self::migrate($json),
                'cleanup' => self::cleanup($args, $json),
                'init' => self::init($args, $json),
                'worker' => self::worker($args),
                'mcp' => self::mcp(),
                default => self::unknown(),
            };
        } catch (FileSdkError $error) {
            fwrite(STDERR, Support::json($error->jsonSerialize()) . "\n");

            return 1;
        } catch (\Throwable $error) {
            fwrite(STDERR, $error->getMessage() . "\n");

            return 1;
        }
    }

    private static function help(): int
    {
        $text = <<<TXT
filevora

  capabilities --json
  manifest --json
  config validate --json
  doctor --json
  mcp
  migrate
  cleanup [--dry-run] [--json] [--tenant id]
  init [--framework plain|laravel|symfony] [--database-url url] [--dry-run] [--json]
  init --profile local-s3
  worker [--once] [--max-jobs=N] [--max-idle-ms=M] [--config=path]
  --help
  --version

TXT;
        fwrite(STDOUT, $text);

        return 0;
    }

    private static function version(): int
    {
        fwrite(STDOUT, Support::VERSION . "\n");

        return 0;
    }

    private static function manifest(bool $pretty): int
    {
        $document = [
            'name' => 'filevora',
            'version' => Support::VERSION,
            'language' => 'php',
            'routes' => Handler::routes(),
            'errors' => array_keys(Catalog::CODES),
            'presets' => \Filevora\Presets\Presets::BUILT_IN_NAMES,
        ];
        fwrite(STDOUT, json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    /** @param list<string> $args */
    private static function config(array $args, bool $json): int
    {
        if (($args[1] ?? '') !== 'validate') {
            fwrite(STDERR, "Unknown command. Run filevora --help.\n");

            return 2;
        }
        $options = [];
        $index = array_search('--config', $args, true);
        if ($index !== false && isset($args[$index + 1])) {
            $decoded = json_decode((string) file_get_contents($args[$index + 1]), true);
            if (is_array($decoded)) {
                $options = $decoded;
            }
        }
        $resolved = Config::resolve($options, Support::processEnv());
        fwrite(STDOUT, json_encode(Support::redactValue($resolved), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private static function doctor(bool $json): int
    {
        $files = \Filevora\createFiles();
        $report = $files->doctor();
        fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $files->close();

        return $report['ok'] ? 0 : 1;
    }

    private static function migrate(bool $json): int
    {
        $files = \Filevora\createFiles();
        $result = $files->migrate();
        fwrite(STDOUT, Support::json($result) . "\n");
        $files->close();

        return 0;
    }

    /** @param list<string> $args */
    private static function cleanup(array $args, bool $json): int
    {
        $dry = in_array('--dry-run', $args, true);
        $tenant = 'tenant';
        $index = array_search('--tenant', $args, true);
        if ($index !== false && isset($args[$index + 1])) {
            $tenant = $args[$index + 1];
        }
        $files = \Filevora\createFiles();
        $report = $files->retentionSweep(['dryRun' => $dry], ['principal' => ['id' => 'cli', 'tenantId' => $tenant]]);
        fwrite(STDOUT, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $files->close();

        return 0;
    }

    /** @param list<string> $args */
    private static function init(array $args, bool $json): int
    {
        $dir = '.';
        $framework = 'plain';
        $dry = in_array('--dry-run', $args, true);
        $force = in_array('--force', $args, true);
        $profile = null;
        $database = 'sqlite://./.files/filevora.sqlite';
        for ($i = 1; $i < count($args); $i++) {
            $value = $args[$i + 1] ?? '';
            if ($args[$i] === '--dir') {
                $dir = $value;
            }
            if ($args[$i] === '--framework') {
                $framework = $value;
            }
            if ($args[$i] === '--mode' && $value !== '' && $value !== 'stored') {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'init no longer accepts a metadata mode. Set FILEVORA_DATABASE_URL.']);
            }
            if ($args[$i] === '--profile') {
                $profile = $value;
            }
            if ($args[$i] === '--database-url' && $value !== '') {
                $database = $value;
            }
        }
        if ($profile !== null && $profile !== 'local-s3') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'init --profile supports local-s3.']);
        }
        $target = rtrim($dir, '/') . ($profile === 'local-s3' ? '/docker-compose.yml' : '/filevora.php');
        if (is_file($target) && !$force && !$dry) {
            fwrite(STDERR, 'INIT_EXISTS ' . $target . "\n");

            return 1;
        }
        if ($profile === 'local-s3') {
            $body = <<<YML
services:
  minio:
    image: minio/minio
    command: server /data --console-address ":9001"
    ports:
      - "9000:9000"
      - "9001:9001"
    environment:
      MINIO_ROOT_USER: filevora
      MINIO_ROOT_PASSWORD: filevora-secret
  redis:
    image: redis:7-alpine
    ports:
      - "6379:6379"
YML;
        } else {
            $env = 'FILEVORA_DATABASE_URL=' . $database . "\nREDIS_URL=redis://127.0.0.1:6379\nFILES_STORAGE_DRIVER=s3\nFILES_S3_BUCKET=filevora\nFILES_S3_REGION=us-east-1\nFILES_S3_ENDPOINT=http://127.0.0.1:9000\nFILES_S3_ACCESS_KEY_ID=filevora\nFILES_S3_SECRET_ACCESS_KEY=filevora-secret\nFILES_S3_FORCE_PATH_STYLE=true\nFILES_SINGLE_HOST_ACK=true";
            $body = <<<PHP
<?php

require __DIR__ . '/vendor/autoload.php';

use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;

\$files = createFiles();
\$handler = createFilesHandler([
    'files' => \$files,
    'basePath' => '/api/files',
    'health' => true,
    'authenticate' => static function (\$request) {
        \$id = \$request->getHeaderLine('x-user');
        \$tenantId = \$request->getHeaderLine('x-tenant');
        if (\$id === '' || \$tenantId === '') {
            return null;
        }
        return ['id' => \$id, 'tenantId' => \$tenantId];
    },
    'authorize' => static fn () => true,
    'policy' => static fn () => [],
]);
\$handler->serveGlobals();

PHP;
            $envFile = rtrim($dir, '/') . '/filevora.env.example';
            $envBody = "FILES_STORAGE_ROOT=./.files/objects\nFILES_DEFAULT_PRESET=web-optimized\n{$env}\n";
            if (!$dry) {
                if (!is_dir($dir)) {
                    mkdir($dir, 0700, true);
                }
                file_put_contents($envFile, $envBody);
            }
        }
        if (!$dry) {
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($target, $body . ($profile === 'local-s3' ? "\n" : ''));
        }
        $payload = ['wrote' => $dry ? [] : [$target], 'framework' => $framework, 'mode' => 'stored', 'dryRun' => $dry];
        fwrite(STDOUT, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    /** @param list<string> $args */
    private static function worker(array $args): int
    {
        if (in_array('--help', $args, true)) {
            fwrite(STDOUT, "filevora worker [--once] [--max-jobs=N] [--max-idle-ms=M] [--config=path]\n  --once          drain the ready jobs, then exit\n  --max-jobs      exit after N jobs\n  --max-idle-ms   exit after M ms with an empty queue\n  --config        load JSON options written for an embedded worker\n  SIGTERM and SIGINT stop after the current job finishes.\n");

            return 0;
        }
        $once = in_array('--once', $args, true);
        $detach = in_array('--detach', $args, true);
        $maxJobs = null;
        $maxIdleMs = null;
        $configPath = getenv('FILEVORA_CONFIG_PATH') ?: null;
        foreach ($args as $arg) {
            if (str_starts_with($arg, '--max-jobs=')) {
                $maxJobs = (int) substr($arg, strlen('--max-jobs='));
                if ($maxJobs < 1) {
                    fwrite(STDERR, "--max-jobs must be a positive integer.\n");

                    return 2;
                }
            } elseif (str_starts_with($arg, '--max-idle-ms=')) {
                $maxIdleMs = (int) substr($arg, strlen('--max-idle-ms='));
                if ($maxIdleMs < 1) {
                    fwrite(STDERR, "--max-idle-ms must be a positive integer.\n");

                    return 2;
                }
            } elseif (str_starts_with($arg, '--config=')) {
                $configPath = substr($arg, strlen('--config='));
            }
        }
        $options = [];
        $hasExplicitConfig = false;
        if (is_string($configPath) && $configPath !== '' && is_file($configPath)) {
            $decoded = json_decode((string) file_get_contents($configPath), true);
            if (is_array($decoded)) {
                $options = $decoded;
                $hasExplicitConfig = true;
            }
        }
        $workerEnv = $hasExplicitConfig ? [] : null;
        if ($detach && function_exists('pcntl_fork')) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                return 1;
            }
            if ($pid > 0) {
                fwrite(STDOUT, (string) $pid . "\n");
                fflush(STDOUT);

                return 0;
            }
            if (function_exists('posix_setsid')) {
                @posix_setsid();
            }
            $nullStream = fopen('php://temp', 'wb');
            $logger = new StreamLogger($nullStream ?: STDERR);
            $files = \Filevora\createFiles($options, $workerEnv, $logger);
            (new Worker($files, $logger))->run($maxJobs, $once, 200, $maxIdleMs);

            return 0;
        }
        $logger = new StreamLogger(STDERR);
        $files = \Filevora\createFiles($options, $workerEnv, $logger);
        $logger->info('worker.started', ['once' => $once, 'maxJobs' => $maxJobs, 'maxIdleMs' => $maxIdleMs]);
        $stats = (new Worker($files, $logger))->run($maxJobs, $once, 200, $maxIdleMs);
        $logger->info('worker.stopped', $stats);
        fwrite(STDOUT, Support::json($stats) . "\n");

        return 0;
    }

    private static function mcp(): int
    {
        while (($line = fgets(STDIN)) !== false) {
            $message = json_decode($line, true);
            if (!is_array($message)) {
                continue;
            }
            $id = $message['id'] ?? null;
            $method = (string) ($message['method'] ?? '');
            $result = match ($method) {
                'initialize' => ['protocolVersion' => '2024-11-05', 'capabilities' => ['tools' => (object) []], 'serverInfo' => ['name' => 'filevora', 'version' => Support::VERSION]],
                'tools/list' => ['tools' => [
                    ['name' => 'manifest_lookup', 'description' => 'Return the Filevora capability manifest.'],
                    ['name' => 'validate_config', 'description' => 'Resolve and redact configuration.'],
                    ['name' => 'doctor', 'description' => 'Run health checks.'],
                    ['name' => 'list_files', 'description' => 'Validate GET /files filters and return the query to send. Does not open the database. Tag filters need stored mode. Description text filters need stored mode and FILEVORA_GEMINI_API_KEY.'],
                    ['name' => 'semantic_search_assets', 'description' => 'Semantic search over described assets. Returns { items, nextCursor, meta }. tenantId and query are required.'],
                ]],
                'tools/call' => self::mcpCall((string) ($message['params']['name'] ?? ''), is_array($message['params']['arguments'] ?? null) ? $message['params']['arguments'] : []),
                default => ['ok' => true],
            };
            fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]) . "\n");
        }

        return 0;
    }

    /** @param array<string, mixed> $args */
    private static function mcpCall(string $name, array $args = []): array
    {
        try {
            return match ($name) {
                'validate_config' => self::mcpText(Support::redactValue(Config::resolve([], self::mcpEnv($args)))),
                'doctor' => self::mcpText(createFiles([], self::mcpEnv($args))->doctor()),
                'list_files' => self::mcpListFiles($args),
                'semantic_search_assets' => self::mcpSemanticSearch($args),
                default => self::mcpText(['version' => Support::VERSION, 'errors' => array_keys(Catalog::CODES)]),
            };
        } catch (FileSdkError $error) {
            return [
                'content' => [['type' => 'text', 'text' => $error->code . ': ' . $error->getMessage()]],
                'isError' => true,
            ];
        }
    }

    /** @param array<string, mixed> $args @return array<string, string> */
    private static function mcpEnv(array $args): array
    {
        $extra = is_array($args['env'] ?? null) ? $args['env'] : [];
        $env = Support::processEnv();
        foreach ($extra as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $env[$key] = $value;
            }
        }

        return $env;
    }

    /** @param array<string, mixed> $args */
    private static function mcpListFiles(array $args): array
    {
        $query = is_array($args['query'] ?? null) ? $args['query'] : [];
        $parsed = ListQuery::parse($query);

        return self::mcpText([
            'endpoint' => 'GET /files',
            'query' => $parsed,
        ]);
    }

    /** @param array<string, mixed> $args */
    private static function mcpSemanticSearch(array $args): array
    {
        $tenantId = is_string($args['tenantId'] ?? null) ? $args['tenantId'] : '';
        if ($tenantId === '') {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', [
                'message' => 'tenantId is required: the tenant whose assets are searched.',
            ]);
        }
        $input = $args;
        unset($input['env'], $input['tenantId']);
        $files = createFiles([], self::mcpEnv($args));
        try {
            return self::mcpText($files->semanticSearch($input, [
                'principal' => ['id' => 'mcp', 'tenantId' => $tenantId],
            ]));
        } finally {
            $files->close();
        }
    }

    /** @param mixed $payload */
    private static function mcpText(mixed $payload): array
    {
        return ['content' => [['type' => 'text', 'text' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]]];
    }

    private static function unknown(): int
    {
        fwrite(STDERR, "Unknown command. Run filevora --help.\n");

        return 2;
    }
}
