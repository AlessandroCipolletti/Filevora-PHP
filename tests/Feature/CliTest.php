<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Support;
use Filevora\Tests\Support\TestStack;
use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class CliTest extends TestCase
{
    /** @return array{0: int, 1: string} exit code and output */
    private function filevora(string $args): array
    {
        $bin = dirname(__DIR__, 2) . '/bin/filevora';
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($bin) . ' ' . $args . ' 2>/dev/null', $lines, $code);

        return [$code, implode("\n", $lines)];
    }

    #[Group('cap:cli')]
    public function testVersionMatchesSupportVersion(): void
    {
        [$code, $output] = $this->filevora('--version');

        $this->assertSame(0, $code);
        $this->assertSame(Support::VERSION, trim($output));
    }

    #[Group('cap:cli')]
    public function testHelpListsCommands(): void
    {
        [$code, $output] = $this->filevora('--help');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('worker', $output);
    }

    #[Group('cap:cli')]
    public function testCapabilitiesEmitsJson(): void
    {
        [$code, $output] = $this->filevora('capabilities --json');

        $this->assertSame(0, $code);
        $this->assertIsArray(json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }

    #[Group('cap:cli')]
    public function testConfigValidateEmitsJson(): void
    {
        [, $output] = $this->withServices(fn () => $this->filevora('config validate --json'));

        $this->assertIsArray(json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }

    #[Group('cap:doctor')]
    public function testDoctorEmitsJson(): void
    {
        [, $output] = $this->withServices(fn () => $this->filevora('doctor --json'));

        $this->assertIsArray(json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }

    /**
     * The CLI reads the process environment. Point it at the shared Redis and S3 emulator.
     *
     * @param callable(): array{0: int, 1: string} $fn
     * @return array{0: int, 1: string}
     */
    private function withServices(callable $fn): array
    {
        $dir = $this->tempDir('filevora-cli');
        $vars = [
            'FILEVORA_DATABASE_URL' => 'sqlite://' . $dir . '/meta.sqlite',
            'REDIS_URL' => TestStack::redisUrl(),
            'FILES_ENV' => 'test',
            'FILES_STORAGE_DRIVER' => 's3',
            'FILES_STORAGE_ROOT' => $dir . '/objects',
            'FILES_S3_BUCKET' => 'filevora-test',
            'FILES_S3_ENDPOINT' => TestStack::s3Endpoint(),
            'FILES_S3_REGION' => 'us-east-1',
            'FILES_S3_ACCESS_KEY_ID' => 'test',
            'FILES_S3_SECRET_ACCESS_KEY' => 'test-secret-value',
            'FILES_S3_FORCE_PATH_STYLE' => 'true',
        ];
        $previous = [];
        foreach ($vars as $key => $value) {
            $current = getenv($key);
            $previous[$key] = $current === false ? null : $current;
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
        try {
            return $fn();
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null || $value === '') {
                    putenv($key);
                    unset($_ENV[$key], $_SERVER[$key]);
                    continue;
                }
                putenv($key . '=' . $value);
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }
}
