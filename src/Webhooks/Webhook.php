<?php

declare(strict_types=1);

namespace Filevora\Webhooks;

use Filevora\Remote\Remote;
use Filevora\Support;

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

    public static function post(string $url, string $secret, string $event, string $body): bool
    {
        if (!function_exists('curl_init')) {
            return false;
        }
        $timestamp = (string) time();
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-filevora-event: ' . $event,
                'x-filevora-timestamp: ' . $timestamp,
                'x-filevora-signature: ' . $signature,
            ],
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_errno($ch);
        curl_close($ch);
        if ($err !== 0) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'The webhook request failed.', 'retryable' => true]);
        }
        if ($status === 429 || $status >= 500) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'The webhook endpoint returned ' . $status . '.', 'retryable' => true]);
        }
        if ($status >= 300 && $status <= 499) {
            throw \Filevora\fail('WEBHOOK_REJECTED', ['message' => 'The webhook endpoint returned ' . $status . '.']);
        }

        return $status >= 200 && $status < 300;
    }

    /** @param array<string, mixed> $event */
    public static function body(array $event): string
    {
        return Support::json($event);
    }
}
