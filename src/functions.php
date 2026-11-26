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
     * Configuration is validated immediately. The database and the object
     * directory open on the first file operation. No worker is started.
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
