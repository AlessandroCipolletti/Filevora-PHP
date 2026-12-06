<?php

declare(strict_types=1);

namespace Filevora {

    use Filevora\Config\Config;
    use Filevora\Errors\FileSdkError;
    use Filevora\Server\FileService;
    use Psr\Http\Client\ClientInterface;
    use Psr\Log\LoggerInterface;
    use Psr\Log\NullLogger;

    /**
     * Public functions. Agents start at AGENTS.md, then docs/agents/README.md.
     *
     * Create a Filevora server instance.
     *
     * Configuration is validated immediately. A database URL, Redis, and an S3
     * bucket are required. Storage and the database open on the first file
     * operation. No worker is started.
     *
     * Pass $env to ignore the process environment (tests do this).
     * Pass a PSR-3 $logger to receive key events (ids and error codes only).
     * Pass a PSR-18 $http client to replace the curl client used for Gemini and webhooks.
     */
    function createFiles(array $options = [], ?array $env = null, ?LoggerInterface $logger = null, ?ClientInterface $http = null): FileService
    {
        return new FileService(Config::resolve($options, $env ?? Support::processEnv()), $logger ?? new NullLogger(), $http);
    }

    function fail(string $code, array $extras = []): FileSdkError
    {
        return FileSdkError::make($code, $extras);
    }

    function isFileSdkError(mixed $value): bool
    {
        return $value instanceof FileSdkError;
    }

    function redactConfig(array $config): mixed
    {
        return Support::redactValue($config);
    }

    /**
     * Error body for logs or HTTP, with an optional AI suggestion. The code never changes.
     *
     * @return array<string, mixed>
     */
    function explainError(FileSdkError $error, ?\Filevora\Diagnostics\Explainer $explainer = null): array
    {
        return \Filevora\Diagnostics\Explain::error($error, $explainer);
    }

    /**
     * Verifies a received webhook. Pass the raw request body. Keys: secret, body,
     * timestamp (X-Filevora-Timestamp), signature (X-Filevora-Signature), and optional
     * toleranceSeconds (default 300) and nowSeconds.
     *
     * @param array{secret?: string, body?: string, timestamp?: string|int|null, signature?: string|null, toleranceSeconds?: int, nowSeconds?: int} $input
     */
    function verifyWebhookSignature(array $input): bool
    {
        return \Filevora\Security\Tokens::verifyWebhook(
            (string) ($input['secret'] ?? ''),
            (string) ($input['body'] ?? ''),
            isset($input['timestamp']) ? (string) $input['timestamp'] : null,
            isset($input['signature']) ? (string) $input['signature'] : null,
            (int) ($input['toleranceSeconds'] ?? 300),
            isset($input['nowSeconds']) ? (int) $input['nowSeconds'] : null,
        );
    }

}

namespace Filevora\Http {

    /** @param array<string, mixed> $options */
    function createFilesHandler(array $options): Handler
    {
        return new Handler($options);
    }

}

namespace Filevora\Client {

    /** @param array{endpoint:string,headers?:array<string,string>} $options */
    function createUploadClient(array $options): UploadClient
    {
        return new UploadClient($options);
    }

}
