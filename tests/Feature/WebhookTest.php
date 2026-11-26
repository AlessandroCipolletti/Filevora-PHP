<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Errors\FileSdkError;
use Filevora\Tests\TestCase;
use Filevora\Webhooks\Webhook;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class WebhookTest extends TestCase
{
    private const SECRET = 'webhook-test-secret';

    #[Group('cap:webhooks')]
    public function testSignedDeliverySucceedsOn2xx(): void
    {
        $client = new RecordingClient(new Response(204));
        $body = '{"event":"file.ready"}';

        $this->assertTrue(Webhook::post('https://hooks.example.test/filevora', self::SECRET, 'file.ready', $body, $client));

        $this->assertCount(1, $client->requests);
        $request = $client->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('file.ready', $request->getHeaderLine('x-filevora-event'));
        $timestamp = $request->getHeaderLine('x-filevora-timestamp');
        $expected = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
        $this->assertSame($expected, $request->getHeaderLine('x-filevora-signature'));
    }

    #[Group('cap:webhooks')]
    public function testServerErrorIsRetryable(): void
    {
        $client = new RecordingClient(new Response(503));

        try {
            Webhook::post('https://hooks.example.test/filevora', self::SECRET, 'file.ready', '{}', $client);
            $this->fail('Expected a retryable failure.');
        } catch (FileSdkError $error) {
            $this->assertSame('STORAGE_UNAVAILABLE', $error->code);
            $this->assertTrue($error->jsonSerialize()['retryable']);
        }
    }

    #[Group('cap:webhooks')]
    public function testClientRejectionIsNotRetried(): void
    {
        $client = new RecordingClient(new Response(400));

        $this->assertFileSdkCode('WEBHOOK_REJECTED', fn () => Webhook::post('https://hooks.example.test/filevora', self::SECRET, 'file.ready', '{}', $client));
    }

    #[Group('cap:webhooks')]
    public function testTransportFailureIsRetryable(): void
    {
        $client = new RecordingClient(new class ('connection refused') extends \RuntimeException implements ClientExceptionInterface {});

        $this->assertFileSdkCode('STORAGE_UNAVAILABLE', fn () => Webhook::post('https://hooks.example.test/filevora', self::SECRET, 'file.ready', '{}', $client));
    }
}

/**
 * PSR-18 test double. Returns one fixed response, or throws one fixed exception, and records requests.
 */
final class RecordingClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    public function __construct(private ResponseInterface|\Throwable $result)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        if ($this->result instanceof \Throwable) {
            throw $this->result;
        }

        return $this->result;
    }
}
