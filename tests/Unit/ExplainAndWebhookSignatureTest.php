<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Diagnostics\Explainer;

use function Filevora\explainError;
use function Filevora\fail;

use Filevora\Tests\TestCase;

use function Filevora\verifyWebhookSignature;

use PHPUnit\Framework\Attributes\Group;

final class ExplainAndWebhookSignatureTest extends TestCase
{
    private const SECRET = 'webhook-verify-secret';
    private const NOW = 1_800_000_000;

    #[Group('cap:error-explainer')]
    public function testExplainerAddsSuggestionButNeverChangesTheCode(): void
    {
        $explainer = new class () implements Explainer {
            public ?array $seen = null;

            public function explain(array $report): ?array
            {
                $this->seen = $report;

                return ['suggestion' => 'Install ffmpeg or set FILES_FFMPEG_PATH.'];
            }
        };

        $body = explainError(fail('FFMPEG_NOT_FOUND'), $explainer);

        $this->assertSame('FFMPEG_NOT_FOUND', $body['code']);
        $this->assertSame('Install ffmpeg or set FILES_FFMPEG_PATH.', $body['suggestion']);
        $this->assertSame('FFMPEG_NOT_FOUND', $explainer->seen['code']);
        $this->assertArrayNotHasKey('trace', $explainer->seen);
    }

    #[Group('cap:error-explainer')]
    public function testFailingExplainerLeavesTheErrorUnchanged(): void
    {
        $explainer = new class () implements Explainer {
            public function explain(array $report): ?array
            {
                throw new \RuntimeException('model unavailable');
            }
        };

        $body = explainError(fail('ASSET_NOT_FOUND'), $explainer);

        $this->assertSame('ASSET_NOT_FOUND', $body['code']);
        $this->assertArrayNotHasKey('suggestion', $body);
    }

    #[Group('cap:error-explainer')]
    public function testErrorWithoutExplainerReturnsTheRedactedBody(): void
    {
        $body = explainError(fail('UNAUTHORIZED'));

        $this->assertSame('UNAUTHORIZED', $body['code']);
        $this->assertArrayNotHasKey('suggestion', $body);
    }

    #[Group('cap:webhooks')]
    public function testValidSignatureVerifies(): void
    {
        $body = '{"event":"processing.completed"}';
        $timestamp = (string) self::NOW;
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);

        $this->assertTrue(verifyWebhookSignature([
            'secret' => self::SECRET,
            'body' => $body,
            'timestamp' => $timestamp,
            'signature' => $signature,
            'nowSeconds' => self::NOW + 10,
        ]));
    }

    #[Group('cap:webhooks')]
    public function testTamperedBodyWrongSecretAndStaleTimestampAreRejected(): void
    {
        $body = '{"event":"processing.completed"}';
        $timestamp = (string) self::NOW;
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
        $base = ['secret' => self::SECRET, 'body' => $body, 'timestamp' => $timestamp, 'signature' => $signature, 'nowSeconds' => self::NOW];

        $this->assertFalse(verifyWebhookSignature([...$base, 'body' => '{"event":"forged"}']));
        $this->assertFalse(verifyWebhookSignature([...$base, 'secret' => 'another-secret-value']));
        $this->assertFalse(verifyWebhookSignature([...$base, 'nowSeconds' => self::NOW + 301]));
        $this->assertFalse(verifyWebhookSignature([...$base, 'signature' => null]));
        $this->assertFalse(verifyWebhookSignature([...$base, 'timestamp' => 'not-a-number']));
        $this->assertTrue(verifyWebhookSignature([...$base, 'nowSeconds' => self::NOW + 300]));
    }
}
