<?php

declare(strict_types=1);

namespace Filevora\Worker;

use Filevora\Mime;
use Filevora\Presets\Presets;
use Filevora\Processors\Documents;
use Filevora\Processors\Images;
use Filevora\Processors\Media;
use Filevora\Processors\MediaLibrary;
use Filevora\Server\FileService;
use Filevora\Storage\Keys;
use Filevora\Support;
use Filevora\Webhooks\Webhook;

/**
 * Executes one processing job. Called inline in test sync mode and by the worker.
 *
 * Sources and outputs of audio, video, PDF, and Office work are files on disk, so
 * large media never has to fit in memory. While FFmpeg encodes video or audio,
 * `-progress pipe:1` emits timestamps that are persisted to the queue's progress
 * store so HTTP clients receive live percentage and ETA updates.
 */
final class Pipeline
{
    /** Job types that ignore the schema version check. */
    private const UNVERSIONED = ['describe', 'retention', 'webhook', 'test.hold'];

    /** @var list<string> Scratch files and directories removed after each job. */
    private array $scratch = [];

    /** @var array<string, string> Source object key to local copy, reused within one job. */
    private array $sources = [];

    private ?Job $currentJob = null;

    public function __construct(private FileService $files)
    {
    }

    public function run(Job $job): array
    {
        if (!in_array($job->type, self::UNVERSIONED, true) && $job->schemaVersion > Support::JOB_SCHEMA_VERSION) {
            throw \Filevora\fail('JOB_VERSION_UNSUPPORTED');
        }
        $this->currentJob = $job;
        try {
            return match ($job->type) {
                'preset' => $this->preset($job),
                'transform', 'recipe' => $this->transform($job),
                'webhook' => $this->webhook($job),
                'describe' => $this->describe($job),
                'import' => $this->files->finishImport($job->fileId),
                'pdf.merge' => $this->merge($job),
                'pdf.split' => $this->split($job),
                'retention' => $this->files->retentionSweep(['dryRun' => (bool) ($job->payload['dryRun'] ?? false)], [
                    'principal' => ['id' => 'system', 'tenantId' => $job->tenantId !== '' ? $job->tenantId : 'system'],
                ]),
                'test.hold' => $this->hold($job),
                default => throw \Filevora\fail('INVALID_RECIPE', ['message' => 'Unknown job type ' . $job->type . '.']),
            };
        } catch (\Throwable $error) {
            if (!in_array($job->type, ['webhook', 'retention', 'describe'], true)) {
                $this->files->markFailed($job->fileId, $error);
            }
            if ($job->type === 'describe' && !$this->descriptionWillRetry($job, $error)) {
                $this->files->markDescriptionFailed($job->fileId, $error);
            }

            throw $error;
        } finally {
            $this->files->queue()->recordRunnerPid($job->id, null);
            if (!in_array($job->type, ['webhook', 'retention', 'describe'], true)) {
                $this->files->queue()->clearProgress($job->fileId);
            }
            $this->currentJob = null;
            $this->cleanup();
        }
    }

    /**
     * A retryable failure with attempts left leaves the description `pending`, so clients never see
     * `failed` for a description that then succeeds. The worker retries under the same rule as
     * Queue::fail(). Sync mode never retries.
     */
    private function descriptionWillRetry(Job $job, \Throwable $error): bool
    {
        if (($this->files->config['processing']['mode'] ?? '') === 'sync') {
            return false;
        }

        return $error instanceof \Filevora\Errors\FileSdkError && $error->retryable && $job->attempts < $job->maxAttempts;
    }

    private function preset(Job $job): array
    {
        $fileId = $job->fileId;
        $row = $this->files->store()->getAsset($fileId);
        if ($row === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $preset = (string) ($job->payload['preset'] ?? $row['preset'] ?? 'web-optimized');
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $tenant = (string) $row['tenant_id'];
        $key = (string) $row['original_object_key'];
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        $names = match ($preset) {
            'web-optimized' => $this->legacy($fileId, $tenant, $mime, $key),
            'media-library' => MediaLibrary::publish($this->files, $fileId, $tenant, $mime, $key),
            default => $this->named($fileId, $tenant, $preset, $mime, $key),
        };
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);
        $this->files->emitWebhook($fileId, 'processing.completed');
        $this->files->invalidateDeliveryCache($tenant, $fileId);
        $this->files->maybeDescribe($fileId, true);

        return ['variants' => $names, 'processingState' => 'ready'];
    }

