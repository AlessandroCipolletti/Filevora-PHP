<?php

declare(strict_types=1);

namespace Filevora\Http;

use Filevora\Errors\FileSdkError;
use Filevora\Server\FileService;
use Filevora\Support;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 HTTP adapter. The host authenticates the caller. ownerId and tenantId in the
 * body are ignored. Request and response bodies are PSR-7 streams, so uploaded parts and
 * downloads move through without being held in memory.
 *
 * Options: files, authenticate(ServerRequestInterface): ?array, authorize(array): bool,
 * policy(ServerRequestInterface): ?array, basePath, health.
 */
final class Handler implements RequestHandlerInterface
{
    /** JSON bodies above this size are refused. Part uploads are not JSON and are streamed. */
    private const JSON_LIMIT = 1_000_000;

    /** @param array<string, mixed> $options See the class docblock for the keys. */
    public function __construct(private array $options)
    {
        foreach (['files', 'authenticate', 'authorize', 'policy'] as $key) {
            if (!isset($options[$key])) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'createFilesHandler requires files, authenticate, authorize, and policy.']);
            }
        }
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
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

    /** Builds the request from PHP globals, handles it, and writes the response. */
    public function serveGlobals(): void
    {
        Emitter::emit($this->handle(\GuzzleHttp\Psr7\ServerRequest::fromGlobals()));
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $base = rtrim((string) ($this->options['basePath'] ?? ''), '/');
        $path = $request->getUri()->getPath();
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) {
            $path = substr($path, strlen($base));
            if ($path === '') {
                $path = '/';
            }
        }
        $method = $request->getMethod();
        $health = $this->options['health'] ?? false;
        $healthPath = $health === true ? '/health' : (is_array($health) ? (string) ($health['path'] ?? '/health') : null);
        if ($healthPath !== null && $method === 'GET' && $path === $healthPath) {
            $report = $this->files()->doctor();

            return $this->json($report['ok'] ? 200 : 503, $report, Support::createId('req'));
        }
        if ($method === 'GET' && preg_match('#^/content/(.+)$#', $path, $match)) {
            return $this->content($request, rawurldecode($match[1]));
        }
        if ($method === 'GET' && preg_match('#^/public/([^/]+)/([^/]+)$#', $path, $match)) {
            return $this->publicFile($request, rawurldecode($match[1]), rawurldecode($match[2]));
        }
        $principal = ($this->options['authenticate'])($request);
        if (!is_array($principal) || empty($principal['id']) || empty($principal['tenantId'])) {
            throw \Filevora\fail('UNAUTHORIZED');
        }
        $route = $this->match($method, $path);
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
    private function invoke(array $route, ServerRequestInterface $request, array $ctx): ResponseInterface
    {
        $files = $this->files();
        $json = $this->jsonBody($request);
        $baseUrl = $this->origin($request) . rtrim((string) ($this->options['basePath'] ?? ''), '/');
        $id = $route['params']['fileId'] ?? ($route['params']['sessionId'] ?? ($route['params']['assetId'] ?? ''));
        $query = $request->getQueryParams();
        if ($route['name'] === 'progress') {
            return $this->progress($request, $files, $id, $ctx, $baseUrl);
        }
        $result = match ($route['name']) {
            'create-session' => $this->createSession($files, $json, $ctx, $baseUrl),
            'get-session' => $files->getUploadSession($route['params']['sessionId'], $ctx),
            'write-part' => $files->writePart($route['params']['sessionId'], (int) $route['params']['partNumber'], $request->getBody(), $ctx),
            'complete' => ['file' => $files->completeUpload($route['params']['sessionId'], $json, $ctx)],
            'abort' => $this->sideEffect(fn () => $files->abortUpload($route['params']['sessionId'], $ctx), ['aborted' => true]),
            'assets' => $files->listAssetIds($query, $ctx),
            'cleanup' => $files->retentionSweep(['dryRun' => ($json['dryRun'] ?? false) === true], $ctx),
            'from-url' => $files->createFromUrl($json, $ctx),
            'create-text' => $files->createTextAsset([
                'text' => is_string($json['text'] ?? null) ? $json['text'] : '',
                'name' => is_string($json['name'] ?? null) ? $json['name'] : null,
                'visibility' => ($json['visibility'] ?? null) === 'public' || ($json['visibility'] ?? null) === 'private' ? $json['visibility'] : null,
                'attrs' => $this->attrsField($json),
            ], $ctx),
            'batch' => ['assets' => $files->getMany(is_array($json['assetIds'] ?? null) ? $json['assetIds'] : [], $ctx)],
            'list' => $files->list($query, $ctx),
            'semantic-search' => $files->semanticSearch($json, $ctx),
            'get' => $files->get($id, $ctx, ['detailed' => $files->config['metadata']['mode'] === 'stored' || ($query['detailed'] ?? '') === 'true']),
            'delete' => $this->sideEffect(fn () => $files->delete($id, $ctx), ['deleted' => true]),
            'versions' => $files->getDeliveryUrls($id, ['baseUrl' => $baseUrl], $ctx),
            'direct' => $files->createDirectUpload($json, $ctx),
            'direct-complete' => $files->completeDirectUpload($route['params']['sessionId'], $json, $ctx),
            'merge' => $files->mergePdfs(array_values(array_filter($json['assetIds'] ?? [], 'is_string')), $ctx, $json['describe'] ?? null),
            'split' => $files->splitPdf($id, $this->ranges($json['ranges'] ?? []), $ctx, $json['describe'] ?? null),
            'describe' => $files->describeAsset($id, $ctx),
            'transform' => $files->transform($id, $json, $ctx),
            'delivery' => $files->getDeliveryUrls($id, [
                'baseUrl' => $baseUrl,
                'expiresInSeconds' => isset($json['expiresInSeconds']) ? (int) $json['expiresInSeconds'] : null,
            ], $ctx),
            'patch-attrs' => $files->patchAttrs($id, $this->attrsField($json), $ctx, 'merge'),
            'replace-attrs' => $files->patchAttrs($id, $this->attrsField($json), $ctx, 'replace'),
            'replace-tags' => $files->replaceTags($id, $this->tagList($json['tags'] ?? null), $ctx),
            'add-tags' => $files->addTags($id, $this->tagList($json['tags'] ?? null), $ctx),
            'remove-tags' => $files->removeTags($id, $this->tagList($json['tags'] ?? null), $ctx),
            'favorite' => $files->setFavorite($id, ($json['favorite'] ?? null) === true, $ctx),
            'library-hidden' => $files->setLibraryHidden($id, ($json['hidden'] ?? null) === true, $ctx),
            'proxy' => $files->signProxyUrl($id, [
                'version' => is_string($json['version'] ?? null) ? $json['version'] : null,
                'expiresIn' => isset($json['expiresIn']) ? (int) $json['expiresIn'] : null,
                'baseUrl' => $baseUrl,
            ], $ctx),
            'download-ticket' => $files->mintDownloadTicket($id, [
                'version' => is_string($json['version'] ?? null) ? $json['version'] : null,
                'filename' => is_string($json['filename'] ?? null) ? $json['filename'] : null,
                'expiresIn' => isset($json['expiresIn']) ? (int) $json['expiresIn'] : null,
                'baseUrl' => $baseUrl,
            ], $ctx),
            'visibility' => $files->setVisibility($id, (string) ($json['visibility'] ?? ''), $ctx),
            'revoke' => $files->revokeUrls($id, $ctx),
            default => throw \Filevora\fail('NOT_FOUND'),
        };
        $status = match ($route['name']) {
            'create-session', 'direct', 'create-text' => 201,
            'from-url', 'merge', 'split', 'describe', 'transform' => 202,
            default => 200,
        };
        $response = $this->json($status, $result, Support::createId('req'));
        if ($route['name'] === 'write-part' && isset($result['etag'])) {
            $response = $response->withHeader('etag', (string) $result['etag']);
        }

        return $response;
    }

    /** @param callable():void $fn @param array<string, mixed> $body @return array<string, mixed> */
    private function sideEffect(callable $fn, array $body): array
    {
        $fn();

        return $body;
    }

    /**
     * Serves `GET /files/:fileId/progress`.
     *
     * Content negotiation:
     * - `Accept: application/json` (or `?format=json`) returns a single JSON snapshot.
     * - Otherwise (`EventSource` / `Accept: text/event-stream` / default) streams
     *   Server-Sent Events (`data: {...}\n\n`) until a terminal state is reached.
     *
     * @param array<string, mixed> $ctx
     */
    private function progress(ServerRequestInterface $request, FileService $files, string $fileId, array $ctx, string $baseUrl): ResponseInterface
    {
        $requestId = Support::createId('req');
        $accept = strtolower($request->getHeaderLine('accept'));
        $query = $request->getQueryParams();
        if (str_contains($accept, 'application/json') || ($query['format'] ?? '') === 'json') {
            return $this->json(200, $files->processingSnapshot($fileId, $ctx, ['baseUrl' => $baseUrl]), $requestId);
        }
        // Validate asset ownership upfront so 404/403 returns JSON before opening SSE headers.
        $files->get($fileId, $ctx);
        $intervalMs = isset($query['intervalMs']) && is_numeric($query['intervalMs'])
            ? max(20, min(5000, (int) $query['intervalMs']))
            : 100;
        $stream = new SseStream(
            $files->watchProgress($fileId, $ctx, ['baseUrl' => $baseUrl, 'intervalMs' => $intervalMs]),
            ($files->config['env'] ?? '') === 'test',
        );

        return new Response(200, [
            'content-type' => 'text/event-stream; charset=utf-8',
            'cache-control' => 'no-store',
            'x-accel-buffering' => 'no',
            'x-request-id' => $requestId,
        ], $stream);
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

    private function content(ServerRequestInterface $request, string $token): ResponseInterface
    {
        $opened = $this->files()->openOriginal($token, $this->range($request), $this->ip($request));
        $disposition = (string) ($opened['disposition'] ?? 'attachment');
        if ($disposition !== 'inline' && $disposition !== 'attachment') {
            $disposition = 'attachment';
        }

        return $this->bytes($opened, $disposition, 'private, no-store');
    }

    private function publicFile(ServerRequestInterface $request, string $assetId, string $version): ResponseInterface
    {
        $opened = $this->files()->openPublic($assetId, $version, $this->range($request));

        return $this->bytes($opened, 'inline', 'public, max-age=60');
    }

    /** @param array<string, mixed> $opened */
    private function bytes(array $opened, string $disposition, string $cache): ResponseInterface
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
        $body = $opened['body'];

        return new Response((int) $opened['status'], $headers, $body instanceof StreamInterface ? $body : (string) $body);
    }

    /** @return array{start:int,end?:int}|null */
    private function range(ServerRequestInterface $request): ?array
    {
        $header = $this->header($request, 'range');
        if ($header === null) {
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

    private function ip(ServerRequestInterface $request): ?string
    {
        $forwarded = $this->header($request, 'x-forwarded-for');
        if ($forwarded !== null) {
            return trim(explode(',', $forwarded)[0]);
        }

        return $this->header($request, 'x-real-ip');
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
            ['POST', '/files/text', 'create-text', 'file.import'],
            ['POST', '/files/batch', 'batch', 'file.read'],
            ['GET', '/files', 'list', 'file.list'],
            ['POST', '/files/semantic-search', 'semantic-search', 'file.list'],
            ['GET', '/files/:fileId/versions', 'versions', 'delivery.sign'],
            ['GET', '/files/:fileId/progress', 'progress', 'job.read'],
            ['POST', '/files/:fileId/delivery', 'delivery', 'delivery.sign'],
            ['PATCH', '/files/:fileId/attrs', 'patch-attrs', 'file.visibility'],
            ['PUT', '/files/:fileId/attrs', 'replace-attrs', 'file.visibility'],
            ['PUT', '/files/:fileId/tags', 'replace-tags', 'file.visibility'],
            ['POST', '/files/:fileId/tags', 'add-tags', 'file.visibility'],
            ['DELETE', '/files/:fileId/tags', 'remove-tags', 'file.visibility'],
            ['PUT', '/files/:fileId/favorite', 'favorite', 'file.visibility'],
            ['PUT', '/files/:fileId/library-hidden', 'library-hidden', 'file.visibility'],
            ['POST', '/files/:fileId/proxy', 'proxy', 'delivery.sign'],
            ['POST', '/files/:fileId/download-ticket', 'download-ticket', 'delivery.sign'],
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

    /**
     * Reads a JSON body of at most JSON_LIMIT bytes. GET and HEAD have no body.
     * PUT part uploads stay streamed. Other PUT, PATCH, and DELETE /tags bodies are JSON.
     *
     * @return array<string, mixed>
     */
    private function jsonBody(ServerRequestInterface $request): array
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, ['GET', 'HEAD'], true)) {
            return [];
        }
        $path = $request->getUri()->getPath();
        if ($method === 'PUT' && preg_match('#/parts/[^/]+$#', $path)) {
            return [];
        }
        if ($method === 'DELETE' && !preg_match('#/tags$#', $path)) {
            return [];
        }
        $body = $request->getBody();
        $raw = $body->read(self::JSON_LIMIT + 1);
        if (strlen($raw) > self::JSON_LIMIT) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
        if ($raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The request body is not JSON.']);
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }

        return $decoded;
    }

    /** @return array<string, string> */
    private function attrsField(array $json): array
    {
        $value = $json['attrs'] ?? ($json['metadata'] ?? null);
        if (!is_array($value) || array_is_list($value)) {
            return [];
        }
        $attrs = [];
        foreach ($value as $key => $item) {
            if (is_string($item)) {
                $attrs[(string) $key] = $item;
            }
        }

        return $attrs;
    }

    /** @return list<array{tag:string,category?:string}> */
    private function tagList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_array($item) || !is_string($item['tag'] ?? null)) {
                continue;
            }
            $tag = ['tag' => $item['tag']];
            if (is_string($item['category'] ?? null)) {
                $tag['category'] = $item['category'];
            }
            $out[] = $tag;
        }

        return $out;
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

    private function origin(ServerRequestInterface $request): string
    {
        $configured = $this->files()->config['publicBaseUrl'] ?? null;
        if (is_string($configured) && $configured !== '') {
            $parts = parse_url($configured);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            }
        }
        $proto = $this->header($request, 'x-forwarded-proto') ?? 'http';
        $host = $this->header($request, 'host') ?? 'localhost';

        return $proto . '://' . $host;
    }

    private function header(ServerRequestInterface $request, string $name): ?string
    {
        $value = $request->getHeaderLine($name);

        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body, string $requestId): ResponseInterface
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
