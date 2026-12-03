<?php

declare(strict_types=1);

namespace Filevora\Client;

/**
 * Server-side upload and progress client for a Filevora HTTP endpoint.
 * This is the PHP counterpart to the browser upload & SSE progress client.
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

    /**
     * `GET /files` with the same query keys as `FileService::list`.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function list(array $query = []): array
    {
        $params = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $items = is_array($value) ? $value : [$value];
            $params[] = rawurlencode((string) $key) . '=' . rawurlencode(implode(',', array_map(strval(...), $items)));
        }
        $suffix = $params === [] ? '' : '?' . implode('&', $params);
        $raw = $this->request('GET', '/files' . $suffix, '', 'application/json');
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * `POST /files/semantic-search`. A string is shorthand for `{ "query": $input }`.
     *
     * @param string|array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function semanticSearch(string|array $input): array
    {
        $body = is_string($input) ? ['query' => $input] : $input;

        return $this->json('POST', '/files/semantic-search', $body);
    }

    /** Fetches a single JSON progress snapshot (`Accept: application/json`). */
    /** @return array<string, mixed> */
    public function progress(string $fileId): array
    {
        $raw = $this->request('GET', '/files/' . rawurlencode($fileId) . '/progress', '', 'application/json', ['accept' => 'application/json']);
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Streams Server-Sent Events from `GET /files/{fileId}/progress` until the
     * last event arrives (processing is terminal and, when a description was requested, the
     * description is terminal too) or the stream closes.
     *
     * @param callable(array<string, mixed>): void $onEvent
     */
    public function watchProgress(string $fileId, callable $onEvent): void
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The upload client requires the curl extension.');
        }
        $headers = ['accept: text/event-stream'];
        foreach ($this->options['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $buffer = '';
        $done = false;
        $ch = curl_init(rtrim($this->options['endpoint'], '/') . '/files/' . rawurlencode($fileId) . '/progress');
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$buffer, &$done, $onEvent): int {
                $buffer .= $chunk;
                $frames = explode("\n\n", $buffer);
                $buffer = array_pop($frames);
                foreach ($frames as $frame) {
                    $dataLines = [];
                    foreach (explode("\n", $frame) as $line) {
                        if (str_starts_with($line, 'data:')) {
                            $dataLines[] = trim(substr($line, 5));
                        }
                    }
                    $payload = implode("\n", $dataLines);
                    if ($payload === '' || !str_starts_with($payload, '{')) {
                        continue;
                    }
                    $decoded = json_decode($payload, true);
                    if (is_array($decoded)) {
                        $onEvent($decoded);
                        if (\Filevora\Progress\Snapshot::isFinal($decoded)) {
                            $done = true;

                            return 0;
                        }
                    }
                }

                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (!$done && ($ok === false && $errno !== CURLE_WRITE_ERROR || $status >= 400)) {
            throw new \RuntimeException('Filevora SSE HTTP ' . $status . ' /files/' . $fileId . '/progress');
        }
    }

    /** @param array<string, mixed> $body @return array<string, mixed> */
    private function json(string $method, string $path, array $body): array
    {
        $raw = $this->request($method, $path, json_encode($body, JSON_UNESCAPED_SLASHES) ?: '{}', 'application/json');
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, string> $extraHeaders */
    private function request(string $method, string $path, string $body, string $contentType, array $extraHeaders = []): string
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The upload client requires the curl extension.');
        }
        $headers = ['content-type: ' . $contentType];
        foreach ($this->options['headers'] ?? [] as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        foreach ($extraHeaders as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }
        $ch = curl_init(rtrim($this->options['endpoint'], '/') . $path);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
        ];
        if ($method !== 'GET' && $method !== 'HEAD') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false || $status >= 400) {
            throw new \RuntimeException('Filevora HTTP ' . $status . ' ' . $path);
        }

        return (string) $raw;
    }
}
