<?php

declare(strict_types=1);

namespace Filevora\Processors;

/**
 * ffmpeg and ffprobe execution. Arguments are passed as an array to proc_open,
 * never interpolated into a shell string.
 *
 * When FFmpeg runs with `-progress pipe:1 -nostats`, `out_time_us` / `out_time_ms`
 * lines are parsed into a 0..1 ratio so the worker can stream live encoding
 * progress and ETA to the frontend.
 */
final class Media
{
    public static function available(string $binary): bool
    {
        $proc = @proc_open(
            [$binary, '-version'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return false;
        }
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($proc);

        return $status === 0;
    }

    /** @return array<string, mixed> */
    public static function probe(string $ffprobe, string $path): array
    {
        $json = self::run($ffprobe, ['-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $path], 30);
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Parses FFmpeg `-progress pipe:1` `out_time_us` / `out_time_ms` (microseconds)
     * into a 0..1 ratio when total duration in milliseconds is known.
     */
    public static function progressRatio(string $line, int $durationMs): ?float
    {
        if ($durationMs <= 0 || !preg_match('/out_time_(?:us|ms)=(\d+)/', $line, $match)) {
            return null;
        }
        $micros = (float) $match[1];

        return max(0.0, min(1.0, ($micros / 1000.0) / (float) $durationMs));
    }

    /**
     * @param list<string> $args
     * @param array{
     *     durationMs?: int,
     *     onPid?: callable(int): void,
     *     onProgress?: callable(float): void,
     *     shouldCancel?: callable(): bool
     * } $options
     */
    public static function run(string $binary, array $args, int $timeoutSeconds, array $options = []): string
    {
        foreach ($args as $arg) {
            if (str_contains($arg, "\0")) {
                throw \Filevora\fail('INVALID_RECIPE');
            }
        }
        $cmd = array_merge([$binary], $args);
        $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND', ['message' => 'Video processing requires an FFmpeg executable.']);
        }
        $initialStatus = proc_get_status($proc);
        $pid = (int) $initialStatus['pid'];
        if ($pid > 0 && isset($options['onPid'])) {
            ($options['onPid'])($pid);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $lineBuffer = '';
        $stderr = '';
        $durationMs = (int) ($options['durationMs'] ?? 0);
        $onProgress = $options['onProgress'] ?? null;
        $shouldCancel = $options['shouldCancel'] ?? null;
        $started = time();
        while (true) {
            $chunkOut = (string) stream_get_contents($pipes[1]);
            if ($chunkOut !== '') {
                $stdout .= $chunkOut;
                if ($onProgress !== null && $durationMs > 0) {
                    $lineBuffer .= $chunkOut;
                    $lines = explode("\n", $lineBuffer);
                    $lineBuffer = array_pop($lines);
                    foreach ($lines as $line) {
                        $ratio = self::progressRatio($line, $durationMs);
                        if ($ratio !== null) {
                            $onProgress($ratio);
                        }
                    }
                }
            }
            $chunkErr = (string) stream_get_contents($pipes[2]);
            if ($chunkErr !== '') {
                $stderr = substr($stderr . $chunkErr, -4000);
            }
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            if ($shouldCancel !== null && $shouldCancel() === true) {
                proc_terminate($proc);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw \Filevora\fail('CANCELLED');
            }
            if (time() - $started > $timeoutSeconds) {
                proc_terminate($proc);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                throw \Filevora\fail('PROCESSING_TIMEOUT');
            }
            usleep(50_000);
        }
        $tailOut = (string) stream_get_contents($pipes[1]);
        if ($tailOut !== '') {
            $stdout .= $tailOut;
            if ($onProgress !== null && $durationMs > 0) {
                $lineBuffer .= $tailOut;
                foreach (explode("\n", $lineBuffer) as $line) {
                    $ratio = self::progressRatio($line, $durationMs);
                    if ($ratio !== null) {
                        $onProgress($ratio);
                    }
                }
            }
        }
        $stderr = substr($stderr . (string) stream_get_contents($pipes[2]), -4000);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw \Filevora\fail('FFMPEG_FAILED', [
                'message' => 'FFmpeg failed while processing media.',
                'context' => ['exit' => $code, 'stderr' => substr($stderr, -400)],
            ]);
        }

        return $stdout;
    }

    /** @param array<string, mixed> $probe */
    public static function durationMs(array $probe): int
    {
        $seconds = (float) ($probe['format']['duration'] ?? 0);
        if ($seconds <= 0) {
            foreach ($probe['streams'] ?? [] as $stream) {
                if (!empty($stream['duration'])) {
                    $seconds = (float) $stream['duration'];

                    break;
                }
            }
        }

        return (int) round($seconds * 1000);
    }

    /** @param array<string, mixed> $probe @return array{width:int,height:int,codec:string} */
    public static function videoSize(array $probe): array
    {
        foreach ($probe['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                return ['width' => (int) ($stream['width'] ?? 0), 'height' => (int) ($stream['height'] ?? 0), 'codec' => (string) ($stream['codec_name'] ?? '')];
            }
        }

        return ['width' => 0, 'height' => 0, 'codec' => ''];
    }

    /**
     * Picture size, codecs, and alpha from an ffprobe document.
     *
     * @param array<string, mixed> $probe
     * @return array{width:int,height:int,videoCodec:string,audioCodec:string,hasAlpha:bool,durationMs:int}
     */
    public static function summarize(array $probe): array
    {
        $width = 0;
        $height = 0;
        $videoCodec = '';
        $audioCodec = '';
        $hasAlpha = false;
        foreach ($probe['streams'] ?? [] as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            if (($stream['codec_type'] ?? '') === 'video') {
                $videoCodec = (string) ($stream['codec_name'] ?? $videoCodec);
                $width = (int) ($stream['width'] ?? 0);
                $height = (int) ($stream['height'] ?? 0);
                $pix = (string) ($stream['pix_fmt'] ?? '');
                if (str_contains($pix, 'yuva') || str_contains($pix, 'rgba')) {
                    $hasAlpha = true;
                }
            }
            if (($stream['codec_type'] ?? '') === 'audio' && ($stream['codec_name'] ?? '') !== '') {
                $audioCodec = (string) $stream['codec_name'];
            }
        }

        return [
            'width' => $width,
            'height' => $height,
            'videoCodec' => $videoCodec,
            'audioCodec' => $audioCodec,
            'hasAlpha' => $hasAlpha,
            'durationMs' => self::durationMs($probe),
        ];
    }

    /**
     * Audio-only container, including a video stream with no picture
     * (a microphone WebM). A real picture has width and height above zero.
     *
     * @param array<string, mixed> $probe Summary from summarize(), or the same keys directly.
     */
    public static function isAudioOnlyProbe(array $probe): bool
    {
        $hasPicture = (int) ($probe['width'] ?? 0) > 0 && (int) ($probe['height'] ?? 0) > 0;
        $audio = (string) ($probe['audioCodec'] ?? '') !== '';

        return !$hasPicture && $audio;
    }

    public static function hasWebpEncoder(string $ffmpeg): bool
    {
        try {
            $out = self::run($ffmpeg, ['-hide_banner', '-encoders'], 15);
        } catch (\Throwable) {
            return false;
        }

        return (bool) preg_match('/\blibwebp\b/', $out);
    }
}