    /** @return list<string> */
    private function legacy(string $fileId, string $tenantId, string $mime, string $key): array
    {
        $config = $this->files->config;
        $thumb = (int) $config['defaults']['thumbnailWidth'];
        $max = (int) $config['processing']['imageMaxPixels'];
        if (str_starts_with($mime, 'image/')) {
            $bytes = $this->bytes($key);
            $names = [];
            foreach (['thumbnail' => $thumb, 'optimized' => 1280, 'hd' => 1920] as $name => $width) {
                $rendered = Images::render($bytes, [['op' => 'image.resize', 'width' => $width, 'fit' => 'contain']], $thumb, $max, 'webp', 80, true);
                $this->putVariant($fileId, $tenantId, $name, $rendered, 'web-optimized');
                $names[] = $name;
            }

            return $names;
        }
        if (str_starts_with($mime, 'video/')) {
            return $this->legacyVideo($fileId, $tenantId, $key);
        }
        if (str_starts_with($mime, 'audio/')) {
            $this->audioFile($fileId, $tenantId, $key, 'optimized', 'aac', 128, false, 'web-optimized');

            return ['optimized'];
        }

        return [];
    }

    /** @return list<string> */
    private function legacyVideo(string $fileId, string $tenantId, string $key): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg) || !Media::available($ffprobe)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->source($key, 'src', 'bin');
        $probe = Media::probe($ffprobe, $source);
        if (Media::isAudioOnlyProbe(Media::summarize($probe))) {
            $this->files->store()->updateAsset($fileId, [
                'detected_mime' => 'audio/webm',
                'updated_at' => Support::nowIso(),
            ]);
            $this->audioFile($fileId, $tenantId, $key, 'optimized', 'aac', 128, false, 'web-optimized');

            return ['optimized'];
        }
        $duration = Media::durationMs($probe);
        $maxDuration = (int) $this->files->config['processing']['videoMaxDurationSeconds'];
        if ($duration > $maxDuration * 1000) {
            throw \Filevora\fail('INVALID_RECIPE', ['message' => 'The video is longer than videoMaxDurationSeconds.']);
        }
        $size = Media::videoSize($probe);
        $maxHeight = (int) $this->files->config['processing']['videoMaxOutputHeight'];
        $needsHd = $size['height'] > 720 && $maxHeight >= 1080;
        $thumb = (int) $this->files->config['defaults']['thumbnailWidth'];
        $hasWebp = Media::hasWebpEncoder($ffmpeg);
        $frame = $this->scratchPath('frame', $hasWebp ? 'webp' : 'png');
        $frameArgs = ['-y', '-ss', '0', '-i', $source, '-frames:v', '1'];
        if ($hasWebp) {
            array_push($frameArgs, '-c:v', 'libwebp');
        }
        Media::run($ffmpeg, [...$frameArgs, $frame], 60, $this->mediaHooks($fileId, 0));
        $rendered = Images::render((string) file_get_contents($frame), [['op' => 'image.resize', 'width' => $thumb, 'fit' => 'contain']], $thumb, (int) $this->files->config['processing']['imageMaxPixels']);
        $this->putVariant($fileId, $tenantId, 'thumbnail', $rendered, 'web-optimized');

        $timeout = (int) $this->files->config['queue']['timeoutSeconds'];
        $optimized = $this->scratchPath('opt', 'mp4');
        Media::run(
            $ffmpeg,
            ['-y', '-i', $source, '-vf', "scale=-2:'min(720,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', '-progress', 'pipe:1', '-nostats', $optimized],
            $timeout,
            $this->mediaHooks($fileId, $duration, 0.0, $needsHd ? 0.5 : 1.0),
        );
        $optProbe = Media::probe($ffprobe, $optimized);
        $optSize = Media::videoSize($optProbe);
        $this->publishFile($fileId, $tenantId, 'optimized', $optimized, 'video/mp4', 'web-optimized', $optSize['width'] ?: null, $optSize['height'] ?: null, Media::durationMs($optProbe) ?: $duration);
        $names = ['thumbnail', 'optimized'];
        if ($needsHd) {
            $hd = $this->scratchPath('hd', 'mp4');
            Media::run(
                $ffmpeg,
                ['-y', '-i', $source, '-vf', "scale=-2:'min(1080,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', '-progress', 'pipe:1', '-nostats', $hd],
                $timeout,
                $this->mediaHooks($fileId, $duration, 0.5, 0.5),
            );
            $hdProbe = Media::probe($ffprobe, $hd);
            $hdSize = Media::videoSize($hdProbe);
            $this->publishFile($fileId, $tenantId, 'hd', $hd, 'video/mp4', 'web-optimized', $hdSize['width'] ?: null, $hdSize['height'] ?: null, Media::durationMs($hdProbe) ?: $duration);
            $names[] = 'hd';
        }

        return $names;
    }

    /** @return list<string> */
    private function named(string $fileId, string $tenantId, string $preset, string $mime, string $key): array
    {
        $def = Presets::get($preset, $this->files->config['presets']);
        $names = [];
        foreach ($def['versions'] ?? [] as $version) {
            $ops = $version['ops'] ?? [];
            $base = (string) ($version['name'] ?? $preset);
            $op = (string) ($ops[0]['op'] ?? '');
            if (str_starts_with($op, 'image.') || $this->onlyImage($ops)) {
                $rendered = Images::render($this->bytes($key), $ops, (int) $this->files->config['defaults']['thumbnailWidth'], (int) $this->files->config['processing']['imageMaxPixels']);
                $this->putVariant($fileId, $tenantId, $base, $rendered, $preset);
                $names[] = $base;

                continue;
            }
            if (str_starts_with($op, 'video.resize') || $op === 'video.trim' || $this->has($ops, 'video.resize') || $this->has($ops, 'video.trim')) {
                $names[] = $this->transcode($fileId, $tenantId, $base, $key, $ops, $preset);

                continue;
            }
            if ($op === 'video.poster' || $op === 'video.thumbnails') {
                array_push($names, ...$this->stills($fileId, $tenantId, $key, $ops, $preset));

                continue;
            }
            if ($op === 'video.sprite') {
                array_push($names, ...$this->sprite($fileId, $tenantId, $key, $ops[0], $preset));

                continue;
            }
            if ($op === 'pdf.text') {
                $parsed = Documents::pdfText($this->bytes($key));
                $json = Support::json(['metadata' => $parsed['metadata'], 'pages' => $parsed['pages']]);
                $this->putFileVariant($fileId, $tenantId, 'text', $json, 'application/json', $preset, null, null, null);
                $names[] = 'text';

                continue;
            }
            if ($op === 'pdf.pages') {
                array_push($names, ...$this->pdfPages($fileId, $tenantId, $key, $ops[0], $preset));

                continue;
            }
            if ($op === 'audio.transcode' || $op === 'audio.loudnorm') {
                $format = (string) ($ops[0]['format'] ?? 'aac');
                $name = $op === 'audio.loudnorm' ? 'normalized' : $format;
                $this->audioFile($fileId, $tenantId, $key, $name, $format, (int) ($ops[0]['bitrateKbps'] ?? 128), $op === 'audio.loudnorm', $preset);
                $names[] = $name;

                continue;
            }
            if ($op === 'audio.waveform') {
                array_push($names, ...$this->waveform($fileId, $tenantId, $key, $ops[0], $preset));

                continue;
            }
            if ($op === 'audio.describe') {
                $json = $this->audioDescribe($key);
                $this->putFileVariant($fileId, $tenantId, 'describe', $json, 'application/json', $preset, null, null, null);
                $names[] = 'describe';

                continue;
            }
            if ($op === 'office.toPdf') {
                $pdf = $this->officePdf($key, $mime);
                $this->publishFile($fileId, $tenantId, 'pdf', $pdf, 'application/pdf', $preset, null, null, null);
                $names[] = 'pdf';
            }
        }

        return $names;
    }

    private function transform(Job $job): array
    {
        $payload = $job->payload;
        $fileId = (string) ($payload['targetFileId'] ?? $job->fileId);
        $sourceKey = (string) ($payload['sourceKey'] ?? '');
        $ops = is_array($payload['operations'] ?? null) ? $payload['operations'] : [];
        $mime = (string) ($payload['mime'] ?? 'application/octet-stream');
        $row = $this->files->store()->getAsset($fileId);
        $tenant = (string) ($row['tenant_id'] ?? $job->tenantId);
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        if (str_starts_with($mime, 'image/') || Mime::family($mime) === 'image') {
            $format = $mime === 'image/jpeg' ? 'jpeg' : 'png';
            $rendered = Images::render($this->bytes($sourceKey), $ops, (int) $this->files->config['defaults']['thumbnailWidth'], (int) $this->files->config['processing']['imageMaxPixels'], $format, $format === 'jpeg' ? 90 : 80, false);
            $key = Keys::originalKey($tenant, $fileId, $rendered['mime']);
            $stored = $this->files->storage()->putObject($key, $rendered['bytes'], $rendered['mime']);
            $this->markOriginal($fileId, $key, $stored, $rendered['mime'], 'ready', true);
        } elseif ($mime === 'application/pdf') {
            $source = $this->source($sourceKey, 'pdf', 'pdf');
            $dest = $this->scratchPath('out', 'pdf');
            $remove = [];
            foreach ($ops as $op) {
                if (($op['op'] ?? '') === 'pdf.removePages') {
                    $remove = array_merge($remove, $op['pages'] ?? []);
                }
            }
            Documents::removePdfPages($source, $remove, $dest);
            $key = Keys::originalKey($tenant, $fileId, 'application/pdf');
            $stored = $this->files->storage()->putObjectFile($key, $dest, 'application/pdf');
            $this->markOriginal($fileId, $key, $stored, 'application/pdf', 'ready', true);
        } else {
            $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
            $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
            if (!Media::available($ffmpeg)) {
                throw \Filevora\fail('FFMPEG_NOT_FOUND');
            }
            $source = $this->source($sourceKey, 'media', 'bin');
            $duration = Media::available($ffprobe) ? Media::durationMs(Media::probe($ffprobe, $source)) : 0;
            $dest = $this->scratchPath('out', 'mp4');
            [$filters, $ss, $to] = $this->trimAndFilters($ops);
            if ($ss !== null && $to !== null && $to > $ss) {
                $duration = (int) round(($to - $ss) * 1000);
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
            array_push($args, '-c:v', 'libx264', '-preset', 'veryfast', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', '-progress', 'pipe:1', '-nostats', $dest);
            Media::run($ffmpeg, $args, (int) $this->files->config['queue']['timeoutSeconds'], $this->mediaHooks($fileId, $duration));
            $key = Keys::originalKey($tenant, $fileId, 'video/mp4');
            $stored = $this->files->storage()->putObjectFile($key, $dest, 'video/mp4');
            $this->markOriginal($fileId, $key, $stored, 'video/mp4', 'ready', true);
        }
        $this->files->emitWebhook($fileId, 'transform.completed');
        $this->files->maybeDescribe($fileId, true);

        return ['variants' => ['_original'], 'processingState' => 'ready'];
    }

    /**
     * @param array{bytes:int,checksum:?string} $stored
     */
    private function markOriginal(string $fileId, string $key, array $stored, string $mime, string $processingState, bool $verifyUpload): void
    {
        $update = [
            'detected_mime' => $mime,
            'bytes' => $stored['bytes'],
            'checksum' => $stored['checksum'],
            'original_object_key' => $key,
            'processing_state' => $processingState,
            'updated_at' => Support::nowIso(),
        ];
        if ($verifyUpload) {
            $update['upload_state'] = 'verified';
        }
        $this->files->store()->updateAsset($fileId, $update);
    }

    /** @param list<array<string, mixed>> $ops @return array{0:list<string>,1:?float,2:?float} */
    private function trimAndFilters(array $ops): array
    {
        $filters = [];
        $ss = null;
        $to = null;
        foreach ($ops as $op) {
            if (($op['op'] ?? '') === 'video.resize') {
                $height = (int) $op['height'];
                if ($height > (int) $this->files->config['processing']['videoMaxOutputHeight']) {
                    throw \Filevora\fail('INVALID_RECIPE');
                }
                $filters[] = isset($op['width']) ? 'scale=' . (int) $op['width'] . ':' . $height : 'scale=-2:' . $height;
            }
            if (($op['op'] ?? '') === 'video.crop') {
                $filters[] = 'crop=' . (int) $op['width'] . ':' . (int) $op['height'] . ':' . (int) $op['x'] . ':' . (int) $op['y'];
            }
            if (($op['op'] ?? '') === 'video.trim') {
                $ss = ((int) $op['startMs']) / 1000;
                $to = ((int) $op['endMs']) / 1000;
            }
        }

        return [$filters, $ss, $to];
    }

    private function webhook(Job $job): array
    {
        $payload = $job->payload;
        $url = (string) ($payload['url'] ?? '');
        $secret = (string) ($payload['secret'] ?? '');
        $body = (string) ($payload['body'] ?? '');
        if ($url === '' || $secret === '' || $body === '') {
            return ['delivered' => false];
        }
        $ok = Webhook::post($url, $secret, (string) ($payload['event'] ?? 'processing.completed'), $body, $this->files->httpClient());

        return ['delivered' => $ok];
    }

    private function describe(Job $job): array
    {
        $this->files->runDescription($job->fileId, (bool) ($job->payload['allowOriginal'] ?? false));

        return ['described' => true];
    }

    private function merge(Job $job): array
    {
        $fileId = $job->fileId;
        $row = $this->files->store()->getAsset($fileId);
        if ($row === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $this->files->store()->updateAsset($fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        $paths = [];
        foreach ($job->payload['sourceIds'] ?? [] as $sourceId) {
            $source = $this->files->store()->getAsset((string) $sourceId);
            if ($source === null || empty($source['original_object_key'])) {
                throw \Filevora\fail('ASSET_NOT_FOUND');
            }
            $paths[] = $this->source((string) $source['original_object_key'], 'pdf', 'pdf');
        }
        $dest = $this->scratchPath('merged', 'pdf');
        Documents::mergePdfs($paths, $dest);
        $key = Keys::originalKey((string) $row['tenant_id'], $fileId, 'application/pdf');
        $stored = $this->files->storage()->putObjectFile($key, $dest, 'application/pdf');
        $this->markOriginal($fileId, $key, $stored, 'application/pdf', 'ready', true);
        $this->files->emitWebhook($fileId, 'processing.completed');
        $this->files->maybeDescribe($fileId, true);

        return ['assetId' => $fileId, 'processingState' => 'ready'];
    }

    private function split(Job $job): array
    {
        $source = $this->files->store()->getAsset($job->fileId);
        if ($source === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $this->files->store()->updateAsset($job->fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        $path = $this->source((string) $source['original_object_key'], 'pdf', 'pdf');
        $ids = [];
        foreach ($job->payload['outputs'] ?? [] as $output) {
            $dest = $this->scratchPath('split', 'pdf');
            Documents::splitPdf($path, array_map('intval', $output['pages'] ?? []), $dest);
            $assetId = (string) $output['assetId'];
            $target = $this->files->store()->getAsset($assetId);
            if ($target === null) {
                throw \Filevora\fail('ASSET_NOT_FOUND');
            }
            $key = Keys::originalKey((string) $target['tenant_id'], $assetId, 'application/pdf');
            $stored = $this->files->storage()->putObjectFile($key, $dest, 'application/pdf');
            $this->markOriginal($assetId, $key, $stored, 'application/pdf', 'ready', true);
            $ids[] = $assetId;
        }
        $this->files->store()->updateAsset($job->fileId, ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);
        $this->files->emitWebhook($job->fileId, 'processing.completed');
        foreach ($ids as $outputId) {
            $this->files->maybeDescribe($outputId, true);
        }

        return ['assetIds' => $ids, 'processingState' => 'ready'];
    }

    private function hold(Job $job): array
    {
        if (($this->files->config['env'] ?? '') !== 'test') {
            throw \Filevora\fail('INVALID_RECIPE');
        }
        $this->files->store()->updateAsset($job->fileId, ['processing_state' => 'processing', 'updated_at' => Support::nowIso()]);
        $delayMs = min((int) ($job->payload['delayMs'] ?? 0), 10000);
        $steps = is_array($job->payload['steps'] ?? null) ? $job->payload['steps'] : [];
        if ($steps !== []) {
            $startedAtMs = (int) round(microtime(true) * 1000) - 250;
            $sliceMs = max(1, intdiv($delayMs, count($steps) + 1));
            foreach ($steps as $ratio) {
                if ($this->isCancelled()) {
                    throw \Filevora\fail('CANCELLED');
                }
                $this->files->queue()->recordProgress($job->fileId, (float) $ratio, $startedAtMs);
                usleep($sliceMs * 1000);
            }
        } elseif ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
        $this->files->store()->updateAsset($job->fileId, ['processing_state' => 'ready', 'updated_at' => Support::nowIso()]);

        return ['held' => true];
    }

    /** @param array{bytes:string,width:int,height:int,mime:string} $rendered */
    private function putVariant(string $fileId, string $tenantId, string $name, array $rendered, string $recipe): void
    {
        $this->putFileVariant($fileId, $tenantId, $name, $rendered['bytes'], $rendered['mime'], $recipe, $rendered['width'], $rendered['height'], null);
    }

    private function putFileVariant(string $fileId, string $tenantId, string $name, string $bytes, string $mime, string $recipe, ?int $width, ?int $height, ?int $duration): void
    {
        if ($this->variantReady($fileId, $name, $recipe)) {
            return;
        }
        $key = Keys::objectKey($tenantId, $fileId, $name, Mime::extensionForMime($mime));
        $stored = $this->files->storage()->putObject($key, $bytes, $mime);
        $this->recordVariant($fileId, $name, $recipe, $key, $mime, $stored, $width, $height, $duration);
    }

    private function publishFile(string $fileId, string $tenantId, string $name, string $path, string $mime, string $recipe, ?int $width, ?int $height, ?int $duration): void
    {
        if ($this->variantReady($fileId, $name, $recipe)) {
            return;
        }
        $key = Keys::objectKey($tenantId, $fileId, $name, Mime::extensionForMime($mime));
        $stored = $this->files->storage()->putObjectFile($key, $path, $mime);
        $this->recordVariant($fileId, $name, $recipe, $key, $mime, $stored, $width, $height, $duration);
    }

    private function variantReady(string $fileId, string $name, string $recipe): bool
    {
        foreach ($this->files->store()->variants($fileId) as $existing) {
            if ($existing['name'] === $name && $existing['recipe_id'] === $recipe && (int) $existing['recipe_version'] === 1 && ($existing['status'] ?? '') === 'ready') {
                return true;
            }
        }

        return false;
    }

    /** @param array{bytes:int,checksum:string} $stored */
    private function recordVariant(string $fileId, string $name, string $recipe, string $key, string $mime, array $stored, ?int $width, ?int $height, ?int $duration): void
    {
        $this->files->store()->insertVariant([
            'id' => Support::createId('variant'),
            'file_id' => $fileId,
            'name' => $name,
            'recipe_id' => $recipe,
            'recipe_version' => 1,
            'storage_key' => $key,
            'mime' => $mime,
            'bytes' => $stored['bytes'],
            'checksum' => $stored['checksum'],
            'width' => $width,
            'height' => $height,
            'duration_ms' => $duration,
            'status' => 'ready',
            'created_at' => Support::nowIso(),
        ]);
    }

    /** @param list<array<string, mixed>> $ops */
    private function transcode(string $fileId, string $tenantId, string $name, string $key, array $ops, string $recipe): string
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->source($key, 'vid', 'bin');
        $hasProbe = Media::available($ffprobe);
        $duration = $hasProbe ? Media::durationMs(Media::probe($ffprobe, $source)) : 0;
        $dest = $this->scratchPath($name, 'mp4');
        [$filters, $ss, $to] = $this->trimAndFilters($ops);
        if ($ss !== null && $to !== null && $to > $ss) {
            $duration = (int) round(($to - $ss) * 1000);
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
        array_push($args, '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', '-progress', 'pipe:1', '-nostats', $dest);
        Media::run($ffmpeg, $args, (int) $this->files->config['queue']['timeoutSeconds'], $this->mediaHooks($fileId, $duration));
        $width = null;
        $height = null;
        $outDuration = $duration ?: null;
        if ($hasProbe) {
            $outProbe = Media::probe($ffprobe, $dest);
            $outSize = Media::videoSize($outProbe);
            $width = $outSize['width'] ?: null;
            $height = $outSize['height'] ?: null;
            $outDuration = Media::durationMs($outProbe) ?: $outDuration;
        }
        $this->publishFile($fileId, $tenantId, $name, $dest, 'video/mp4', $recipe, $width, $height, $outDuration);

        return $name;
    }

    /** @param list<array<string, mixed>> $ops @return list<string> */
    private function stills(string $fileId, string $tenantId, string $key, array $ops, string $recipe): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->source($key, 'vid', 'bin');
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

        return $names;
    }

    private function oneStill(string $fileId, string $tenantId, string $source, string $ffmpeg, int $atMs, int $width, string $name, string $recipe, int $duration): string
    {
        $png = $this->scratchPath($name, 'png');
        $seconds = $duration > 0 ? min($atMs, max(0, $duration - 250)) / 1000 : $atMs / 1000;
        try {
            Media::run($ffmpeg, ['-y', '-ss', (string) $seconds, '-i', $source, '-frames:v', '1', $png], 60);
        } catch (\Throwable) {
            Media::run($ffmpeg, ['-y', '-ss', '0', '-i', $source, '-frames:v', '1', $png], 60);
        }
        $rendered = Images::render((string) file_get_contents($png), [['op' => 'image.resize', 'width' => $width, 'fit' => 'contain']], $width, (int) $this->files->config['processing']['imageMaxPixels']);
        $this->putVariant($fileId, $tenantId, $name, $rendered, $recipe);

        return $name;
    }

    /** @param array<string, mixed> $op @return list<string> */
    private function sprite(string $fileId, string $tenantId, string $key, array $op, string $recipe): array
    {
        $columns = (int) ($op['columns'] ?? 4);
        $rows = (int) ($op['rows'] ?? 2);
        $cell = (int) ($op['cellWidth'] ?? 80);
        $count = $columns * $rows;
        $stills = $this->stills($fileId, $tenantId, $key, [['op' => 'video.thumbnails', 'count' => $count, 'width' => $cell]], $recipe);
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
            $im = @imagecreatefromstring($this->files->storage()->getObject((string) $variant['storage_key']));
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
    private function pdfPages(string $fileId, string $tenantId, string $key, array $op, string $recipe): array
    {
        if (!Media::available('pdftoppm')) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'PDF page images need pdftoppm from Poppler.']);
        }
        $source = $this->source($key, 'pdf', 'pdf');
        $parsed = Documents::pdfText((string) file_get_contents($source));
        $count = max(1, count($parsed['pages']));
        $pages = $op['pages'] ?? null;
        if (!is_array($pages) || $pages === []) {
            if ($count > 50) {
                throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'pdf.pages needs an explicit page list when the PDF has more than 50 pages.']);
            }
            $pages = range(1, $count);
        }
        $names = [];
        $format = (string) ($op['format'] ?? 'png');
        $dpi = (int) ($op['dpi'] ?? 72);
        $width = isset($op['width']) ? (int) $op['width'] : 0;
        foreach ($pages as $page) {
            $dir = $this->scratchDir('fvpage');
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
        }

        return $names;
    }

    private function audioFile(string $fileId, string $tenantId, string $key, string $name, string $format, int $bitrate, bool $loudnorm, string $recipe): void
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $source = $this->source($key, 'aud', 'bin');
        $hasProbe = Media::available($ffprobe);
        $duration = $hasProbe ? Media::durationMs(Media::probe($ffprobe, $source)) : 0;
        $ext = match ($format) {
            'mp3' => 'mp3',
            'ogg' => 'ogg',
            'wav' => 'wav',
            default => 'm4a',
        };
        $dest = $this->scratchPath($name, $ext);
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
        array_push($args, '-progress', 'pipe:1', '-nostats', $dest);
        Media::run($ffmpeg, $args, (int) $this->files->config['queue']['timeoutSeconds'], $this->mediaHooks($fileId, $duration));
        $outDuration = $hasProbe ? (Media::durationMs(Media::probe($ffprobe, $dest)) ?: ($duration ?: null)) : null;
        $this->publishFile($fileId, $tenantId, $name, $dest, $mime, $recipe, null, null, $outDuration);
    }

    /** @param array<string, mixed> $op @return list<string> */
    private function waveform(string $fileId, string $tenantId, string $key, array $op, string $recipe): array
    {
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        if (!Media::available($ffmpeg)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $width = (int) ($op['width'] ?? 640);
        $height = (int) ($op['height'] ?? 120);
        $peaks = max(1, (int) ($op['peaks'] ?? 100));
        $source = $this->source($key, 'aud', 'bin');
        $png = $this->scratchPath('wave', 'png');
        Media::run($ffmpeg, ['-y', '-i', $source, '-filter_complex', 'aformat=channel_layouts=mono,showwavespic=s=' . $width . 'x' . $height . ':colors=0x1f6feb', '-frames:v', '1', $png], 60);
        $this->publishFile($fileId, $tenantId, 'waveform', $png, 'image/png', $recipe, $width, $height, null);
        $raw = $this->scratchPath('peaks', 'f32');
        Media::run($ffmpeg, ['-y', '-i', $source, '-ac', '1', '-ar', '8000', '-f', 'f32le', $raw], 60);
        $this->putFileVariant($fileId, $tenantId, 'waveform-json', Support::json(['width' => $width, 'height' => $height, 'peaks' => $this->peaks($raw, $peaks)]), 'application/json', $recipe, null, null, null);

        return ['waveform', 'waveform-json'];
    }

    /**
     * Streams little-endian float32 samples and keeps one min and max per bucket.
     * Memory stays flat no matter how long the audio is.
     *
     * @return list<array{min:float,max:float}>
     */
    private function peaks(string $raw, int $peaks): array
    {
        $total = intdiv((int) filesize($raw), 4);
        $bucket = max(1, intdiv($total, $peaks));
        $mins = array_fill(0, $peaks, null);
        $maxs = array_fill(0, $peaks, null);
        $fh = fopen($raw, 'rb');
        if ($fh === false) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE');
        }
        $index = 0;
        while (($chunk = fread($fh, 4 * 65536)) !== false && $chunk !== '') {
            foreach (unpack('g*', $chunk) ?: [] as $sample) {
                $slot = intdiv($index, $bucket);
                if ($slot < $peaks) {
                    $mins[$slot] = $mins[$slot] === null ? $sample : min($mins[$slot], $sample);
                    $maxs[$slot] = $maxs[$slot] === null ? $sample : max($maxs[$slot], $sample);
                }
                $index++;
            }
        }
        fclose($fh);
        $points = [];
        for ($i = 0; $i < $peaks; $i++) {
            $points[] = $mins[$i] === null ? ['min' => 0.0, 'max' => 0.0] : ['min' => round((float) $mins[$i], 3), 'max' => round((float) $maxs[$i], 3)];
        }

        return $points;
    }

    private function audioDescribe(string $key): string
    {
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        if (!Media::available($ffprobe)) {
            throw \Filevora\fail('FFMPEG_NOT_FOUND');
        }
        $probe = Media::probe($ffprobe, $this->source($key, 'aud', 'bin'));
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

    /** @return string Local path to the converted PDF. */
    private function officePdf(string $key, string $mime): string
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
        $dir = $this->scratchDir('fvoffice');
        $input = $dir . '/input.' . $ext;
        $this->files->storage()->getObjectToFile($key, $input);
        Media::run('soffice', ['--headless', '--convert-to', 'pdf', '--outdir', $dir, $input], 60);
        $pdfs = glob($dir . '/*.pdf') ?: [];
        if ($pdfs === []) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE');
        }
        if (!str_starts_with((string) file_get_contents($pdfs[0], false, null, 0, 5), '%PDF-')) {
            throw \Filevora\fail('FFMPEG_FAILED', ['message' => 'LibreOffice did not write a PDF.']);
        }

        return $pdfs[0];
    }

    /**
     * Builds FFmpeg progress, runner PID, and cancellation hooks for the current job.
     *
     * @return array{
     *     durationMs: int,
     *     onPid: callable(int): void,
     *     onProgress: callable(float): void,
     *     shouldCancel: callable(): bool
     * }
     */
    private function mediaHooks(string $fileId, int $durationMs, float $sliceStart = 0.0, float $sliceWeight = 1.0): array
    {
        $jobId = $this->currentJob === null ? '' : $this->currentJob->id;
        $startedAtMs = 0;
        $lastReported = -1.0;

        return [
            'durationMs' => $durationMs,
            'onPid' => function (int $pid) use ($jobId): void {
                if ($jobId !== '') {
                    $this->files->queue()->recordRunnerPid($jobId, $pid);
                }
            },
            'onProgress' => function (float $ratio) use ($fileId, $sliceStart, $sliceWeight, &$startedAtMs, &$lastReported): void {
                if ($startedAtMs === 0) {
                    $startedAtMs = (int) round(microtime(true) * 1000);
                }
                $overall = min(1.0, max(0.0, $sliceStart + ($ratio * $sliceWeight)));
                if ($overall < 0.999 && $lastReported >= 0.0 && ($overall - $lastReported) < 0.05) {
                    return;
                }
                $lastReported = $overall;
                $this->files->queue()->recordProgress($fileId, $overall, $startedAtMs);
            },
            'shouldCancel' => fn (): bool => $this->isCancelled(),
        ];
    }

    private function isCancelled(): bool
    {
        if ($this->currentJob === null) {
            return false;
        }
        $row = $this->files->queue()->get($this->currentJob->id);

        return ($row['state'] ?? '') === 'cancelled';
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

    private function bytes(string $key): string
    {
        return $this->files->storage()->getObject($key);
    }

    /** Copies an object to a scratch file once per job and returns its path. */
    private function source(string $key, string $prefix, string $ext): string
    {
        if (isset($this->sources[$key])) {
            return $this->sources[$key];
        }
        $path = $this->scratchPath($prefix, $ext);
        $this->files->storage()->getObjectToFile($key, $path);

        return $this->sources[$key] = $path;
    }

    private function scratchPath(string $name, string $ext): string
    {
        $safe = preg_replace('/[^A-Za-z0-9_-]/', '', $name) ?: 'work';
        $path = sys_get_temp_dir() . '/fv-' . bin2hex(random_bytes(8)) . '-' . $safe . '.' . $ext;
        $this->scratch[] = $path;

        return $path;
    }

    private function scratchDir(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        if (!mkdir($dir, 0700)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $this->scratch[] = $dir;

        return $dir;
    }

    private function cleanup(): void
    {
        foreach ($this->scratch as $path) {
            if (is_dir($path)) {
                foreach (glob($path . '/*') ?: [] as $child) {
                    @unlink($child);
                }
                @rmdir($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }
        $this->scratch = [];
        $this->sources = [];
    }
}
