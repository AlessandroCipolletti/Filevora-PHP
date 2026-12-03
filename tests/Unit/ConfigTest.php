<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Config\Config;

use function Filevora\createFiles;
use function Filevora\redactConfig;

use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class ConfigTest extends TestCase
{
    #[Group('cap:config-defaults')]
    #[Group('cap:lite-metadata')]
    public function testDefaults(): void
    {
        $resolved = Config::resolve(['env' => 'test'], []);

        $this->assertSame('lite', $resolved['metadata']['mode']);
        $this->assertSame('filesystem', $resolved['storage']['driver']);
        $this->assertSame('web-optimized', $resolved['defaults']['preset']);
        $this->assertSame(480, $resolved['defaults']['thumbnailWidth']);
        $this->assertSame(8388608, $resolved['upload']['chunkBytes']);
    }

    #[Group('cap:config-redaction')]
    public function testSigningSecretIsRedacted(): void
    {
        $redacted = redactConfig(['signingSecret' => 'super-secret-value', 'storage' => ['root' => './objects']]);

        $this->assertSame('[redacted]', $redacted['signingSecret'] ?? '');
        $this->assertSame('./objects', $redacted['storage']['root']);
    }

    #[Group('cap:config-defaults')]
    public function testManagedProviderIsNotAvailable(): void
    {
        $this->assertFileSdkCode('FEATURE_NOT_AVAILABLE', static fn () => createFiles(['provider' => 'managed'], []));
    }

    #[Group('cap:config-defaults')]
    public function testStoredModeNeedsADatabase(): void
    {
        $this->assertFileSdkCode('INVALID_CONFIG', static fn () => createFiles(['metadata' => ['mode' => 'stored']], []));
    }

    #[Group('cap:config-defaults')]
    public function testThumbnailWidthOutsideAllowedSetIsRejected(): void
    {
        $this->assertFileSdkCode('INVALID_CONFIG', static fn () => createFiles(['defaults' => ['thumbnailWidth' => 100]], []));
    }

    #[Group('cap:config-defaults')]
    public function testRuntimeFollowsTheHostAndFilesRuntimeWins(): void
    {
        $lambda = Config::resolve(['env' => 'test', 'processing' => ['mode' => 'sync', 'spawn' => 'never']], [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
        ]);
        $this->assertSame('serverless', $lambda['runtime']);
        $forced = Config::resolve(['env' => 'test'], [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
            'FILES_RUNTIME' => 'long-running',
        ]);
        $this->assertSame('long-running', $forced['runtime']);
        $this->assertFileSdkCode('WORKER_UNSUPPORTED_RUNTIME', static fn () => Config::resolve(['env' => 'test'], [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
        ]));
    }

    #[Group('cap:config-defaults')]
    public function testSyncProcessingIsRejectedOutsideTestEnv(): void
    {
        $this->assertFileSdkCode('INVALID_CONFIG', static fn () => createFiles(['processing' => ['mode' => 'sync']], []));
    }
}
