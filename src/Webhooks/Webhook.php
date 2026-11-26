<?php

declare(strict_types=1);

namespace Filevora\Webhooks;

use Filevora\Http\CurlClient;
use Filevora\Remote\Remote;
use Filevora\Support;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

final class Webhook
{
    /** @param array<string, mixed> $config */
    public static function assertTarget(string $url, array $config): void
    {
        $remote = $config['remote'];
        $allowLoopback = (bool) ($config['webhooks']['allowLoopback'] ?? false);
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw \Filevora\fail('WEBHOOK_REJECTED');
        }
        $host = strtolower((string) $parts['host']);
        $loopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if ($loopback) {
            if (!$allowLoopback) {
                throw \Filevora\fail('WEBHOOK_REJECTED');
            }
            $scheme = strtolower((string) $parts['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                throw \Filevora\fail('WEBHOOK_REJECTED');
            }
            if (isset($parts['user']) || isset($parts['pass'])) {
                throw \Filevora\fail('WEBHOOK_REJECTED');
            }

            return;
        }
        if (($config['env'] ?? '') === 'production' && strtolower((string) $parts['scheme']) !== 'https') {
            throw \Filevora\fail('WEBHOOK_REJECTED');
        }
        try {
            Remote::assertUrl($url, $remote, false);
        } catch (\Filevora\Errors\FileSdkError) {
            throw \Filevora\fail('WEBHOOK_REJECTED');
        }
    }

    /**
     * Signs and posts one event. Signature: sha256= + HMAC-SHA256 of "{timestamp}.{body}".
     * Redirects are not followed.
     */
    public static function post(string $url, string $secret, string $event, string $body, ?ClientInterface $http = null): bool
    {
        $http ??= new CurlClient(20, 10);
        $timestamp = (string) time();
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $request = new Request('POST', $url, [
            'content-type' => 'application/json',
            'x-filevora-event' => $event,
            'x-filevora-timestamp' => $timestamp,
            'x-filevora-signature' => $signature,
        ], $body);
        try {
            $status = $http->sendRequest($request)->getStatusCode();
        } catch (ClientExceptionInterface) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'The webhook request failed.', 'retryable' => true]);
        }
        if ($status === 429 || $status >= 500) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'The webhook endpoint returned ' . $status . '.', 'retryable' => true]);
        }
        if ($status >= 300) {
            throw \Filevora\fail('WEBHOOK_REJECTED', ['message' => 'The webhook endpoint returned ' . $status . '.']);
        }

        return $status >= 200;
    }

    /** @param array<string, mixed> $event */
    public static function body(array $event): string
    {
        return Support::json($event);
    }
}
