<?php

declare(strict_types=1);

namespace Filevora\Cli;

use Filevora\Support;
use Psr\Log\AbstractLogger;

/** One JSON object per line on a stream. Context is redacted before it is written. */
final class StreamLogger extends AbstractLogger
{
    /** @param resource $stream */
    public function __construct(private mixed $stream)
    {
    }

    /** @param array<string, mixed> $context */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $record = [
            'time' => Support::nowIso(),
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => Support::redactValue($context),
        ];
        fwrite($this->stream, Support::json($record) . "\n");
    }
}
