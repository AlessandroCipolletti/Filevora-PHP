<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\Http\createFilesHandler;

use Filevora\Http\Handler;
use Filevora\Server\FileService;
use Filevora\Support;

use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\samplePng;

use Filevora\Tests\TestCase;
use GuzzleHttp\Psr7\ServerRequest;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ServerRequestInterface;

final class HttpHandlerTest extends TestCase
{
    private Handler $handler;

    private FileService $files;

    protected function setUp(): void
    {
        parent::setUp();
        $this->files = createTestFiles();
        $this->handler = createFilesHandler([
            'files' => $this->files,
            'basePath' => '/api/files',
            'health' => true,
            'authenticate' => static fn (ServerRequestInterface $request) => $request->hasHeader('x-user') ? [
                'id' => $request->getHeaderLine('x-user'),
                'tenantId' => $request->getHeaderLine('x-tenant'),
            ] : null,
            'authorize' => static fn () => true,
            'policy' => static fn () => [],
        ]);
    }

    #[Group('cap:http-handler')]
    public function testHealthIsPublic(): void
    {
        $response = $this->handler->handle(new ServerRequest('GET', '/api/files/health'));

        $this->assertSame(200, $response->getStatusCode());
    }

    #[Group('cap:http-handler')]
    public function testMissingPrincipalIsUnauthorized(): void
    {
        $response = $this->handler->handle(new ServerRequest('GET', '/api/files/files'));

        $this->assertSame(401, $response->getStatusCode());
    }

    #[Group('cap:http-handler')]
    public function testSessionPartAndCompleteFlow(): void
    {
        $png = samplePng();
        $headers = ['x-user' => 'user-1', 'x-tenant' => 'acme'];

        $created = $this->handler->handle($this->request('POST', '/api/files/sessions', $headers + ['content-type' => 'application/json'], Support::json([
            'filename' => 'via-http.png',
            'mimeType' => 'image/png',
            'bytes' => strlen($png),
            'preset' => 'pdf-text',
        ])));
        $this->assertSame(201, $created->getStatusCode());
        $sessionId = json_decode((string) $created->getBody(), true)['id'];

        $part = $this->handler->handle($this->request('PUT', '/api/files/sessions/' . $sessionId . '/parts/1', $headers, $png));
        $this->assertSame(200, $part->getStatusCode());

        $completed = $this->handler->handle($this->request('POST', '/api/files/sessions/' . $sessionId . '/complete', $headers + ['content-type' => 'application/json'], '{}'));
        $this->assertSame(200, $completed->getStatusCode());
        $this->assertArrayHasKey('file', json_decode((string) $completed->getBody(), true));
    }

    #[Group('cap:http-handler')]
    public function testTenantInBodyIsIgnored(): void
    {
        $created = $this->handler->handle($this->request('POST', '/api/files/sessions', [
            'x-user' => 'user-1',
            'x-tenant' => 'acme',
            'content-type' => 'application/json',
        ], Support::json([
            'filename' => 'spoof.png',
            'mimeType' => 'image/png',
            'bytes' => 10,
            'tenantId' => 'someone-else',
            'ownerId' => 'someone-else',
        ])));
        $this->assertSame(201, $created->getStatusCode());
        $sessionId = json_decode((string) $created->getBody(), true)['id'];

        $this->assertSame('acme', $this->files->getUploadSession($sessionId, $this->ctx)['tenantId']);
        $this->assertFileSdkCode('NOT_FOUND', fn () => $this->files->getUploadSession($sessionId, [
            'principal' => ['id' => 'user-1', 'tenantId' => 'someone-else'],
        ]));
    }

    /** @param array<string, string> $headers */
    private function request(string $method, string $path, array $headers, string $body = ''): ServerRequestInterface
    {
        $request = new ServerRequest($method, $path, $headers);

        return $request->withBody(Utils::streamFor($body));
    }
}
