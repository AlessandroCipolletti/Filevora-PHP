<?php

declare(strict_types=1);

namespace Filevora\Tests\Feature;

use function Filevora\createFiles;

use Filevora\Processors\Media;

use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

use Filevora\Tests\TestCase;
use Filevora\Worker\Worker;
use PHPUnit\Framework\Attributes\Group;

final class FfmpegEncodingTest extends TestCase
{
    #[Group('cap:video-audio-ffmpeg')]
    public function testWorkerStreamsFfmpegProgressViaStubBinaryWithoutShell(): void
    {
        $dir = $this->tempDir('fv-ffmpeg-stub');
        $binDir = dirname(__DIR__, 2) . '/.phpunit.cache/stubs-' . bin2hex(random_bytes(4));
        @mkdir($binDir, 0700, true);
        try {
            [$ffmpegStub, $ffprobeStub] = $this->writeFfmpegStubs($binDir);

            $files = createFiles([
                'env' => 'test',
                'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
                'processing' => [
                    'mode' => 'worker',
                    'spawn' => 'never',
                    'ffmpegPath' => $ffmpegStub,
                    'ffprobePath' => $ffprobeStub,
                ],
                'signingSecret' => 'filevora-test-signing-secret',
            ], ['FILES_ENV' => 'test']);

            // Minimal MP4 ftyp header so Mime::sniff detects video/mp4.
            $mp4Bytes = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64);
            $uploaded = uploadBytes($files, 'demo.mp4', 'video/mp4', $mp4Bytes, $this->ctx, ['preset' => 'web-optimized']);
            $this->assertSame('queued', $uploaded['processingState']);

            $stats = (new Worker($files))->run(once: true);
            $this->assertSame(1, $stats['succeeded']);

            $ready = $files->get($uploaded['id'], $this->ctx);
            $this->assertSame('ready', $ready['processingState']);
            $variantNames = array_column($ready['variants'], 'name');
            $this->assertContains('thumbnail', $variantNames);
            $this->assertContains('optimized', $variantNames);
            $this->assertContains('hd', $variantNames);
        } finally {
            foreach (glob($binDir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($binDir);
        }
    }

    #[Group('cap:video-audio-ffmpeg')]
    public function testRealFfmpegEncodesVideoAndAudioPresetsInBackgroundWorker(): void
    {
        if (!Media::available('ffmpeg') || !Media::available('ffprobe')) {
            $this->markTestSkipped('ffmpeg and ffprobe are not installed on PATH.');
        }

        $dir = $this->tempDir('fv-ffmpeg-real');
        $sampleMp4 = $dir . '/input.mp4';
        Media::run('ffmpeg', [
            '-y',
            '-f', 'lavfi', '-i', 'color=c=navy:s=1600x900:d=0.6:r=15',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=0.6',
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p',
            '-c:a', 'aac', '-b:a', '64k',
            $sampleMp4,
        ], 30);

        $files = createFiles([
            'env' => 'test',
            'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
            'processing' => ['mode' => 'worker', 'spawn' => 'never'],
            'signingSecret' => 'filevora-test-signing-secret',
        ], ['FILES_ENV' => 'test']);

        $video = uploadBytes($files, 'clip.mp4', 'video/mp4', (string) file_get_contents($sampleMp4), $this->ctx, ['preset' => 'web-optimized']);
        $this->assertNotSame('ready', $video['processingState']);

        $stats = (new Worker($files))->run(once: true);
        $this->assertSame(1, $stats['succeeded']);

        $encoded = $files->get($video['id'], $this->ctx);
        $this->assertSame('ready', $encoded['processingState']);
        $byName = [];
        foreach ($encoded['variants'] as $variant) {
            $byName[$variant['name']] = $variant;
        }
        $this->assertArrayHasKey('thumbnail', $byName);
        $this->assertArrayHasKey('optimized', $byName);
        $this->assertArrayHasKey('hd', $byName);
        $this->assertSame('image/webp', $byName['thumbnail']['mimeType']);
        $this->assertSame('video/mp4', $byName['optimized']['mimeType']);
        $this->assertSame(720, $byName['optimized']['height']);
        $this->assertSame(900, $byName['hd']['height']);

        // Also test audio waveform + peaks generation via FFmpeg.
        $sampleWav = $dir . '/tone.wav';
        Media::run('ffmpeg', [
            '-y', '-f', 'lavfi', '-i', 'sine=frequency=880:duration=0.4',
            '-c:a', 'pcm_s16le', $sampleWav,
        ], 20);
        $audio = uploadBytes($files, 'tone.wav', 'audio/wav', (string) file_get_contents($sampleWav), $this->ctx, ['preset' => 'audio-waveform']);
        (new Worker($files))->run(once: true);
        $audioReady = $files->get($audio['id'], $this->ctx);
        $this->assertSame('ready', $audioReady['processingState']);
        $audioVariants = array_column($audioReady['variants'], 'name');
        $this->assertContains('waveform', $audioVariants);
        $this->assertContains('waveform-json', $audioVariants);
    }

    /** @return array{0: string, 1: string} */
    private function writeFfmpegStubs(string $dir): array
    {
        $pngHex = bin2hex(samplePng(64, 36));
        $phpBin = escapeshellarg(PHP_BINARY);

        $ffprobeScript = $dir . '/ffprobe-stub.php';
        $ffprobeCode = "<?php\n" . <<<'PHP'
if (in_array('-version', $argv, true)) {
    echo "ffprobe stub\n";
    exit(0);
}
$target = $argv[count($argv) - 1] ?? '';
$height = str_contains($target, '-opt.') ? 720 : 1080;
$width = $height === 720 ? 1280 : 1920;
echo json_encode([
    'format' => ['duration' => '2.000'],
    'streams' => [['codec_type' => 'video', 'codec_name' => 'h264', 'width' => $width, 'height' => $height]],
]);
PHP;
        file_put_contents($ffprobeScript, $ffprobeCode . "\n");
        $ffprobe = $dir . '/ffprobe-stub';
        file_put_contents($ffprobe, "#!/bin/sh\nexec {$phpBin} " . escapeshellarg($ffprobeScript) . " \"\$@\"\n");
        chmod($ffprobe, 0755);

        $ffmpegScript = $dir . '/ffmpeg-stub.php';
        $ffmpegCode = "<?php\n\$png = hex2bin('{$pngHex}');\n" . <<<'PHP'
if (in_array('-version', $argv, true)) {
    echo "ffmpeg stub\n";
    exit(0);
}
if (in_array('-encoders', $argv, true)) {
    echo " V..... png\n";
    exit(0);
}
$out = $argv[count($argv) - 1] ?? '';
if (in_array('-progress', $argv, true)) {
    fwrite(STDOUT, "out_time_us=500000\nprogress=continue\n");
    fflush(STDOUT);
    usleep(30000);
    fwrite(STDOUT, "out_time_us=2000000\nprogress=end\n");
    fflush(STDOUT);
}
if (str_ends_with($out, '.png') || str_ends_with($out, '.webp')) {
    file_put_contents($out, $png);
} else {
    file_put_contents($out, "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isomstub");
}
PHP;
        file_put_contents($ffmpegScript, $ffmpegCode . "\n");
        $ffmpeg = $dir . '/ffmpeg-stub';
        file_put_contents($ffmpeg, "#!/bin/sh\nexec {$phpBin} " . escapeshellarg($ffmpegScript) . " \"\$@\"\n");
        chmod($ffmpeg, 0755);

        return [$ffmpeg, $ffprobe];
    }
}
