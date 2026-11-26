<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Tests\TestCase;

/**
 * Keeps docs/agents/capabilities.json honest. A feature marked "tested" must have at least one
 * test with #[Group('cap:<name>')], and every cap group in the tests must exist in the manifest.
 * This checks traceability, not runtime behaviour: the named tests still have to pass.
 */
final class CapabilityManifestTest extends TestCase
{
    private const STATUSES = ['tested', 'implemented', 'partial', 'unsupported'];

    public function testEveryTestedCapabilityHasATestGroup(): void
    {
        $features = $this->manifest()['features'];
        $source = $this->testSource();

        foreach ($features as $name => $status) {
            $this->assertContains($status, self::STATUSES, "Unknown status for {$name}.");
            if ($status === 'tested') {
                $this->assertStringContainsString("Group('cap:{$name}')", $source, "Tested capability {$name} has no test group.");
            }
        }
    }

    public function testEveryTestGroupNamesAKnownCapability(): void
    {
        $features = $this->manifest()['features'];
        preg_match_all("/Group\\('cap:([a-z0-9-]+)'\\)/", $this->testSource(), $matches);

        foreach (array_unique($matches[1]) as $name) {
            $this->assertArrayHasKey($name, $features, "Test group cap:{$name} is not in capabilities.json.");
        }
    }

    /** @return array{features: array<string, string>} */
    private function manifest(): array
    {
        $json = file_get_contents(dirname(__DIR__, 2) . '/docs/agents/capabilities.json');
        $this->assertIsString($json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    private function testSource(): string
    {
        $source = '';
        foreach (['Unit', 'Feature'] as $suite) {
            foreach (glob(dirname(__DIR__) . '/' . $suite . '/*.php') ?: [] as $file) {
                $source .= file_get_contents($file) ?: '';
            }
        }

        return $source;
    }
}
