<?php

declare(strict_types=1);

namespace Filevora\Http;

use Filevora\Progress\Snapshot;
use Filevora\Support;
use Psr\Http\Message\StreamInterface;

/**
 * PSR-7 Server-Sent Events stream backed by a progress snapshot generator.
 *
 * Unlike Guzzle's PumpStream (which buffers until the requested read length is
 * filled), each read() yields at most one SSE frame as soon as the generator
 * produces a snapshot, so Emitter::emit() flushes updates to the browser
 * immediately while the background worker runs.
 */
final class SseStream implements StreamInterface
{
    private string $buffer = '';

    private int $position = 0;

    private bool $started = false;

    private bool $closed = false;

    private bool $finished = false;

    /**
     * @param \Generator<int, array<string, mixed>, mixed, void> $events
     */
    public function __construct(
        private \Generator $events,
        private bool $exposeErrors = false,
    ) {
    }

    public function __toString(): string
    {
        try {
            return $this->getContents();
        } catch (\Throwable) {
            return '';
        }
    }

    public function close(): void
    {
        $this->closed = true;
        $this->finished = true;
        $this->buffer = '';
    }

    public function detach()
    {
        $this->close();

        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->closed || ($this->finished && $this->buffer === '');
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('SSE streams are not seekable.');
    }

    public function rewind(): void
    {
        if ($this->position > 0) {
            throw new \RuntimeException('SSE streams cannot be rewound once started.');
        }
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('SSE streams are read-only.');
    }

    public function isReadable(): bool
    {
        return !$this->closed;
    }

    public function read(int $length): string
    {
        if ($this->closed || $length <= 0) {
            return '';
        }
        if ($this->buffer === '' && !$this->finished) {
            $this->pullFrame();
        }
        if ($this->buffer === '') {
            return '';
        }
        $chunk = substr($this->buffer, 0, $length);
        $this->buffer = substr($this->buffer, strlen($chunk));
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $all = '';
        while (!$this->eof()) {
            $chunk = $this->read(65536);
            if ($chunk === '') {
                break;
            }
            $all .= $chunk;
        }

        return $all;
    }

    public function getMetadata(?string $key = null): mixed
    {
        $meta = [
            'eof' => $this->eof(),
            'seekable' => false,
            'stream_type' => 'filevora-sse',
        ];
        if ($key === null) {
            return $meta;
        }

        return $meta[$key] ?? null;
    }

    private function pullFrame(): void
    {
        try {
            if (!$this->started) {
                $this->started = true;
            } else {
                $this->events->next();
            }
            if (!$this->events->valid()) {
                $this->finished = true;

                return;
            }
            $snapshot = $this->events->current();
            $this->buffer .= 'data: ' . Support::json($snapshot) . "\n\n";
            if (Snapshot::isFinal($snapshot)) {
                $this->finished = true;
            }
        } catch (\Throwable $error) {
            $message = $this->exposeErrors ? $error->getMessage() : 'progress failed';
            $this->buffer .= "event: error\ndata: " . Support::json(['message' => $message]) . "\n\n";
            $this->finished = true;
        }
    }
}
