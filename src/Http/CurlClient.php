<?php

declare(strict_types=1);

namespace Filevora\Http;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * PSR-18 client on ext-curl. Used for Gemini and webhook delivery. Tests and
 * hosts can pass any other PSR-18 client to createFiles() instead.
 *
 * Bodies are buffered. Do not use this client for multi-gigabyte transfers.
 */
final class CurlClient implements ClientInterface
{
    public function __construct(
        private readonly int $timeoutSeconds = 30,
        private readonly int $connectTimeoutSeconds = 10,
    ) {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        if (!function_exists('curl_init')) {
            throw new TransportException($request, 'The curl extension is not loaded.');
        }
        $ch = curl_init((string) $request->getUri());
        if ($ch === false) {
            throw new TransportException($request, 'curl could not start.');
        }
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                $headers[] = $name . ': ' . $value;
            }
        }
        $sink = fopen('php://temp', 'w+b');
        if ($sink === false) {
            curl_close($ch);
            throw new TransportException($request, 'Could not open a response buffer.');
        }
        $responseHeaders = [];
        $method = strtoupper($request->getMethod());
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FILE => $sink,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$responseHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $responseHeaders[trim(substr($line, 0, $pos))][] = trim(substr($line, $pos + 1));
                }

                return strlen($line);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOBODY => $method === 'HEAD',
        ];
        if ($method !== 'GET' && $method !== 'HEAD') {
            $options[CURLOPT_POSTFIELDS] = (string) $request->getBody();
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($ok === false) {
            fclose($sink);

            throw new TransportException($request, $error !== '' ? $error : 'The request failed.');
        }
        rewind($sink);
        $body = (string) stream_get_contents($sink);
        fclose($sink);

        return new Response($status, $responseHeaders, $body);
    }
}
