<?php

declare(strict_types=1);

namespace Filevora\Client;

/**
 * Server-side upload client for a Filevora HTTP endpoint.
 * This is the PHP stand-in for the browser client.
 */
final class UploadClient
{
    /** @param array{endpoint:string,headers?:array<string,string>} $options */
    public function __construct(private array $options)
    {
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function upload(string $filename, string $mime, string $bytes, array $fields = []): array
    {
        $session = $this->json('POST', '/sessions', $fields + [
            'filename' => $filename,
            'mimeType' => $mime,
            'bytes' => strlen($bytes),
        ]);
        $partSize = (int) $session['partSize'];
        $offset = 0;
        $part = 1;
        while ($offset < strlen($bytes)) {
            $chunk = substr($bytes, $offset, $partSize);
            $this->request('PUT', '/sessions/' . $session['id'] . '/parts/' . $part, $chunk, 'application/octet-stream');
            $offset += strlen($chunk);
            $part++;
        }
        $completed = $this->json('POST', '/sessions/' . $session['id'] . '/complete', []);

        return $completed['file'] ?? $completed;
    }

    /** @return array<string, mixed> */
    public function fromUrl(string $url, ?string $preset = null): array
    {
        $body = ['url' => $url];
        if ($preset !== null) {
            $body['preset'] = $preset;
        }

        return $this->json('POST', '/assets/from-url', $body);
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    public function transform(string $assetId, array $body): array
    {
        return $this->json('POST', '/files/' . rawurlencode($assetId) . '/transform', $body);
    }

    /** @param array<string, mixed> $body */
    private function json(string $method, string $path, array $body): array
    {
        $raw = $this->request($method, $path, json_encode($body, JSON_UNESCAPED_SLASHES) ?: '{}', 'application/json');
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function request(string $method, string $path, string $body, string $contentType): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The upload client requires the curl extension.');
        }
        $headers = ['content-type: ' . $contentType];
        foreach ($this->options['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $ch = curl_init(rtrim($this->options['endpoint'], '/') . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($raw === false || $status >= 400) {
            throw new \RuntimeException('Filevora HTTP ' . $status . ' ' . $path);
        }

        return (string) $raw;
    }
}
