<?php

declare(strict_types=1);

namespace Filevora\Http;

use Filevora\Errors\FileSdkError;
use Filevora\Server\FileService;
use Filevora\Support;

final class Request
{
    /** @param array<string, string> $headers @param array<string, mixed> $query */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $headers,
        public readonly string $body,
        public readonly array $query,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $uri = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');

        return new self(
            strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            $uri,
            $headers,
            (string) file_get_contents('php://input'),
            $_GET,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}

/**
 * HTTP adapter. The host authenticates the caller. ownerId and tenantId in the
 * body are ignored.
 */
final class Handler
{
    /** @param array{files:FileService,authenticate:callable,authorize:callable,policy:callable,basePath?:string,health?:bool|array{path?:string}} $options */
    public function __construct(private array $options)
    {
        foreach (['files', 'authenticate', 'authorize', 'policy'] as $key) {
            if (!isset($options[$key])) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'createFilesHandler requires files, authenticate, authorize, and policy.']);
            }
        }
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->dispatch($request);
        } catch (FileSdkError $error) {
            return $this->json($error->httpStatus, $error->jsonSerialize(), $error->requestId);
        } catch (\Throwable $error) {
            $message = ($this->files()->config['env'] ?? '') === 'test' ? $error->getMessage() : 'The request failed.';
            $wrapped = \Filevora\fail('INVALID_CONFIG', ['message' => $message]);

            return $this->json($wrapped->httpStatus, $wrapped->jsonSerialize(), $wrapped->requestId);
        }
    }

    public function serve(Request $request): void
    {
        $this->handle($request)->send();
    }

    private function dispatch(Request $request): Response
    {
        $base = rtrim((string) ($this->options['basePath'] ?? ''), '/');
        $path = $request->path;
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
            if ($path === '') {
                $path = '/';
            }
        }
        $health = $this->options['health'] ?? false;
        $healthPath = $health === true ? '/health' : (is_array($health) ? (string) ($health['path'] ?? '/health') : null);
        if ($healthPath !== null && $request->method === 'GET' && $path === $healthPath) {
            $report = $this->files()->doctor();

            return $this->json($report['ok'] ? 200 : 503, $report, Support::createId('req'));
        }
        if ($request->method === 'GET' && preg_match('#^/content/(.+)$#', $path, $match)) {
            return $this->content($request, rawurldecode($match[1]));
        }
        if ($request->method === 'GET' && preg_match('#^/public/([^/]+)/([^/]+)$#', $path, $match)) {
            return $this->publicFile($request, rawurldecode($match[1]), rawurldecode($match[2]));
        }
        $principal = ($this->options['authenticate'])($request);
        if (!is_array($principal) || empty($principal['id']) || empty($principal['tenantId'])) {
            throw \Filevora\fail('UNAUTHORIZED');
        }
        $route = $this->match($request->method, $path);
        if ($route === null) {
            throw \Filevora\fail('NOT_FOUND');
        }
        $ctx = ['principal' => ['id' => (string) $principal['id'], 'tenantId' => (string) $principal['tenantId']]];
        $allowed = ($this->options['authorize'])(['principal' => $ctx['principal'], 'operation' => $route['operation'], 'request' => $request]);
        if ($allowed === false) {
            throw \Filevora\fail('FORBIDDEN');
        }
        if ($route['name'] === 'create-session') {
            $policy = ($this->options['policy'])($request);
            if (is_array($policy)) {
                $ctx['policy'] = $policy;
            }
        }

        return $this->invoke($route, $request, $ctx);
    }

    /** @param array{name:string,operation:string,params:array<string,string>} $route @param array<string, mixed> $ctx */
    private function invoke(array $route, Request $request, array $ctx): Response
    {
        $files = $this->files();
        $json = $this->jsonBody($request);
        $origin = $this->origin($request);
        $base = rtrim((string) ($this->options['basePath'] ?? ''), '/');
        $baseUrl = $origin . $base;
        $id = $route['params']['fileId'] ?? ($route['params']['sessionId'] ?? ($route['params']['assetId'] ?? ''));
        $result = match ($route['name']) {
            'create-session' => $this->createSession($files, $json, $ctx, $baseUrl),
            'get-session' => $files->getUploadSession($route['params']['sessionId'], $ctx),
            'write-part' => $files->writePart($route['params']['sessionId'], (int) $route['params']['partNumber'], $request->body, $ctx),
            'complete' => ['file' => $files->completeUpload($route['params']['sessionId'], $json, $ctx)],
            'abort' => $this->sideEffect(fn () => $files->abortUpload($route['params']['sessionId'], $ctx), ['aborted' => true]),
            'assets' => $files->listAssetIds($request->query, $ctx),
            'cleanup' => $files->retentionSweep(['dryRun' => ($json['dryRun'] ?? false) === true], $ctx),
            'from-url' => $files->createFromUrl($json, $ctx),
            'batch' => ['assets' => $files->getMany(is_array($json['assetIds'] ?? null) ? $json['assetIds'] : [], $ctx)],
            'list' => $files->list($request->query, $ctx),
            'semantic-search' => $files->semanticSearch($json, $ctx),
            'get' => $files->get($id, $ctx, ['detailed' => $files->config['metadata']['mode'] === 'stored' || ($request->query['detailed'] ?? '') === 'true']),
            'delete' => $this->sideEffect(fn () => $files->delete($id, $ctx), ['deleted' => true]),
            'versions' => $files->getDeliveryUrls($id, ['baseUrl' => $baseUrl], $ctx),
            'direct' => $files->createDirectUpload($json, $ctx),
            'direct-complete' => $files->completeDirectUpload($route['params']['sessionId'], $json, $ctx),
            'merge' => $files->mergePdfs(array_values(array_filter($json['assetIds'] ?? [], 'is_string')), $ctx, $json['describe'] ?? null),
            'split' => $files->splitPdf($id, $this->ranges($json['ranges'] ?? []), $ctx, $json['describe'] ?? null),
            'describe' => $files->describeAsset($id, $ctx),
            'transform' => $files->transform($id, $json, $ctx),
            'progress' => $files->processingSnapshot($id, $ctx, ['baseUrl' => $baseUrl]),
            'delivery' => $files->getDeliveryUrls($id, [
                'baseUrl' => $baseUrl,
                'expiresInSeconds' => isset($json['expiresInSeconds']) ? (int) $json['expiresInSeconds'] : null,
            ], $ctx),
            'visibility' => $files->setVisibility($id, (string) ($json['visibility'] ?? ''), $ctx),
            'revoke' => $files->revokeUrls($id, $ctx),
            default => throw \Filevora\fail('NOT_FOUND'),
        };
        if ($route['name'] === 'abort') {
            $result = ['aborted' => true];
        }
        if ($route['name'] === 'delete') {
            $result = ['deleted' => true];
        }
        $status = match ($route['name']) {
            'create-session', 'direct' => 201,
            'from-url', 'merge', 'split', 'describe', 'transform' => 202,
            default => 200,
        };
        $response = $this->json($status, $result, Support::createId('req'));
        if ($route['name'] === 'write-part' && is_array($result) && isset($result['etag'])) {
            $headers = $response->headers;
            $headers['etag'] = (string) $result['etag'];

            return new Response($response->status, $headers, $response->body);
        }

        return $response;
    }

    /** @param callable():void $fn @param array<string, mixed> $body @return array<string, mixed> */
    private function sideEffect(callable $fn, array $body): array
    {
        $fn();

        return $body;
    }

    /** @param array<string, mixed> $json @param array<string, mixed> $ctx */
    private function createSession(FileService $files, array $json, array $ctx, string $baseUrl): array
    {
        if (!is_string($json['filename'] ?? null) || !is_string($json['mimeType'] ?? null) || !is_numeric($json['bytes'] ?? null)) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'filename, mimeType, and bytes are required.']);
        }
        $session = $files->createUploadSession($json, $ctx);
        $urls = $files->partUploadUrls($session['id'], $ctx);

        return $session + [
            'partUrlTemplate' => $baseUrl . '/sessions/' . $session['id'] . '/parts/{partNumber}',
            'completeUrl' => $baseUrl . '/sessions/' . $session['id'] . '/complete',
            'partUrls' => $urls,
        ];
    }

    private function content(Request $request, string $token): Response
    {
        $range = $this->range($request);
        $ip = $this->ip($request);
        $opened = $this->files()->openOriginal($token, $range, $ip);

        return $this->bytes($opened, 'attachment', 'private, no-store');
    }

    private function publicFile(Request $request, string $assetId, string $version): Response
    {
        $opened = $this->files()->openPublic($assetId, $version, $this->range($request));

        return $this->bytes($opened, 'inline', 'public, max-age=60');
    }

    /** @param array<string, mixed> $opened */
    private function bytes(array $opened, string $disposition, string $cache): Response
    {
        $name = str_replace('"', '', (string) $opened['fileName']);
        $headers = [
            'content-type' => (string) $opened['mimeType'],
            'x-content-type-options' => 'nosniff',
            'cache-control' => $cache,
            'content-disposition' => $disposition . '; filename="' . $name . '"',
            'accept-ranges' => 'bytes',
            'x-request-id' => Support::createId('req'),
            'content-length' => (string) $opened['bytes'],
        ];
        if (($opened['status'] ?? 200) === 206) {
            $headers['content-range'] = 'bytes ' . $opened['start'] . '-' . $opened['end'] . '/' . $opened['total'];
        }

        return new Response((int) $opened['status'], $headers, (string) $opened['body']);
    }

    /** @return array{start:int,end?:int}|null */
    private function range(Request $request): ?array
    {
        $header = $request->header('range');
        if ($header === null || $header === '') {
            return null;
        }
        if (!preg_match('/^bytes=(\d+)-(\d*)$/', $header, $match)) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The requested byte range is outside the object.']);
        }
        $range = ['start' => (int) $match[1]];
        if ($match[2] !== '') {
            $range['end'] = (int) $match[2];
        }

        return $range;
    }

    private function ip(Request $request): ?string
    {
        $forwarded = $request->header('x-forwarded-for');
        if ($forwarded) {
            return trim(explode(',', $forwarded)[0]);
        }

        return $request->header('x-real-ip');
    }

    /** @return array{name:string,operation:string,params:array<string,string>}|null */
    private function match(string $method, string $path): ?array
    {
        foreach (self::routes() as $route) {
            if ($route['method'] !== $method) {
                continue;
            }
            $pattern = preg_replace('#:([A-Za-z]+)#', '(?P<$1>[^/]+)', $route['path']);
            if (!preg_match('#^' . $pattern . '$#', $path, $match)) {
                continue;
            }
            $params = [];
            foreach ($match as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = rawurldecode($value);
                }
            }

            return ['name' => $route['name'], 'operation' => $route['operation'], 'params' => $params];
        }

        return null;
    }

    /** @return list<array{method:string,path:string,name:string,operation:string}> */
    public static function routes(): array
    {
        $rows = [
            ['POST', '/sessions', 'create-session', 'session.create'],
            ['GET', '/sessions/:sessionId', 'get-session', 'session.read'],
            ['PUT', '/sessions/:sessionId/parts/:partNumber', 'write-part', 'session.write'],
            ['POST', '/sessions/:sessionId/complete', 'complete', 'session.complete'],
            ['POST', '/sessions/:sessionId/abort', 'abort', 'session.abort'],
            ['GET', '/assets', 'assets', 'file.list'],
            ['POST', '/retention/cleanup', 'cleanup', 'retention.run'],
            ['POST', '/assets/from-url', 'from-url', 'file.import'],
            ['POST', '/files/batch', 'batch', 'file.read'],
            ['GET', '/files', 'list', 'file.list'],
            ['POST', '/files/semantic-search', 'semantic-search', 'file.list'],
            ['GET', '/files/:fileId/versions', 'versions', 'delivery.sign'],
            ['GET', '/files/:fileId/progress', 'progress', 'job.read'],
            ['POST', '/files/:fileId/delivery', 'delivery', 'delivery.sign'],
            ['PUT', '/files/:fileId/visibility', 'visibility', 'file.visibility'],
            ['POST', '/files/:fileId/revoke-urls', 'revoke', 'delivery.revoke'],
            ['POST', '/files/:fileId/split', 'split', 'process.request'],
            ['POST', '/files/:fileId/describe', 'describe', 'process.request'],
            ['POST', '/files/:fileId/transform', 'transform', 'process.request'],
            ['GET', '/files/:fileId', 'get', 'file.read'],
            ['DELETE', '/files/:fileId', 'delete', 'file.delete'],
            ['POST', '/uploads/direct/:sessionId/complete', 'direct-complete', 'session.complete'],
            ['POST', '/uploads/direct', 'direct', 'session.create'],
            ['POST', '/pdf/merge', 'merge', 'process.request'],
        ];

        return array_map(static fn (array $row): array => [
            'method' => $row[0],
            'path' => $row[1],
            'name' => $row[2],
            'operation' => $row[3],
        ], $rows);
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        if ($request->method === 'GET' || $request->method === 'DELETE' || $request->body === '') {
            return [];
        }
        if (strlen($request->body) > 1_000_000 && !str_contains((string) $request->header('content-type'), 'octet-stream')) {
            if (!str_starts_with($request->path, '/sessions/')) {
                throw \Filevora\fail('FILE_TOO_LARGE');
            }
        }
        if ($request->method === 'PUT') {
            return [];
        }
        try {
            $decoded = json_decode($request->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The request body is not JSON.']);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }

        return $decoded;
    }

    /** @param list<mixed> $ranges @return list<list<int>> */
    private function ranges(array $ranges): array
    {
        $out = [];
        foreach ($ranges as $range) {
            if (!is_array($range)) {
                continue;
            }
            $pages = [];
            foreach ($range as $page) {
                if (is_int($page) || (is_string($page) && preg_match('/^\d+$/', $page))) {
                    $pages[] = (int) $page;
                }
            }
            if ($pages !== []) {
                $out[] = $pages;
            }
        }

        return $out;
    }

    private function origin(Request $request): string
    {
        $configured = $this->files()->config['publicBaseUrl'] ?? null;
        if (is_string($configured) && $configured !== '') {
            $parts = parse_url($configured);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        $proto = $request->header('x-forwarded-proto') ?? 'http';
        $host = $request->header('host') ?? 'localhost';

        return $proto . '://' . $host;
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body, string $requestId): Response
    {
        return new Response($status, [
            'content-type' => 'application/json; charset=utf-8',
            'cache-control' => 'no-store',
            'x-request-id' => $requestId,
        ], Support::json($body));
    }

    private function files(): FileService
    {
        $files = $this->options['files'];
        if (!$files instanceof FileService) {
            throw \Filevora\fail('INVALID_CONFIG');
        }

        return $files;
    }
}
