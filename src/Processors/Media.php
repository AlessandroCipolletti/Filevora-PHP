<?php

declare(strict_types=1);

namespace Filevora\Processors;

/** ffmpeg and ffprobe. Arguments are a list, never a shell string. */
final class Media
{
    public static function available(string $binary): bool
    {
        $proc = @proc_open([$binary, '-version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }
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

    /** @param list<string> $args */
    public static function run(string $binary, array $args, int $timeoutSeconds): string
    {
        $cmd = array_merge([$binary], $args);
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND', ['message' => 'Video processing requires an FFmpeg executable.']);
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $started = time();
        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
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
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw \Filevora\fail('FFMPEG_FAILED', [
                'message' => 'FFmpeg failed while processing media.',
                'context' => ['exit' => $code, 'stderr' => substr($stderr, 0, 400)],
            ]);
        }

        return $stdout;
    }

    /** @param array<string, mixed> $probe */
    public static function durationMs(array $probe): int
    {
        $seconds = (float) ($probe['format']['duration'] ?? 0);

        return (int) round($seconds * 1000);
    }

    /** @param array<string, mixed> $probe */
    public static function videoSize(array $probe): array
    {
        foreach ($probe['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video') {
                return ['width' => (int) ($stream['width'] ?? 0), 'height' => (int) ($stream['height'] ?? 0), 'codec' => (string) ($stream['codec_name'] ?? '')];
            }
        }

        return ['width' => 0, 'height' => 0, 'codec' => ''];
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
