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
    public function testDefaultsRequireDatabaseRedisAndS3(): void
    {
        $resolved = $this->resolvedConfig();

        $this->assertSame('stored', $resolved['metadata']['mode']);
        $this->assertSame('sqlite', $resolved['metadata']['driver']);
        $this->assertSame('s3', $resolved['storage']['driver']);
        $this->assertSame('filevora-test', $resolved['storage']['s3']['bucket']);
        $this->assertSame('bullmq', $resolved['queue']['driver']);
        $this->assertSame('redis://127.0.0.1:6379', $resolved['queue']['redisUrl']);
        $this->assertSame('web-optimized', $resolved['defaults']['preset']);
        $this->assertSame(480, $resolved['defaults']['thumbnailWidth']);
        $this->assertSame(8388608, $resolved['upload']['chunkBytes']);
    }

    #[Group('cap:config-defaults')]
    public function testMissingDatabaseRedisOrBucketThrows(): void
    {
        $database = $this->configSkeleton();
        unset($database['metadata']);
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => Config::resolve($database, []));

        $redis = $this->configSkeleton();
        unset($redis['queue']);
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => Config::resolve($redis, []));

        $bucket = $this->configSkeleton();
        unset($bucket['storage']['s3']['bucket']);
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => Config::resolve($bucket, []));

        $filesystem = $this->configSkeleton();
        $filesystem['storage']['driver'] = 'filesystem';
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => Config::resolve($filesystem, []));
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
    public function testThumbnailWidthOutsideAllowedSetIsRejected(): void
    {
        $this->assertFileSdkCode('INVALID_CONFIG', fn () => Config::resolve(array_replace_recursive($this->configSkeleton(), [
            'defaults' => ['thumbnailWidth' => 100],
        ]), []));
    }

    #[Group('cap:config-defaults')]
    public function testRuntimeFollowsTheHostAndFilesRuntimeWins(): void
    {
        $lambda = Config::resolve(array_replace_recursive($this->configSkeleton(), [
            'processing' => ['mode' => 'sync', 'spawn' => 'never'],
        ]), [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
        ]);
        $this->assertSame('serverless', $lambda['runtime']);
        $forced = Config::resolve($this->configSkeleton(), [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
            'FILES_RUNTIME' => 'long-running',
        ]);
        $this->assertSame('long-running', $forced['runtime']);
        $this->assertFileSdkCode('WORKER_UNSUPPORTED_RUNTIME', fn () => Config::resolve($this->configSkeleton(), [
            'AWS_LAMBDA_FUNCTION_NAME' => 'fn',
        ]));
    }

    #[Group('cap:config-defaults')]
    public function testSyncProcessingIsRejectedOutsideTestEnv(): void
    {
        $this->assertFileSdkCode('INVALID_CONFIG', static fn () => createFiles(['processing' => ['mode' => 'sync']], []));
    }
}
