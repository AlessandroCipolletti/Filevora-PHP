<?php

declare(strict_types=1);

namespace Filevora\Descriptions;

/** Google Gemini descriptions and embeddings. Content leaves the host only when a call runs. */
final class Gemini
{
    /** @param array<string, mixed> $gemini @return array{description_long:string,description_short:string,tags:list<array{tag:string,category:string}>} */
    public static function describe(array $gemini, string $bytes, string $mime): array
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
        $response = self::post('https://generativelanguage.googleapis.com/v1beta/models/' . $model . ':generateContent', $gemini, $body, 60);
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
    public static function embedQuery(array $gemini, string $text): array
    {
        return self::embed($gemini, [
            'parts' => [['text' => 'task: search result | query: ' . $text]],
        ], false);
    }

    /** @param array<string, mixed> $gemini @param array{description_long:string,description_short:string,tags:list<mixed>} $description @return list<float> */
    public static function embedDocument(array $gemini, string $title, array $description): array
    {
        $text = trim($description['description_short'] . "\n\n" . $description['description_long']);
        if (strlen($text) > 8000) {
            $text = substr($text, 0, 8000);
        }

        return self::embed($gemini, [
            'parts' => [['text' => 'title: ' . substr($title, 0, 200) . ' | text: ' . $text]],
        ], false);
    }

    /** @param array<string, mixed> $gemini @param array<string, mixed> $content @return list<float> */
    private static function embed(array $gemini, array $content, bool $withFile): array
    {
        $model = (string) $gemini['embeddingModel'];
        $modelId = str_starts_with($model, 'models/') ? substr($model, 7) : $model;
        $body = [
            'model' => 'models/' . $modelId,
            'content' => $content,
            'output_dimensionality' => (int) $gemini['embeddingDimensions'],
        ];
        $response = self::post(
            'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelId) . ':embedContent',
            $gemini,
            $body,
            $withFile ? 90 : 30,
        );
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
        foreach ($vector as $i => $float) {
            $vector[$i] = $float / $norm;
        }

        return $vector;
    }

    /** @param array<string, mixed> $gemini @param array<string, mixed> $body */
    private static function post(string $url, array $gemini, array $body, int $timeout): array
    {
        if (!function_exists('curl_init')) {
            throw \Filevora\fail('EMBEDDING_UNAVAILABLE', ['message' => 'Gemini calls need the curl extension.']);
        }
        $attempts = 0;
        $delay = (int) ($gemini['retryDelayMs'] ?? 200);
        while (true) {
            $attempts++;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_HTTPHEADER => [
                    'content-type: application/json',
                    'x-goog-api-key: ' . $gemini['apiKey'],
                ],
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_errno($ch);
            curl_close($ch);
            if ($err !== 0 || $status === 429 || $status >= 500) {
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
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded)) {
                throw \Filevora\fail('EMBEDDING_UNAVAILABLE');
            }

            return $decoded;
        }
    }
}
