<?php

declare(strict_types=1);

namespace Filevora\Descriptions;

use Filevora\Http\CurlClient;
use GuzzleHttp\Psr7\Request;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

/**
 * Google Gemini descriptions and embeddings. Content leaves the host only when a call runs.
 * Pass a PSR-18 client to send calls through your own transport (tests use a fake).
 */
final class Gemini
{
    private const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    /** @param array<string, mixed> $gemini @return array{description_long:string,description_short:string,tags:list<array{tag:string,category:string}>} */
    public static function describe(array $gemini, string $bytes, string $mime, ?ClientInterface $http = null): array
    {
        $prompt = 'MEDIA: ' . $mime . ' Describe this private media library asset. description_long at most 3000 characters. description_short at most 300 characters. At most 12 lowercase tags using only the allowed categories. Do not invent categories.';
        $inline = strlen($bytes) <= 15 * 1024 * 1024;
        $parts = [['text' => $prompt]];
        if ($inline) {
            $parts[] = ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($bytes)]];
        }
        $body = [
            'contents' => [['parts' => $parts]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
            ],
        ];
        $model = rawurlencode((string) $gemini['model']);
        $response = self::post(self::ENDPOINT . $model . ':generateContent', $gemini, $body, 60, $http);
        $text = '';
        foreach ($response['candidates'][0]['content']['parts'] ?? [] as $part) {
            $text .= (string) ($part['text'] ?? '');
        }
        $parsed = json_decode($text, true);
        if (!is_array($parsed) || !is_string($parsed['description_long'] ?? null) || !is_string($parsed['description_short'] ?? null) || !is_array($parsed['tags'] ?? null)) {
            throw \Filevora\fail('EMBEDDING_UNAVAILABLE', ['message' => 'Gemini returned an unusable description.']);
        }

        return [
            'description_long' => $parsed['description_long'],
            'description_short' => $parsed['description_short'],
            'tags' => $parsed['tags'],
        ];
    }

    /** @param array<string, mixed> $gemini @return list<float> */
    public static function embedQuery(array $gemini, string $text, ?ClientInterface $http = null): array
    {
        return self::embed($gemini, [
            'parts' => [['text' => 'task: search result | query: ' . $text]],
        ], $http);
    }

    /** @param array<string, mixed> $gemini @param array{description_long:string,description_short:string,tags:list<mixed>} $description @return list<float> */
    public static function embedDocument(array $gemini, string $title, array $description, ?ClientInterface $http = null): array
    {
        $text = trim($description['description_short'] . "\n\n" . $description['description_long']);
        if (strlen($text) > 8000) {
            $text = substr($text, 0, 8000);
        }

        return self::embed($gemini, [
            'parts' => [['text' => 'title: ' . substr($title, 0, 200) . ' | text: ' . $text]],
        ], $http);
    }

    /** @param array<string, mixed> $gemini @param array<string, mixed> $content @return list<float> */
    private static function embed(array $gemini, array $content, ?ClientInterface $http): array
    {
        $model = (string) $gemini['embeddingModel'];
        $modelId = str_starts_with($model, 'models/') ? substr($model, 7) : $model;
        $body = [
            'model' => 'models/' . $modelId,
            'content' => $content,
            'output_dimensionality' => (int) $gemini['embeddingDimensions'],
        ];
        $response = self::post(self::ENDPOINT . rawurlencode($modelId) . ':embedContent', $gemini, $body, 30, $http);
        $values = $response['embedding']['values'] ?? null;
        if (!is_array($values) || count($values) !== (int) $gemini['embeddingDimensions']) {
            throw \Filevora\fail('EMBEDDING_UNAVAILABLE', ['message' => 'Gemini returned an unusable vector.']);
        }
        $vector = [];
        $norm = 0.0;
        foreach ($values as $value) {
            if (!is_numeric($value)) {
                throw \Filevora\fail('EMBEDDING_UNAVAILABLE');
            }
            $float = (float) $value;
            $vector[] = $float;
            $norm += $float * $float;
        }
        $norm = sqrt($norm);
        if ($norm == 0.0) {
            throw \Filevora\fail('EMBEDDING_UNAVAILABLE');
        }

        return array_map(static fn (float $float): float => $float / $norm, $vector);
    }

    /**
     * Retries transport errors, 429, and 5xx up to three times. Other 4xx fail at once.
     *
     * @param array<string, mixed> $gemini
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private static function post(string $url, array $gemini, array $body, int $timeout, ?ClientInterface $http): array
    {
        $http ??= new CurlClient($timeout, 10);
        $attempts = 0;
        $delay = (int) ($gemini['retryDelayMs'] ?? 200);
        $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        while (true) {
            $attempts++;
            $request = new Request('POST', $url, [
                'content-type' => 'application/json',
                'x-goog-api-key' => (string) $gemini['apiKey'],
            ], $payload);
            try {
                $response = $http->sendRequest($request);
                $status = $response->getStatusCode();
                $raw = (string) $response->getBody();
            } catch (ClientExceptionInterface) {
                $status = 0;
                $raw = '';
            }
            if ($status === 0 || $status === 429 || $status >= 500) {
                if ($attempts >= 3) {
                    throw \Filevora\fail('EMBEDDING_UNAVAILABLE', [
                        'context' => ['geminiHttpStatus' => $status],
                        'retryable' => true,
                    ]);
                }
                usleep($delay * 1000);

                continue;
            }
            if ($status >= 400) {
                throw \Filevora\fail('EMBEDDING_UNAVAILABLE', [
                    'context' => ['geminiHttpStatus' => $status],
                    'retryable' => false,
                ]);
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw \Filevora\fail('EMBEDDING_UNAVAILABLE');
            }

            return $decoded;
        }
    }
}
