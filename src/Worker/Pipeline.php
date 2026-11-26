<?php

declare(strict_types=1);

namespace Filevora\Worker;

use Filevora\Mime;
use Filevora\Presets\Presets;
use Filevora\Processors\Documents;
use Filevora\Processors\Images;
use Filevora\Processors\Media;
use Filevora\Server\FileService;
use Filevora\Storage\Keys;
use Filevora\Support;
use Filevora\Webhooks\Webhook;

/** Executes one processing job. Called inline in test sync mode and by the worker. */
final class Pipeline
{
    public function __construct(private FileService $files)
    {
    }

    /** @param array<string, mixed> $job */
    public function run(array $job): array
    {
        $data = $job['data'] ?? $job;
        $type = (string) ($data['type'] ?? $job['type'] ?? '');
        $schema = (int) ($data['schemaVersion'] ?? 1);
        if (!in_array($type, ['describe', 'retention', 'webhook', 'test.hold'], true) && $schema > Support::JOB_SCHEMA_VERSION) {
            throw \Filevora\fail('JOB_VERSION_UNSUPPORTED');
        }
        try {
            return match ($type) {
                'preset' => $this->preset($data),
                'transform' => $this->transform($data),
                'webhook' => $this->webhook($data),
                'describe' => $this->describe($data),
                'import' => $this->files->finishImport((string) $data['fileId']),
                'pdf.merge' => $this->merge($data),
                'pdf.split' => $this->split($data),
                'retention' => $this->files->retentionSweep(['dryRun' => (bool) ($data['payload']['dryRun'] ?? false)], [
                    'principal' => ['id' => 'system', 'tenantId' => (string) ($data['tenantId'] ?? 'system')],
                ]),
                'test.hold' => $this->hold($data),
                'recipe' => $this->transform($data),
                default => throw \Filevora\fail('INVALID_RECIPE', ['message' => 'Unknown job type ' . $type . '.']),
            };
        } catch (\Throwable $error) {
            if (!in_array($type, ['webhook', 'retention', 'describe'], true)) {
                $this->files->markFailed((string) ($data['fileId'] ?? ''), $error);
            }
            if ($type === 'describe') {
                $this->files->markDescriptionFailed((string) ($data['fileId'] ?? ''), $error);
            }
            throw $error;
        }
    }

    /** @param array<string, mixed> $data */
    private function preset(array $data): array
    {
        $fileId = (string) $data['fileId'];
        $row = $this->files->store()->getAsset($fileId);
        if ($row === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $preset = (string) ($data['payload']['preset'] ?? $row['preset'] ?? 'web-optimized');
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        $bytes = $this->files->storage()->getObject((string) $row['original_object_key']);
        $names = [];
        if ($preset === 'web-optimized') {
            $names = $this->legacy($fileId, (string) $row['tenant_id'], $mime, $bytes);
        } else {
            $names = $this->named($fileId, (string) $row['tenant_id'], $preset, $mime, $bytes);
        }
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);
        $this->files->emitWebhook($fileId, 'processing.completed');
        if (!in_array('optimized', $names, true)) {
            $this->files->maybeDescribe($fileId, true);
        }

        return ['variants' => $names, 'processingState' => 'ready'];
    }

    /** @return list<string> */
    private function legacy(string $fileId, string $tenantId, string $mime, string $bytes): array
    {
        $config = $this->files->config;
        $thumb = (int) $config['defaults']['thumbnailWidth'];
        $max = (int) $config['processing']['imageMaxPixels'];
        if (str_starts_with($mime, 'image/')) {
            $names = [];
            foreach (['thumbnail' => $thumb, 'optimized' => 1280, 'hd' => 1920] as $name => $width) {
                $rendered = Images::render($bytes, [['op' => 'image.resize', 'width' => $width, 'fit' => 'contain']], $thumb, $max, 'webp', 80, true);
                $this->putVariant($fileId, $tenantId, $name, $rendered, 'web-optimized');
                $names[] = $name;
            }

            return $names;
        }
        if (str_starts_with($mime, 'video/')) {
            return $this->legacyVideo($fileId, $tenantId, $bytes);
        }
        if (str_starts_with($mime, 'audio/')) {
            $this->audioFile($fileId, $tenantId, $bytes, 'optimized', 'aac', 128, false);

            return ['optimized'];
        }

        return [];
    }

