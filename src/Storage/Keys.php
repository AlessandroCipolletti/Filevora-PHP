<?php

declare(strict_types=1);

namespace Filevora\Storage;

use Filevora\Mime;
use Filevora\Support;

final class Keys
{
    public static function tenantPath(string $tenantId): string
    {
        return substr(hash('sha256', $tenantId), 0, 32);
    }

    public static function objectKey(string $tenantId, string $assetId, string $version, string $ext): string
    {
        $safeVersion = preg_replace('/[^a-zA-Z0-9_-]/', '', $version) ?? '';
        $safeExt = preg_replace('/[^a-zA-Z0-9]/', '', ltrim($ext, '.')) ?? '';
        if ($safeExt === '') {
            $safeExt = 'bin';
        }

        return self::tenantPath($tenantId) . '/' . $assetId . '_' . $safeVersion . '.' . $safeExt;
    }

    public static function originalKey(string $tenantId, string $assetId, string $mime): string
    {
        return self::objectKey($tenantId, $assetId, 'original', Mime::extensionForMime($mime));
    }

    public static function partKey(string $tenantId, string $assetId, int $part): string
    {
        return self::objectKey($tenantId, $assetId, 'part-' . $part, 'bin');
    }

    public static function cardKey(string $table, string $id): string
    {
        $safe = preg_replace('/[^a-zA-Z0-9_-]/', '_', $id) ?? 'row';

        return '.filevora/' . $table . '/' . $safe . '.json';
    }

    public static function assertSafe(string $key): void
    {
        if (!preg_match('/^[a-zA-Z0-9.][a-zA-Z0-9\/_.-]{0,500}$/', $key)) {
            throw \Filevora\fail('INVALID_STORAGE_KEY');
        }
        foreach (explode('/', $key) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw \Filevora\fail('INVALID_STORAGE_KEY');
            }
        }
    }
}
