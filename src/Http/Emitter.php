<?php

declare(strict_types=1);

namespace Filevora\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Writes a PSR-7 response to PHP's SAPI.
 *
 * When emitting `text/event-stream`, output buffers are drained and each frame
 * is flushed immediately so the browser receives real-time worker updates.
 */
final class Emitter
{
    private const CHUNK = 65536;

    public static function emit(ResponseInterface $response): void
    {
        $isSse = str_starts_with(strtolower($response->getHeaderLine('content-type')), 'text/event-stream');
        if (!headers_sent()) {
            if ($isSse) {
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
            }
            http_response_code($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                foreach ($values as $index => $value) {
                    header($name . ': ' . $value, $index === 0);
                }
            }
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            if ($isSse && connection_aborted() !== 0) {
                $body->close();

                break;
            }
            $chunk = $body->read(self::CHUNK);
            if ($chunk === '') {
                break;
            }
            echo $chunk;
            if ($isSse) {
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
        }
    }
}