    /** @return list<string> */
    private function legacyVideo(string $fileId, string $tenantId, string $bytes): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg) || !Media::available($ffprobe)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->temp('src', $bytes, 'bin');
        $probe = Media::probe($ffprobe, $source);
        $duration = Media::durationMs($probe);
        $maxDuration = (int) $this->files->config['processing']['videoMaxDurationSeconds'];
        if ($duration > $maxDuration * 1000) {
            @unlink($source);
            throw \Filevora\fail('INVALID_RECIPE', ['message' => 'The video is longer than videoMaxDurationSeconds.']);
        }
        $size = Media::videoSize($probe);
        $thumb = (int) $this->files->config['defaults']['thumbnailWidth'];
        $frame = $this->tempPath('frame.png');
        $encoder = Media::hasWebpEncoder($ffmpeg);
        if ($encoder) {
            Media::run($ffmpeg, ['-y', '-ss', '0', '-i', $source, '-frames:v', '1', '-c:v', 'libwebp', $frame], 60);
            $still = (string) file_get_contents($frame);
        } else {
            $png = $this->tempPath('frame-src.png');
            Media::run($ffmpeg, ['-y', '-ss', '0', '-i', $source, '-frames:v', '1', $png], 60);
            $still = (string) file_get_contents($png);
            @unlink($png);
        }
        $rendered = Images::render($still, [['op' => 'image.resize', 'width' => $thumb, 'fit' => 'contain']], $thumb, (int) $this->files->config['processing']['imageMaxPixels']);
        $this->putVariant($fileId, $tenantId, 'thumbnail', $rendered, 'web-optimized');
        $optimized = $this->tempPath('opt.mp4');
        Media::run($ffmpeg, ['-y', '-i', $source, '-vf', "scale=-2:'min(720,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-c:a', 'aac', '-movflags', '+faststart', $optimized], (int) $this->files->config['queue']['timeoutSeconds']);
        $this->putFileVariant($fileId, $tenantId, 'optimized', (string) file_get_contents($optimized), 'video/mp4', 'web-optimized', null, null, $duration);
        $names = ['thumbnail', 'optimized'];
        $maxHeight = (int) $this->files->config['processing']['videoMaxOutputHeight'];
        if ($size['height'] > 720 && $maxHeight >= 1080) {
            $hd = $this->tempPath('hd.mp4');
            Media::run($ffmpeg, ['-y', '-i', $source, '-vf', "scale=-2:'min(1080,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-c:a', 'aac', '-movflags', '+faststart', $hd], (int) $this->files->config['queue']['timeoutSeconds']);
            $this->putFileVariant($fileId, $tenantId, 'hd', (string) file_get_contents($hd), 'video/mp4', 'web-optimized', null, null, $duration);
            $names[] = 'hd';
            @unlink($hd);
        }
        @unlink($source);
        @unlink($frame);
        @unlink($optimized);

        return $names;
    }

    /** @return list<string> */
    private function named(string $fileId, string $tenantId, string $preset, string $mime, string $bytes): array
    {
        $def = Presets::get($preset, $this->files->config['presets']);
        $names = [];
        foreach ($def['versions'] ?? [] as $version) {
            $ops = $version['ops'] ?? [];
            $base = (string) ($version['name'] ?? $preset);
            $op = $ops[0]['op'] ?? '';
            if (str_starts_with((string) $op, 'image.') || $this->onlyImage($ops)) {
                $rendered = Images::render($bytes, $ops, (int) $this->files->config['defaults']['thumbnailWidth'], (int) $this->files->config['processing']['imageMaxPixels']);
                $this->putVariant($fileId, $tenantId, $base, $rendered, $preset);
                $names[] = $base;
                continue;
            }
            if (str_starts_with((string) $op, 'video.resize') || $op === 'video.trim' || $this->has($ops, 'video.resize') || $this->has($ops, 'video.trim')) {
                $names[] = $this->transcode($fileId, $tenantId, $base, $bytes, $ops, $preset);
                continue;
            }
            if ($op === 'video.poster' || $op === 'video.thumbnails') {
                array_push($names, ...$this->stills($fileId, $tenantId, $bytes, $ops, $preset));
                continue;
            }
            if ($op === 'video.sprite') {
                array_push($names, ...$this->sprite($fileId, $tenantId, $bytes, $ops[0], $preset));
                continue;
            }
            if ($op === 'pdf.text') {
                $parsed = Documents::pdfText($bytes);
                $json = Support::json(['metadata' => $parsed['metadata'], 'pages' => $parsed['pages']]);
                $this->putFileVariant($fileId, $tenantId, 'text', $json, 'application/json', $preset, null, null, null);
                $names[] = 'text';
                continue;
            }
            if ($op === 'pdf.pages') {
                array_push($names, ...$this->pdfPages($fileId, $tenantId, $bytes, $ops[0], $preset));
                continue;
            }
            if ($op === 'audio.transcode' || $op === 'audio.loudnorm') {
                $format = (string) ($ops[0]['format'] ?? 'aac');
                $name = $op === 'audio.loudnorm' ? 'normalized' : $format;
                $this->audioFile($fileId, $tenantId, $bytes, $name, $format, (int) ($ops[0]['bitrateKbps'] ?? 128), $op === 'audio.loudnorm');
                $names[] = $name;
                continue;
            }
            if ($op === 'audio.waveform') {
                array_push($names, ...$this->waveform($fileId, $tenantId, $bytes, $ops[0], $preset));
                continue;
            }
            if ($op === 'audio.describe') {
                $json = $this->audioDescribe($bytes);
                $this->putFileVariant($fileId, $tenantId, 'describe', $json, 'application/json', $preset, null, null, null);
                $names[] = 'describe';
                continue;
            }
            if ($op === 'office.toPdf') {
                $pdf = $this->officePdf($bytes, $mime);
                $this->putFileVariant($fileId, $tenantId, 'pdf', $pdf, 'application/pdf', $preset, null, null, null);
                $names[] = 'pdf';
            }
        }

        return $names;
    }

    /** @param array<string, mixed> $data */
    private function transform(array $data): array
    {
        $payload = $data['payload'] ?? [];
        $fileId = (string) ($payload['targetFileId'] ?? $data['fileId']);
        $sourceKey = (string) ($payload['sourceKey'] ?? '');
        $ops = $payload['operations'] ?? [];
        $mime = (string) ($payload['mime'] ?? 'application/octet-stream');
        $bytes = $this->files->storage()->getObject($sourceKey);
        $row = $this->files->store()->getAsset($fileId);
        $tenant = (string) ($row['tenant_id'] ?? $data['tenantId']);
        if (str_starts_with($mime, 'image/') || Mime::family($mime) === 'image') {
            $format = $mime === 'image/jpeg' ? 'jpeg' : 'png';
            $rendered = Images::render($bytes, $ops, (int) $this->files->config['defaults']['thumbnailWidth'], (int) $this->files->config['processing']['imageMaxPixels'], $format, $format === 'jpeg' ? 90 : 80, false);
            $key = Keys::originalKey($tenant, $fileId, $rendered['mime']);
            $stored = $this->files->storage()->putObject($key, $rendered['bytes'], $rendered['mime']);
            $this->files->store()->updateAsset($fileId, [
                'detected_mime' => $rendered['mime'],
                'bytes' => $stored['bytes'],
                'checksum' => $stored['checksum'],
                'original_object_key' => $key,
                'processing_state' => 'ready',
                'upload_state' => 'verified',
                'updated_at' => Support::nowIso(),
            ]);
        } elseif ($mime === 'application/pdf') {
            $source = $this->temp('pdf', $bytes, 'pdf');
            $dest = $this->tempPath('out.pdf');
            $remove = [];
            foreach ($ops as $op) {
                if (($op['op'] ?? '') === 'pdf.removePages') {
                    $remove = array_merge($remove, $op['pages'] ?? []);
                }
            }
            Documents::removePdfPages($source, $remove, $dest);
            $out = (string) file_get_contents($dest);
            $key = Keys::originalKey($tenant, $fileId, 'application/pdf');
            $stored = $this->files->storage()->putObject($key, $out, 'application/pdf');
            $this->files->store()->updateAsset($fileId, [
                'bytes' => $stored['bytes'],
                'checksum' => $stored['checksum'],
                'original_object_key' => $key,
                'processing_state' => 'ready',
                'updated_at' => Support::nowIso(),
            ]);
            @unlink($source);
            @unlink($dest);
        } else {
            $source = $this->temp('media', $bytes, 'bin');
            $dest = $this->tempPath('out.mp4');
            $filters = [];
            $ss = null;
            $to = null;
            foreach ($ops as $op) {
                if (($op['op'] ?? '') === 'video.resize') {
                    $h = (int) $op['height'];
                    $w = isset($op['width']) ? (int) $op['width'] : 0;
                    $filters[] = $w > 0 ? 'scale=' . $w . ':' . $h : 'scale=-2:' . $h;
                }
                if (($op['op'] ?? '') === 'video.crop') {
                    $filters[] = 'crop=' . (int) $op['width'] . ':' . (int) $op['height'] . ':' . (int) $op['x'] . ':' . (int) $op['y'];
                }
                if (($op['op'] ?? '') === 'video.trim') {
                    $ss = ((int) $op['startMs']) / 1000;
                    $to = ((int) $op['endMs']) / 1000;
                }
            }
            $args = ['-y'];
            if ($ss !== null) {
                $args[] = '-ss';
                $args[] = (string) $ss;
            }
            $args[] = '-i';
            $args[] = $source;
            if ($to !== null) {
                $args[] = '-to';
                $args[] = (string) $to;
            }
            if ($filters !== []) {
                $args[] = '-vf';
                $args[] = implode(',', $filters);
            }
            array_push($args, '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p', '-an', $dest);
            Media::run((string) $this->files->config['processing']['ffmpegPath'], $args, (int) $this->files->config['queue']['timeoutSeconds']);
            $out = (string) file_get_contents($dest);
            $key = Keys::originalKey($tenant, $fileId, 'video/mp4');
            $stored = $this->files->storage()->putObject($key, $out, 'video/mp4');
            $this->files->store()->updateAsset($fileId, [
                'detected_mime' => 'video/mp4',
                'bytes' => $stored['bytes'],
                'checksum' => $stored['checksum'],
                'original_object_key' => $key,
                'processing_state' => 'ready',
                'updated_at' => Support::nowIso(),
            ]);
            @unlink($source);
            @unlink($dest);
        }
        $this->files->emitWebhook($fileId, 'transform.completed');

        return ['variants' => ['_original'], 'processingState' => 'ready'];
    }

    /** @param array<string, mixed> $data */
    private function webhook(array $data): array
    {
        $payload = $data['payload'] ?? [];
        $url = (string) ($payload['url'] ?? '');
        $secret = (string) ($payload['secret'] ?? '');
        $body = (string) ($payload['body'] ?? '');
        if ($url === '' || $secret === '' || $body === '') {
            return ['delivered' => false];
        }
        $ok = Webhook::post($url, $secret, (string) ($payload['event'] ?? 'processing.completed'), $body);

        return ['delivered' => $ok];
    }

    /** @param array<string, mixed> $data */
    private function describe(array $data): array
    {
        $this->files->runDescription((string) $data['fileId'], (bool) ($data['payload']['allowOriginal'] ?? false));

        return ['described' => true];
    }

    /** @param array<string, mixed> $data */
    private function merge(array $data): array
    {
        $fileId = (string) $data['fileId'];
        $row = $this->files->store()->getAsset($fileId);
        $paths = [];
        foreach ($data['payload']['sourceIds'] ?? [] as $sourceId) {
            $source = $this->files->store()->getAsset((string) $sourceId);
            if ($source === null || empty($source['original_object_key'])) {
                throw \Filevora\fail('ASSET_NOT_FOUND');
            }
            $path = $this->temp('pdf', $this->files->storage()->getObject((string) $source['original_object_key']), 'pdf');
            $paths[] = $path;
        }
        $dest = $this->tempPath('merged.pdf');
        Documents::mergePdfs($paths, $dest);
        $bytes = (string) file_get_contents($dest);
        $key = Keys::originalKey((string) $row['tenant_id'], $fileId, 'application/pdf');
        $stored = $this->files->storage()->putObject($key, $bytes, 'application/pdf');
        $this->files->store()->updateAsset($fileId, [
            'bytes' => $stored['bytes'],
            'checksum' => $stored['checksum'],
            'original_object_key' => $key,
            'upload_state' => 'verified',
            'processing_state' => 'ready',
            'updated_at' => Support::nowIso(),
        ]);
        foreach ($paths as $path) {
            @unlink($path);
        }
        @unlink($dest);
        $this->files->emitWebhook($fileId, 'processing.completed');

        return ['assetId' => $fileId, 'processingState' => 'ready'];
    }

    /** @param array<string, mixed> $data */
    private function split(array $data): array
    {
        $source = $this->files->store()->getAsset((string) $data['fileId']);
        if ($source === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $path = $this->temp('pdf', $this->files->storage()->getObject((string) $source['original_object_key']), 'pdf');
        $ids = [];
        foreach ($data['payload']['outputs'] ?? [] as $output) {
            $dest = $this->tempPath('split.pdf');
            Documents::splitPdf($path, array_map('intval', $output['pages'] ?? []), $dest);
            $bytes = (string) file_get_contents($dest);
            $assetId = (string) $output['assetId'];
            $target = $this->files->store()->getAsset($assetId);
            $key = Keys::originalKey((string) $target['tenant_id'], $assetId, 'application/pdf');
            $stored = $this->files->storage()->putObject($key, $bytes, 'application/pdf');
            $this->files->store()->updateAsset($assetId, [
                'bytes' => $stored['bytes'],
                'checksum' => $stored['checksum'],
                'original_object_key' => $key,
                'upload_state' => 'verified',
                'processing_state' => 'ready',
                'updated_at' => Support::nowIso(),
            ]);
            $ids[] = $assetId;
            @unlink($dest);
        }
        $this->files->store()->updateAsset((string) $data['fileId'], ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);
        @unlink($path);
        $this->files->emitWebhook((string) $data['fileId'], 'processing.completed');

        return ['assetIds' => $ids, 'processingState' => 'ready'];
    }

    /** @param array<string, mixed> $data */
    private function hold(array $data): array
    {
        if (($this->files->config['env'] ?? '') !== 'test') {
            throw \Filevora\fail('INVALID_RECIPE');
        }
        $this->files->store()->updateAsset((string) $data['fileId'], ['processing_state' => 'processing']);
        usleep((int) min((int) ($data['payload']['delayMs'] ?? 0), 10000) * 1000);
        $this->files->store()->updateAsset((string) $data['fileId'], ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);

        return ['held' => true];
    }

    /** @param array{bytes:string,width:int,height:int,mime:string} $rendered */
    private function putVariant(string $fileId, string $tenantId, string $name, array $rendered, string $recipe): void
    {
        $this->putFileVariant($fileId, $tenantId, $name, $rendered['bytes'], $rendered['mime'], $recipe, $rendered['width'], $rendered['height'], null);
    }

    private function putFileVariant(string $fileId, string $tenantId, string $name, string $bytes, string $mime, string $recipe, ?int $width, ?int $height, ?int $duration): void
    {
        foreach ($this->files->store()->variants($fileId) as $existing) {
            if ($existing['name'] === $name && $existing['recipe_id'] === $recipe && (int) $existing['recipe_version'] === 1 && ($existing['status'] ?? '') === 'ready') {
                return;
            }
        }
        $key = Keys::objectKey($tenantId, $fileId, $name, Mime::extensionForMime($mime));
        $stored = $this->files->storage()->putObject($key, $bytes, $mime);
        $this->files->store()->insertVariant([
            'id' => Support::createId('variant'),
            'file_id' => $fileId,
            'name' => $name,
            'recipe_id' => $recipe,
            'recipe_version' => 1,
            'storage_key' => $key,
            'mime' => $mime,
            'bytes' => $stored['bytes'],
            'checksum' => $stored['checksum'] ?? Support::sha256($bytes),
            'width' => $width,
            'height' => $height,
            'duration_ms' => $duration,
            'status' => 'ready',
            'created_at' => Support::nowIso(),
        ]);
    }

    /** @param list<array<string, mixed>> $ops */
    private function transcode(string $fileId, string $tenantId, string $name, string $bytes, array $ops, string $recipe): string
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->temp('vid', $bytes, 'bin');
        $dest = $this->tempPath($name . '.mp4');
        $filters = [];
        $ss = null;
        $to = null;
        foreach ($ops as $op) {
            if ($op['op'] === 'video.resize') {
                $height = (int) $op['height'];
                if ($height > (int) $this->files->config['processing']['videoMaxOutputHeight']) {
                    throw \Filevora\fail('INVALID_RECIPE');
                }
                $filters[] = isset($op['width']) ? 'scale=' . (int) $op['width'] . ':' . $height : 'scale=-2:' . $height;
            }
            if ($op['op'] === 'video.trim') {
                $ss = ((int) $op['startMs']) / 1000;
                $to = ((int) $op['endMs']) / 1000;
            }
        }
        $args = ['-y'];
        if ($ss !== null) {
            array_push($args, '-ss', (string) $ss);
        }
        array_push($args, '-i', $source);
        if ($to !== null) {
            array_push($args, '-to', (string) $to);
        }
        if ($filters !== []) {
            array_push($args, '-vf', implode(',', $filters));
        }
        array_push($args, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', $dest);
        Media::run($ffmpeg, $args, (int) $this->files->config['queue']['timeoutSeconds']);
        $this->putFileVariant($fileId, $tenantId, $name, (string) file_get_contents($dest), 'video/mp4', $recipe, null, null, null);
        @unlink($source);
        @unlink($dest);

        return $name;
    }

    /** @param list<array<string, mixed>> $ops @return list<string> */
    private function stills(string $fileId, string $tenantId, string $bytes, array $ops, string $recipe): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->temp('vid', $bytes, 'bin');
        $duration = 0;
        if (Media::available($ffprobe)) {
            $duration = Media::durationMs(Media::probe($ffprobe, $source));
        }
        $names = [];
        foreach ($ops as $op) {
            if ($op['op'] === 'video.poster') {
                $names[] = $this->oneStill($fileId, $tenantId, $source, $ffmpeg, (int) ($op['atMs'] ?? 0), (int) ($op['width'] ?? 1280), 'poster', $recipe, $duration);
            }
            if ($op['op'] === 'video.thumbnails') {
                $count = (int) ($op['count'] ?? 4);
                $width = (int) ($op['width'] ?? 160);
                for ($i = 1; $i <= $count; $i++) {
                    $at = $duration > 0 ? (int) round(($duration / $count) * ($i - 0.5)) : 0;
                    $names[] = $this->oneStill($fileId, $tenantId, $source, $ffmpeg, $at, $width, 'thumb-' . $i, $recipe, $duration);
                }
            }
        }
        @unlink($source);

        return $names;
    }

    private function oneStill(string $fileId, string $tenantId, string $source, string $ffmpeg, int $atMs, int $width, string $name, string $recipe, int $duration): string
    {
        $png = $this->tempPath($name . '.png');
        $seconds = $duration > 0 ? min($atMs, max(0, $duration - 250)) / 1000 : $atMs / 1000;
        try {
            Media::run($ffmpeg, ['-y', '-ss', (string) $seconds, '-i', $source, '-frames:v', '1', $png], 60);
        } catch (\Throwable) {
            Media::run($ffmpeg, ['-y', '-ss', '0', '-i', $source, '-frames:v', '1', $png], 60);
        }
        $rendered = Images::render((string) file_get_contents($png), [['op' => 'image.resize', 'width' => $width, 'fit' => 'contain']], $width, (int) $this->files->config['processing']['imageMaxPixels']);
        $this->putVariant($fileId, $tenantId, $name, $rendered, $recipe);
        @unlink($png);

        return $name;
    }

    /** @param array<string, mixed> $op @return list<string> */
    private function sprite(string $fileId, string $tenantId, string $bytes, array $op, string $recipe): array
    {
        $columns = (int) ($op['columns'] ?? 4);
        $rows = (int) ($op['rows'] ?? 2);
        $cell = (int) ($op['cellWidth'] ?? 80);
        $count = $columns * $rows;
        $stills = $this->stills($fileId, $tenantId, $bytes, [['op' => 'video.thumbnails', 'count' => $count, 'width' => $cell]], $recipe);
        $sheet = imagecreatetruecolor($columns * $cell, $rows * $cell);
        $black = imagecolorallocate($sheet, 0, 0, 0);
        imagefill($sheet, 0, 0, $black);
        $frames = [];
        foreach ($stills as $index => $name) {
            $variant = null;
            foreach ($this->files->store()->variants($fileId) as $item) {
                if ($item['name'] === $name) {
                    $variant = $item;
                }
            }
            if ($variant === null) {
                continue;
            }
            $cellBytes = $this->files->storage()->getObject((string) $variant['storage_key']);
            $im = @imagecreatefromstring($cellBytes);
            if ($im === false) {
                continue;
            }
            $col = $index % $columns;
            $row = intdiv($index, $columns);
            imagecopyresampled($sheet, $im, $col * $cell, $row * $cell, 0, 0, $cell, $cell, imagesx($im), imagesy($im));
            $frames[] = ['startMs' => $index * 1000, 'endMs' => ($index + 1) * 1000, 'x' => $col * $cell, 'y' => $row * $cell, 'w' => $cell, 'h' => $cell];
        }
        ob_start();
        imagewebp($sheet, null, 80);
        $webp = (string) ob_get_clean();
        $this->putFileVariant($fileId, $tenantId, 'sprite', $webp, 'image/webp', $recipe, $columns * $cell, $rows * $cell, null);
        $vtt = "WEBVTT\n\n";
        foreach ($frames as $frame) {
            $vtt .= $this->vttTime($frame['startMs']) . ' --> ' . $this->vttTime($frame['endMs']) . "\n";
            $vtt .= 'sprite.webp#xywh=' . $frame['x'] . ',' . $frame['y'] . ',' . $frame['w'] . ',' . $frame['h'] . "\n\n";
        }
        $this->putFileVariant($fileId, $tenantId, 'sprite-vtt', $vtt, 'text/vtt', $recipe, null, null, null);
        $json = Support::json(['image' => 'sprite.webp', 'columns' => $columns, 'cellWidth' => $cell, 'cellHeight' => $cell, 'frames' => $frames]);
        $this->putFileVariant($fileId, $tenantId, 'sprite-json', $json, 'application/json', $recipe, null, null, null);

        return array_merge($stills, ['sprite', 'sprite-vtt', 'sprite-json']);
    }

    private function vttTime(int $ms): string
    {
        $hours = intdiv($ms, 3_600_000);
        $ms %= 3_600_000;
        $minutes = intdiv($ms, 60_000);
        $ms %= 60_000;
        $seconds = intdiv($ms, 1000);
        $milli = $ms % 1000;

        return sprintf('%02d:%02d:%02d.%03d', $hours, $minutes, $seconds, $milli);
    }

    /** @param array<string, mixed> $op @return list<string> */
    private function pdfPages(string $fileId, string $tenantId, string $bytes, array $op, string $recipe): array
    {
        if (!Media::available('pdftoppm')) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'PDF page images need pdftoppm from Poppler.']);
        }
        $parsed = Documents::pdfText($bytes);
        $count = max(1, count($parsed['pages']));
        $pages = $op['pages'] ?? null;
        if (!is_array($pages) || $pages === []) {
            if ($count > 50) {
                throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'pdf.pages needs an explicit page list when the PDF has more than 50 pages.']);
            }
            $pages = range(1, $count);
        }
        $source = $this->temp('pdf', $bytes, 'pdf');
        $names = [];
        $format = (string) ($op['format'] ?? 'png');
        $dpi = (int) ($op['dpi'] ?? 72);
        $width = isset($op['width']) ? (int) $op['width'] : 0;
        foreach ($pages as $page) {
            $dir = sys_get_temp_dir() . '/fvpage-' . bin2hex(random_bytes(3));
            mkdir($dir);
            Media::run('pdftoppm', ['-png', '-r', (string) $dpi, '-f', (string) $page, '-l', (string) $page, $source, $dir . '/page'], 20);
            $pngs = glob($dir . '/*.png') ?: [];
            if ($pngs === []) {
                throw \Filevora\fail('PROCESSOR_UNAVAILABLE');
            }
            $raw = (string) file_get_contents($pngs[0]);
            $ops = $width > 0 ? [['op' => 'image.resize', 'width' => $width, 'fit' => 'contain']] : [];
            $encode = $format === 'png' ? 'png' : ($format === 'jpeg' ? 'jpeg' : 'webp');
            $rendered = $ops === [] && $encode === 'png'
                ? ['bytes' => $raw, 'width' => Images::dimensions($raw)[0] ?? 0, 'height' => Images::dimensions($raw)[1] ?? 0, 'mime' => 'image/png']
                : Images::render($raw, $ops, $width, (int) $this->files->config['processing']['imageMaxPixels'], $encode, 80, true);
            $name = 'page-' . (int) $page;
            $this->putVariant($fileId, $tenantId, $name, $rendered, $recipe);
            $names[] = $name;
            @unlink($pngs[0]);
            @rmdir($dir);
        }
        @unlink($source);

        return $names;
    }

    private function audioFile(string $fileId, string $tenantId, string $bytes, string $name, string $format, int $bitrate, bool $loudnorm): void
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->temp('aud', $bytes, 'bin');
        $ext = match ($format) {
            'mp3' => 'mp3',
            'ogg' => 'ogg',
            'wav' => 'wav',
            default => 'm4a',
        };
        $dest = $this->tempPath($name . '.' . $ext);
        $args = ['-y', '-i', $source, '-vn'];
        if ($loudnorm) {
            array_push($args, '-af', 'loudnorm=I=-23:TP=-1.5:LRA=11:print_format=summary');
        }
        if ($format === 'mp3') {
            array_push($args, '-c:a', 'libmp3lame', '-b:a', $bitrate . 'k');
            $mime = 'audio/mpeg';
        } elseif ($format === 'ogg') {
            array_push($args, '-c:a', 'libopus', '-b:a', $bitrate . 'k');
            $mime = 'audio/ogg';
        } elseif ($format === 'wav') {
            array_push($args, '-c:a', 'pcm_s16le');
            $mime = 'audio/wav';
        } else {
            array_push($args, '-c:a', 'aac', '-b:a', $bitrate . 'k');
            $mime = 'audio/mp4';
        }
        $args[] = $dest;
        Media::run($ffmpeg, $args, (int) $this->files->config['queue']['timeoutSeconds']);
        $this->putFileVariant($fileId, $tenantId, $name, (string) file_get_contents($dest), $mime, 'web-optimized', null, null, null);
        @unlink($source);
        @unlink($dest);
    }

    /** @param array<string, mixed> $op @return list<string> */
    private function waveform(string $fileId, string $tenantId, string $bytes, array $op, string $recipe): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $width = (int) ($op['width'] ?? 640);
        $height = (int) ($op['height'] ?? 120);
        $peaks = (int) ($op['peaks'] ?? 100);
        $source = $this->temp('aud', $bytes, 'bin');
        $png = $this->tempPath('wave.png');
        Media::run($ffmpeg, ['-y', '-i', $source, '-filter_complex', 'aformat=channel_layouts=mono,showwavespic=s=' . $width . 'x' . $height . ':colors=0x1f6feb', '-frames:v', '1', $png], 60);
        $this->putFileVariant($fileId, $tenantId, 'waveform', (string) file_get_contents($png), 'image/png', $recipe, $width, $height, null);
        $raw = $this->tempPath('peaks.f32');
        Media::run($ffmpeg, ['-y', '-i', $source, '-ac', '1', '-ar', '8000', '-f', 'f32le', $raw], 60);
        $samples = unpack('g*', (string) file_get_contents($raw)) ?: [];
        $sampleList = array_values($samples);
        $bucket = max(1, (int) floor(count($sampleList) / max(1, $peaks)));
        $points = [];
        for ($i = 0; $i < $peaks; $i++) {
            $slice = array_slice($sampleList, $i * $bucket, $bucket);
            if ($slice === []) {
                $points[] = ['min' => 0, 'max' => 0];
                continue;
            }
            $points[] = ['min' => round(min($slice), 3), 'max' => round(max($slice), 3)];
        }
        $this->putFileVariant($fileId, $tenantId, 'waveform-json', Support::json(['width' => $width, 'height' => $height, 'peaks' => $points]), 'application/json', $recipe, null, null, null);
        @unlink($source);
        @unlink($png);
        @unlink($raw);

        return ['waveform', 'waveform-json'];
    }

    private function audioDescribe(string $bytes): string
    {
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffprobe)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->temp('aud', $bytes, 'bin');
        $probe = Media::probe($ffprobe, $source);
        @unlink($source);
        $audio = null;
        foreach ($probe['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'audio') {
                $audio = $stream;
                break;
            }
        }

        return Support::json([
            'durationMs' => Media::durationMs($probe) ?: null,
            'audioCodec' => $audio['codec_name'] ?? null,
            'sampleRate' => isset($audio['sample_rate']) ? (int) $audio['sample_rate'] : null,
            'channels' => isset($audio['channels']) ? (int) $audio['channels'] : null,
            'bitRate' => isset($probe['format']['bit_rate']) ? (int) $probe['format']['bit_rate'] : null,
        ]);
    }

    private function officePdf(string $bytes, string $mime): string
    {
        if (!Media::available('soffice')) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'Office conversion needs LibreOffice (soffice).']);
        }
        $ext = match ($mime) {
            'application/msword' => 'doc',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            default => 'docx',
        };
        $dir = sys_get_temp_dir() . '/fvoffice-' . bin2hex(random_bytes(3));
        mkdir($dir);
        $source = $dir . '/input.' . $ext;
        file_put_contents($source, $bytes);
        Media::run('soffice', ['--headless', '--convert-to', 'pdf', '--outdir', $dir, $source], 60);
        $pdfs = glob($dir . '/*.pdf') ?: [];
        if ($pdfs === []) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE');
        }
        $pdf = (string) file_get_contents($pdfs[0]);
        if (!str_starts_with($pdf, '%PDF-')) {
            throw \Filevora\fail('FFMPEG_FAILED', ['message' => 'LibreOffice did not write a PDF.']);
        }
        @unlink($source);
        @unlink($pdfs[0]);
        @rmdir($dir);

        return $pdf;
    }

    /** @param list<array<string, mixed>> $ops */
    private function onlyImage(array $ops): bool
    {
        foreach ($ops as $op) {
            if (!str_starts_with((string) ($op['op'] ?? ''), 'image.')) {
                return false;
            }
        }

        return $ops !== [];
    }

    /** @param list<array<string, mixed>> $ops */
    private function has(array $ops, string $name): bool
    {
        foreach ($ops as $op) {
            if (($op['op'] ?? '') === $name) {
                return true;
            }
        }

        return false;
    }

    private function temp(string $prefix, string $bytes, string $ext): string
    {
        $path = $this->tempPath($prefix . '.' . $ext);
        file_put_contents($path, $bytes);

        return $path;
    }

    private function tempPath(string $name): string
    {
        return rtrim((string) $this->files->config['processing']['tempDir'], '/') . '/filevora-' . bin2hex(random_bytes(4)) . '-' . $name;
    }
}
