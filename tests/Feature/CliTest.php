<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use Filevora\Support;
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
        [, $output] = $this->filevora('config validate --json');

        $this->assertIsArray(json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }

    #[Group('cap:doctor')]
    public function testDoctorEmitsJson(): void
    {
        [, $output] = $this->filevora('doctor --json');

        $this->assertIsArray(json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }
}
