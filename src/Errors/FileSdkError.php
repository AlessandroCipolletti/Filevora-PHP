<?php

declare(strict_types=1);

namespace Filevora\Errors;

use Filevora\Support;

final class FileSdkError extends \RuntimeException implements \JsonSerializable
{
    /** Stable error code. Exception already owns $code, so the type stays untyped. */
    public $code;

    public function __construct(
        string $code,
        string $message,
        public readonly string $category,
        public readonly bool $retryable,
        public readonly string $requestId,
        public readonly int $httpStatus,
        public readonly ?array $context = null,
        public readonly ?array $resolution = null,
    ) {
        parent::__construct($message);
        $this->code = $code;
        $this->name();
    }

    public function name(): string
    {
        return 'FileSdkError';
    }

    /** @param array{message?:string,context?:array<string,mixed>,requestId?:string,retryable?:bool} $extras */
    public static function make(string $code, array $extras = []): self
    {
        $spec = Catalog::get($code);
        $context = null;
        if (isset($extras['context']) && is_array($extras['context'])) {
            $redacted = Support::redactValue($extras['context']);
            $context = is_array($redacted) ? $redacted : null;
        }

        return new self(
            $code,
            $extras['message'] ?? $spec['message'],
            $spec['category'],
            $extras['retryable'] ?? $spec['retryable'],
            $extras['requestId'] ?? self::requestId(),
            $spec['httpStatus'],
            $context,
            [
                'action' => strtolower($code),
                'summary' => $spec['message'],
                'safeToAutomate' => false,
            ],
        );
    }

    public static function requestId(): string
    {
        return 'req_' . str_replace('-', '', self::uuid());
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }

    public function jsonSerialize(): array
    {
        $body = [
            'code' => $this->code,
            'message' => $this->getMessage(),
            'category' => $this->category,
            'retryable' => $this->retryable,
            'requestId' => $this->requestId,
        ];
        if ($this->context !== null) {
            $body['context'] = $this->context;
        }
        if ($this->resolution !== null) {
            $body['resolution'] = $this->resolution;
        }

        return $body;
    }
}
