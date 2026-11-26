<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Processors\Media;
use Filevora\Progress\Estimate;
use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class ProgressAndMediaUnitTest extends TestCase
{
    #[Group('cap:sse-progress')]
    public function testEstimateRemainingMsFollowsRatioAndElapsedThresholds(): void
    {
        $this->assertNull(Estimate::remainingMs(1000, 0.01, 2000), 'Too early in ratio.');
        $this->assertNull(Estimate::remainingMs(1000, 1.0, 2000), 'Already finished.');
        $this->assertNull(Estimate::remainingMs(1000, 0.5, 1100), 'Elapsed under 200ms.');

        // 50% after 1000ms -> ~1000ms remaining.
        $this->assertSame(1000, Estimate::remainingMs(1000, 0.5, 2000));
        // 25% after 600ms -> ~1800ms remaining.
        $this->assertSame(1800, Estimate::remainingMs(1000, 0.25, 1600));
    }

    #[Group('cap:sse-progress')]
    public function testStreamsDetailedProgressOnlyForVideoAndAudio(): void
    {
        $this->assertTrue(Estimate::streamsDetailedProgress('video/mp4'));
        $this->assertTrue(Estimate::streamsDetailedProgress('audio/mpeg'));
        $this->assertFalse(Estimate::streamsDetailedProgress('image/png'));
        $this->assertFalse(Estimate::streamsDetailedProgress('application/pdf'));
        $this->assertFalse(Estimate::streamsDetailedProgress(null));
    }

    #[Group('cap:video-audio-ffmpeg')]
    public function testMediaProgressRatioParsesFfmpegOutTimeMicroseconds(): void
    {
        $this->assertNull(Media::progressRatio('frame=12', 4000));
        $this->assertNull(Media::progressRatio('out_time_us=1000000', 0));

        // 1,000,000 us = 1,000 ms out of 4,000 ms = 0.25
        $this->assertSame(0.25, Media::progressRatio('out_time_us=1000000', 4000));
        $this->assertSame(0.5, Media::progressRatio('out_time_ms=2000000', 4000));
        $this->assertSame(1.0, Media::progressRatio('out_time_us=9000000', 4000));
    }
}
