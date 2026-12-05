<?php

declare(strict_types=1);

namespace Filevora\Security;

use Filevora\Support;

/** HMAC delivery tokens: base64url(json).base64url(hmac-sha256). */
final class Tokens
{
    public const TEST_SECRET = 'filevora-test-signing-secret';

    /** @param array<string, mixed> $config */
    public static function secrets(array $config): array
    {
        $list = $config['signingSecrets'] ?? [];
        if (is_array($list) && $list !== []) {
            return array_values(array_map('strval', $list));
        }
        if (($config['env'] ?? 'development') !== 'production') {
            return [self::TEST_SECRET];
        }

        return [];
    }

    /** @param array{f:string,n:string,exp:int,s:string,d?:string,ip?:string,disp?:string} $claims */
    public static function sign(string $secret, array $claims): string
    {
        $body = Support::base64Url(Support::json($claims));
        $mac = Support::base64Url(hash_hmac('sha256', $body, $secret, true));

        return $body . '.' . $mac;
    }

    /**
     * @param list<string> $secrets
     * @return array{f:string,n:string,exp:int,s:string,d?:string,ip?:string,disp?:string}
     */
    public static function verify(string $token, array $secrets): array
    {
        $dot = strpos($token, '.');
        if ($dot === false || $dot === 0 || $secrets === []) {
            throw \Filevora\fail('DELIVERY_MALFORMED', ['message' => 'The delivery token is not a signed payload.']);
        }
        $body = substr($token, 0, $dot);
        $mac = substr($token, $dot + 1);
        $ok = false;
        foreach ($secrets as $secret) {
            $expected = Support::base64Url(hash_hmac('sha256', $body, $secret, true));
            if (hash_equals($expected, $mac)) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw \Filevora\fail('DELIVERY_BAD_SIGNATURE', ['message' => 'The delivery signature does not match the signing keys.']);
        }
        $json = Support::base64UrlDecode($body);
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw \Filevora\fail('DELIVERY_MALFORMED', ['message' => 'The delivery token payload is not JSON.']);
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw \Filevora\fail('DELIVERY_MALFORMED', ['message' => 'The delivery token payload is not an object.']);
        }
        if (!is_string($payload['f'] ?? null) || !is_string($payload['n'] ?? null)) {
            throw \Filevora\fail('DELIVERY_MALFORMED', ['message' => 'The delivery token is missing the asset or version.']);
        }
        $exp = $payload['exp'] ?? null;
        if (!is_int($exp) && !(is_float($exp) && floor($exp) === $exp)) {
            throw \Filevora\fail('DELIVERY_EXPIRED', ['message' => 'The delivery URL has expired.']);
        }
        $exp = (int) $exp;
        if ($exp * 1000 < (int) floor(microtime(true) * 1000)) {
            throw \Filevora\fail('DELIVERY_EXPIRED', ['message' => 'The delivery URL has expired.']);
        }
        $claims = [
            'f' => $payload['f'],
            'n' => $payload['n'],
            'exp' => $exp,
            's' => is_string($payload['s'] ?? null) ? $payload['s'] : '',
        ];
        if (is_string($payload['d'] ?? null) && $payload['d'] !== '') {
            $claims['d'] = $payload['d'];
        }
        if (is_string($payload['ip'] ?? null) && $payload['ip'] !== '') {
            $claims['ip'] = $payload['ip'];
        }
        if (($payload['disp'] ?? null) === 'inline' || ($payload['disp'] ?? null) === 'attachment') {
            $claims['disp'] = $payload['disp'];
        }

        return $claims;
    }

    public static function versionTokenName(string $version): string
    {
        return $version === '_original' || $version === 'original' ? 'original' : $version;
    }

    /**
     * Verify a received webhook. The signed text is "{timestamp}.{rawBody}".
     */
    public static function verifyWebhook(string $secret, string $body, ?string $timestamp, ?string $signature, int $toleranceSeconds = 300, ?int $nowSeconds = null): bool
    {
        if ($secret === '' || $timestamp === null || $signature === null || !preg_match('/^\d+$/', $timestamp)) {
            return false;
        }
        $now = $nowSeconds ?? time();
        if (abs($now - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }
        $given = $signature;
        if (str_starts_with($given, 'sha256=')) {
            $given = substr($given, 7);
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);

        return hash_equals($expected, $given);
    }
}
