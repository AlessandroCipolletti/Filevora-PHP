<?php

declare(strict_types=1);

namespace Filevora\Progress;

/**
 * Progress math shared by FFmpeg encoding and remote downloads.
 * Mirrors packages/filevora/src/progress/estimate.ts.
 */
final class Estimate
{
    /** Remaining time in milliseconds from a monotonic 0..1 ratio, or null until usable. */
    public static function remainingMs(int $startedAtMs, float $ratio, int $nowMs): ?int
    {
        if (!($ratio > 0.02 && $ratio < 1.0)) {
            return null;
        }
        $elapsed = $nowMs - $startedAtMs;
        if ($elapsed < 200) {
            return null;
        }

        return (int) round(($elapsed * (1.0 - $ratio)) / $ratio);
    }

    /** Images and short document jobs stay quiet; video and audio emit encoding ratios. */
    public static function streamsDetailedProgress(?string $mime): bool
    {
        if ($mime === null || $mime === '') {
            return false;
        }

        return str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/');
    }
}
