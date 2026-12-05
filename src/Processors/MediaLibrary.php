<?php

declare(strict_types=1);

namespace Filevora\Processors;

use Filevora\Mime;
use Filevora\Server\FileService;
use Filevora\Storage\Keys;
use Filevora\Storage\Streams;
use Filevora\Support;

/**
 * HD / STD / SD ladder. Version names are HD, STD, and SD (plus video extras),
 * not the web-optimized thumbnail / optimized / hd names.
 */
final class MediaLibrary
{
    private const IMAGE_HD = 5000;
    private const IMAGE_STD = 2500;
    private const IMAGE_SD = 640;
    private const VIDEO_HD = 3840;
    private const VIDEO_STD = 1920;
    private const VIDEO_SD = 640;

    /** @return list<string> */
    public static function publish(FileService $files, string $fileId, string $tenantId, string $mime, string $key): array
    {
        if ($key === '') {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        if (str_starts_with($mime, 'image/')) {
            return self::publishImages($files, $fileId, $tenantId, $key);
        }
        if (str_starts_with($mime, 'audio/')) {
            return self::publishAudio($files, $fileId, $tenantId, $key);
        }
        if (str_starts_with($mime, 'video/')) {
            return self::publishVideo($files, $fileId, $tenantId, $key);
        }

        throw \Filevora\fail('TRANSFORM_REJECTED', [
            'message' => 'media-library does not apply to ' . ($mime !== '' ? $mime : 'this file') . '.',
        ]);
    }

    /** @return list<string> */
    private static function publishImages(FileService $files, string $fileId, string $tenantId, string $key): array
    {
        $local = self::materialize($files, $key, 'bin');
        $prepared = Images::pngFromHeic($local);
        try {
            $bytes = file_get_contents($prepared['path']);
            if (!is_string($bytes) || $bytes === '') {
                throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'The image could not be read.']);
            }
            $dims = Images::dimensions($bytes);
            $width = $dims[0] ?? 0;
            $height = $dims[1] ?? 0;
            $maxPixels = (int) $files->config['processing']['imageMaxPixels'];
            if ($width < 1 || $height < 1 || $width * $height > $maxPixels) {
                throw \Filevora\fail('INVALID_RECIPE', ['message' => 'The image exceeds the pixel limit.']);
            }
            $targets = [
                ['name' => 'HD', 'max' => self::IMAGE_HD, 'format' => 'png', 'quality' => 9],
                ['name' => 'STD', 'max' => self::IMAGE_STD, 'format' => 'webp', 'quality' => 90],
                ['name' => 'SD', 'max' => self::IMAGE_SD, 'format' => 'webp', 'quality' => 90],
            ];
            $names = [];
            foreach ($targets as $target) {
                [$w, $h] = self::fit($width, $height, $target['max']);
                $rendered = Images::render($bytes, [[
                    'op' => 'image.resize',
                    'width' => $w,
                    'height' => $h,
                    'fit' => 'contain',
                ]], (int) $files->config['defaults']['thumbnailWidth'], $maxPixels, $target['format'], $target['quality'], true);
                self::storeBytes($files, $fileId, $tenantId, $target['name'], $rendered['bytes'], $rendered['mime'], $rendered['width'], $rendered['height'], null);
                $names[] = $target['name'];
            }

            return $names;
        } finally {
            ($prepared['cleanup'])();
            @unlink($local);
        }
    }

    /** @return list<string> */
    private static function publishAudio(FileService $files, string $fileId, string $tenantId, string $key): array
    {
        [$ffmpeg, $ffprobe, $timeout] = self::ffmpeg($files);
        $local = self::materialize($files, $key, 'bin');
        $work = self::workDir('filevora-library-audio-');
        try {
            $names = [];
            foreach ([['name' => 'HD', 'bitrate' => '320k'], ['name' => 'SD', 'bitrate' => '128k']] as $target) {
                $output = $work . '/' . $target['name'] . '.mp3';
                Media::run($ffmpeg, ['-y', '-i', $local, '-vn', '-codec:a', 'libmp3lame', '-b:a', $target['bitrate'], $output], $timeout);
                $probed = Media::probe($ffprobe, $output);
                self::storeFile($files, $fileId, $tenantId, $target['name'], $output, 'audio/mpeg', null, null, Media::durationMs($probed) ?: null);
                $names[] = $target['name'];
            }

            return $names;
        } finally {
            self::removeTree($work);
            @unlink($local);
        }
    }

    /** @return list<string> */
    private static function publishVideo(FileService $files, string $fileId, string $tenantId, string $key): array
    {
        [$ffmpeg, $ffprobe, $timeout] = self::ffmpeg($files);
        $local = self::materialize($files, $key, 'bin');
        $work = self::workDir('filevora-library-video-');
        try {
            $probe = Media::probe($ffprobe, $local);
            $summary = Media::summarize($probe);
            if (Media::isAudioOnlyProbe($summary)) {
                $files->store()->updateAsset($fileId, [
                    'detected_mime' => 'audio/webm',
                    'updated_at' => Support::nowIso(),
                ]);
                self::removeTree($work);
                @unlink($local);

                return self::publishAudio($files, $fileId, $tenantId, $key);
            }
            $width = $summary['width'];
            $height = $summary['height'];
            $hasAudio = $summary['audioCodec'] !== '';
            $names = [];
            $ladder = [
                ['name' => 'HD', 'max' => self::VIDEO_HD, 'thumbQuality' => 88],
                ['name' => 'STD', 'max' => self::VIDEO_STD, 'thumbQuality' => 80],
                ['name' => 'SD', 'max' => self::VIDEO_SD, 'thumbQuality' => 65],
            ];
            $hasAlpha = $summary['hasAlpha'] || self::frameHasTransparency($ffmpeg, $local, $work, $timeout);
            $maxPixels = (int) $files->config['processing']['imageMaxPixels'];
            $thumbWidth = (int) $files->config['defaults']['thumbnailWidth'];
            foreach ($ladder as $target) {
                [$w, $h] = self::scaleInside($width, $height, $target['max']);
                $output = $work . '/' . $target['name'] . '.mp4';
                $args = ['-y', '-i', $local, '-vf', self::scaleFilter($target['max']), '-c:v', 'libx264', '-crf', '23', '-pix_fmt', 'yuv420p'];
                if ($hasAudio) {
                    array_push($args, '-c:a', 'aac', '-b:a', '128k');
                } else {
                    $args[] = '-an';
                }
                array_push($args, '-movflags', '+faststart', $output);
                Media::run($ffmpeg, $args, $timeout);
                self::storeFile($files, $fileId, $tenantId, $target['name'], $output, 'video/mp4', $w, $h, $summary['durationMs'] ?: null);
                $names[] = $target['name'];
                $thumb = $work . '/' . $target['name'] . '-thumb.png';
                self::extractFrame($ffmpeg, $local, $thumb, $target['max'], $timeout);
                $png = (string) file_get_contents($thumb);
                $thumbMeta = Images::dimensions($png) ?? [0, 0];
                $webp = Images::render($png, [], $thumbWidth, $maxPixels, 'webp', $target['thumbQuality'], true);
                self::storeBytes($files, $fileId, $tenantId, $target['name'] . '_thumb', $webp['bytes'], 'image/webp', $thumbMeta[0] ?: $webp['width'], $thumbMeta[1] ?: $webp['height'], null);
                $names[] = $target['name'] . '_thumb';
                if ($hasAlpha && $png !== '') {
                    self::storeBytes($files, $fileId, $tenantId, $target['name'] . '_thumb_png', $png, 'image/png', $thumbMeta[0] ?: null, $thumbMeta[1] ?: null, null);
                    $names[] = $target['name'] . '_thumb_png';
                }
            }
            if ($hasAudio) {
                $audio = $work . '/audio.m4a';
                Media::run($ffmpeg, ['-y', '-i', $local, '-vn', '-c:a', 'aac', '-b:a', '128k', $audio], $timeout);
                self::storeFile($files, $fileId, $tenantId, 'AUDIO', $audio, 'audio/mp4', null, null, $summary['durationMs'] ?: null);
                $names[] = 'AUDIO';
            }
            if ($hasAlpha) {
                $webmInput = str_ends_with(strtolower($local), '.webm');
                foreach ($ladder as $target) {
                    [$w, $h] = self::scaleInside($width, $height, $target['max']);
                    $output = $work . '/' . $target['name'] . '.webm';
                    $args = ['-y'];
                    if ($webmInput) {
                        array_push($args, '-c:v', 'libvpx-vp9');
                    }
                    array_push(
                        $args,
                        '-i',
                        $local,
                        '-vf',
                        self::scaleFilter($target['max']),
                        '-c:v',
                        'libvpx-vp9',
                        '-crf',
                        '0',
                        '-row-mt',
                        '1',
                        '-pix_fmt',
                        'yuva420p',
                        '-auto-alt-ref',
                        '0',
                    );
                    if ($hasAudio) {
                        array_push($args, '-c:a', 'libopus', '-b:a', '128k');
                    } else {
                        $args[] = '-an';
                    }
                    $args[] = $output;
                    Media::run($ffmpeg, $args, $timeout);
                    $version = $target['name'] . '_T';
                    self::storeFile($files, $fileId, $tenantId, $version, $output, 'video/webm', $w, $h, $summary['durationMs'] ?: null);
                    $names[] = $version;
                }
            }

            return $names;
        } finally {
            self::removeTree($work);
            @unlink($local);
        }
    }

    /** @return array{0:int,1:int} */
    private static function fit(int $width, int $height, int $max): array
    {
        $long = max($width, $height);
        if ($long <= $max) {
            return [$width, $height];
        }
        $ratio = $max / $long;

        return [max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))];
    }

    /** @return array{0:int,1:int} */
    private static function scaleInside(int $width, int $height, int $box): array
    {
        if ($width <= 0 || $height <= 0) {
            return [2, 2];
        }
        $ratio = min($box / $width, $box / $height, 1.0);

        return [
            max(2, (int) (floor(($width * $ratio) / 2) * 2)),
            max(2, (int) (floor(($height * $ratio) / 2) * 2)),
        ];
    }

    private static function scaleFilter(int $max): string
    {
        return "scale='min(" . $max . ",iw)':'min(" . $max . ",ih)':force_original_aspect_ratio=decrease,crop=trunc(iw/2)*2:trunc(ih/2)*2";
    }

    /** @return list<string> */
    private static function frameArgs(string $input, string $output, int $max): array
    {
        $decode = str_ends_with(strtolower($input), '.webm') ? ['-c:v', 'libvpx-vp9'] : [];

        return array_merge(
            ['-y'],
            $decode,
            ['-i', $input, '-frames:v', '1', '-vf', "scale='min(" . $max . ",iw)':'min(" . $max . ",ih)':force_original_aspect_ratio=decrease", '-pix_fmt', 'rgba', $output],
        );
    }

    private static function extractFrame(string $ffmpeg, string $input, string $output, int $max, int $timeout): void
    {
        Media::run($ffmpeg, self::frameArgs($input, $output, $max), $timeout);
    }

    /** One decoded pixel below opaque is enough. A failed probe is treated as opaque. */
    private static function frameHasTransparency(string $ffmpeg, string $input, string $work, int $timeout): bool
    {
        $sample = $work . '/alpha-probe.png';
        try {
            self::extractFrame($ffmpeg, $input, $sample, 512, $timeout);

            return self::pngHasTransparency($sample);
        } catch (\Throwable) {
            return false;
        }
    }

    private static function pngHasTransparency(string $path): bool
    {
        if (!function_exists('imagecreatefrompng')) {
            return false;
        }
        $image = @imagecreatefrompng($path);
        if ($image === false) {
            return false;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                if ($alpha > 0) {
                    imagedestroy($image);

                    return true;
                }
            }
        }
        imagedestroy($image);

        return false;
    }

    /** @return array{0:string,1:string,2:int} */
    private static function ffmpeg(FileService $files): array
    {
        $ffmpeg = (string) $files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg) || !Media::available($ffprobe)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }

        return [$ffmpeg, $ffprobe, (int) $files->config['queue']['timeoutSeconds']];
    }

    private static function materialize(FileService $files, string $key, string $ext): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fvlib');
        if ($path === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $dest = $path . '.' . $ext;
        rename($path, $dest);
        $out = fopen($dest, 'wb');
        if ($out === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        try {
            Streams::copy($files->storage()->openRead($key), $out);
        } finally {
            fclose($out);
        }

        return $dest;
    }

    private static function storeBytes(FileService $files, string $fileId, string $tenantId, string $name, string $bytes, string $mime, ?int $width, ?int $height, ?int $duration): void
    {
        $objectKey = Keys::objectKey($tenantId, $fileId, $name, Mime::extensionForMime($mime));
        $stored = $files->storage()->putObject($objectKey, $bytes, $mime);
        self::record($files, $fileId, $name, $objectKey, $mime, $stored['bytes'], $stored['checksum'], $width, $height, $duration);
    }

    private static function storeFile(FileService $files, string $fileId, string $tenantId, string $name, string $path, string $mime, ?int $width, ?int $height, ?int $duration): void
    {
        $objectKey = Keys::objectKey($tenantId, $fileId, $name, Mime::extensionForMime($mime));
        $stored = $files->storage()->putObjectFile($objectKey, $path, $mime);
        self::record($files, $fileId, $name, $objectKey, $mime, $stored['bytes'], $stored['checksum'], $width, $height, $duration);
    }

    private static function record(FileService $files, string $fileId, string $name, string $key, string $mime, int $bytes, string $checksum, ?int $width, ?int $height, ?int $duration): void
    {
        $files->store()->insertVariant([
            'id' => Support::createId('variant'),
            'file_id' => $fileId,
            'name' => $name,
            'recipe_id' => 'media-library',
            'recipe_version' => 1,
            'storage_key' => $key,
            'mime' => $mime,
            'bytes' => $bytes,
            'checksum' => $checksum,
            'width' => $width,
            'height' => $height,
            'duration_ms' => $duration,
            'status' => 'ready',
            'created_at' => Support::nowIso(),
        ]);
    }

    private static function workDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
                continue;
            }
            @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
