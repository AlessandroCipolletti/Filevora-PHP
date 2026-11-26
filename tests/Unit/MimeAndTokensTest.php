<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Mime;
use Filevora\Security\Tokens;

use function Filevora\Testing\samplePng;

use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class MimeAndTokensTest extends TestCase
{
    #[Group('cap:mime-sniff')]
    public function testSniffsByMagicBytesNotByName(): void
    {
        $this->assertSame('image/png', Mime::sniff(substr(samplePng(), 0, 64)));
        $this->assertSame('application/pdf', Mime::sniff("%PDF-1.4\n"));
        $this->assertSame('image/jpeg', Mime::sniff("\xFF\xD8\xFF\x00"));
    }

    #[Group('cap:delivery-hmac')]
    public function testDeliveryTokenRoundTrip(): void
    {
        $secret = 'filevora-test-signing-secret';
        $token = Tokens::sign($secret, ['f' => 'file_abc', 'n' => 'original', 'exp' => time() + 60, 's' => 'salt']);

        $claims = Tokens::verify($token, [$secret]);

        $this->assertSame('file_abc', $claims['f']);
        $this->assertSame('original', $claims['n']);
    }

    #[Group('cap:delivery-hmac')]
    public function testTamperedTokenIsRejected(): void
    {
        $secret = 'filevora-test-signing-secret';
        $token = Tokens::sign($secret, ['f' => 'file_abc', 'n' => 'original', 'exp' => time() + 60, 's' => 'salt']);

        $this->assertFileSdkCode('DELIVERY_BAD_SIGNATURE', static fn () => Tokens::verify($token . 'x', [$secret]));
    }

    #[Group('cap:delivery-hmac')]
    public function testExpiredTokenIsRejected(): void
    {
        $secret = 'filevora-test-signing-secret';
        $token = Tokens::sign($secret, ['f' => 'a', 'n' => 'original', 'exp' => time() - 10, 's' => 's']);

        $this->assertFileSdkCode('DELIVERY_EXPIRED', static fn () => Tokens::verify($token, [$secret]));
    }

    #[Group('cap:webhooks')]
    public function testWebhookSignatureVerifies(): void
    {
        $secret = 'filevora-test-signing-secret';
        $timestamp = (string) time();
        $body = '{"ok":true}';
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        $this->assertTrue(Tokens::verifyWebhook($secret, $body, $timestamp, $signature));
    }
}
