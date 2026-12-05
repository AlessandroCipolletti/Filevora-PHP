<?php

declare(strict_types=1);

namespace Filevora\Server;

use Filevora\Descriptions\Gemini;
use Filevora\Http\CurlClient;
use Filevora\Metadata\LiteStore;
use Filevora\Metadata\SqlStore;
use Filevora\Metadata\Store;
use Filevora\Mime;
use Filevora\Model\JobState;
use Filevora\Model\Principal;
use Filevora\Model\ProcessingState;
use Filevora\Model\UploadState;
use Filevora\Model\Visibility;
use Filevora\Presets\Presets;
use Filevora\Processors\Documents;
use Filevora\Progress\Estimate;
use Filevora\Progress\Snapshot;
use Filevora\Remote\Remote;
use Filevora\Retention\Cleanup;
use Filevora\Safety\Exif;
use Filevora\Safety\Scanner;
use Filevora\Search\Cursor;
use Filevora\Security\DeliveryCache;
use Filevora\Security\Tokens;
use Filevora\Storage\FilesystemStorage;
use Filevora\Storage\Keys;
use Filevora\Storage\S3Storage;
use Filevora\Storage\Storage;
use Filevora\Support;
use Filevora\Webhooks\Webhook;
use Filevora\Worker\Job;
use Filevora\Worker\Pipeline;
use Filevora\Worker\Queue;
use GuzzleHttp\Psr7\LimitStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * In-process Filevora API. Every HTTP route calls one of these methods.
 * The host authenticates the caller and passes a principal. Filevora does not.
 */
final class FileService
{
    /** A describe job stuck in `processing` this long no longer blocks a new one. */
    private const DESCRIBE_STALE_SECONDS = 900;

    private ?Storage $storage = null;
    private ?Store $metadata = null;
    private ?Queue $queue = null;
    private ?Pipeline $pipeline = null;

    /** @param array<string, mixed> $config */
    public function __construct(
        public readonly array $config,
        private LoggerInterface $logger = new NullLogger(),
        private ?ClientInterface $http = null,
    ) {
    }

    /** Logs ids and error codes only. Never tokens, keys, or URLs with secrets. */
    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /** The PSR-18 client used for Gemini and webhook calls. */
    public function httpClient(): ClientInterface
    {
        return $this->http ??= new CurlClient(30, 10);
    }

    public function storage(): Storage
    {
        if ($this->storage instanceof Storage) {
            return $this->storage;
        }
        $driver = $this->config['storage']['driver'];
        if ($driver === 's3') {
            $this->storage = new S3Storage($this->config['storage']['s3']);
        } else {
            $this->storage = new FilesystemStorage((string) $this->config['storage']['root']);
        }

        return $this->storage;
    }

    public function store(): Store
    {
        if ($this->metadata instanceof Store) {
            return $this->metadata;
        }
        if ($this->config['metadata']['mode'] === 'lite') {
            $this->metadata = new LiteStore($this->storage());
        } else {
            $this->metadata = SqlStore::open($this->config['metadata']);
        }

        return $this->metadata;
    }

    public function storageRoot(): string
    {
        $root = (string) $this->config['storage']['root'];
        if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $real = realpath($root);

        return $real === false ? $root : $real;
    }

    public function queue(): Queue
    {
        return $this->queue ??= new Queue($this);
    }

    public function pipeline(): Pipeline
    {
        return $this->pipeline ??= new Pipeline($this);
    }

    public function close(): void
    {
        $this->metadata?->close();
        $this->storage?->close();
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function createUploadSession(array $input, array $ctx): array
    {
        $this->assertUploadFields($input);
        $filename = Support::sanitizeFilename((string) $input['filename']);
        $mime = strtolower((string) $input['mimeType']);
        $bytes = (int) $input['bytes'];
        $policy = is_array($ctx['policy'] ?? null) ? $ctx['policy'] : [];
        $max = (int) $this->config['defaults']['maxFileBytes'];
        if (isset($policy['maxFileBytes'])) {
            $max = min($max, (int) $policy['maxFileBytes']);
        }
        if ($bytes < 1 || $bytes > $max) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
        $allow = $this->config['defaults']['allowedMimeTypes'];
        if (!empty($policy['allowedMimeTypes']) && is_array($policy['allowedMimeTypes'])) {
            if (!Mime::allowed($mime, $policy['allowedMimeTypes']) || !Mime::allowed($mime, $allow)) {
                throw \Filevora\fail('UNSUPPORTED_MIME');
            }
        } elseif (!Mime::allowed($mime, $allow)) {
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }
        $checksum = $this->normalizeChecksum($input['checksum'] ?? null);
        $metadata = $this->metadataWithWebhook($input);
        $preset = (string) ($input['preset'] ?? $this->config['defaults']['preset']);
        Presets::assertConfigured($preset, $this->config['presets']);
        $describe = $this->describeIntent($input['describe'] ?? null);
        $visibility = $this->visibility($input['visibility'] ?? null);
        $this->assertQuota($ctx, $bytes);
        $tenant = $this->tenant($ctx);
        $owner = (string) ($ctx['ownerId'] ?? ($policy['ownerId'] ?? $ctx['principal']['id']));
        if (!empty($input['idempotencyKey'])) {
            $existing = $this->store()->sessionByIdempotency($tenant, (string) $input['idempotencyKey']);
            if ($existing !== null) {
                if ((int) $existing['declared_bytes'] !== $bytes || strtolower((string) $existing['declared_mime']) !== $mime || Support::sanitizeFilename((string) $existing['filename']) !== $filename) {
                    throw \Filevora\fail('IDEMPOTENCY_CONFLICT');
                }
                if ($describe) {
                    $this->markDescribePending((string) $existing['file_id']);
                }

                return $this->presentSession($existing);
            }
        }
        $partSize = (int) $this->config['upload']['chunkBytes'];
        $partCount = (int) ceil($bytes / $partSize);
        if ($partCount > 10000) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
        $now = Support::nowIso();
        $fileId = Support::createId('file');
        $sessionId = Support::createId('upl');
        $transport = $this->config['storage']['driver'] === 's3' ? 's3-multipart' : 'chunked-http';
        $file = $this->newAsset($fileId, $tenant, $owner, $filename, $mime, $bytes, $visibility, $preset, $metadata, $now);
        $session = [
            'id' => $sessionId,
            'file_id' => $fileId,
            'tenant_id' => $tenant,
            'owner_id' => (string) $ctx['principal']['id'],
            'status' => 'authorized',
            'transport' => $transport,
            'part_size' => $partSize,
            'declared_bytes' => $bytes,
            'part_count' => $partCount,
            'expires_at' => Support::addSeconds($now, (int) $this->config['upload']['sessionTtlSeconds']),
            'idempotency_key' => $input['idempotencyKey'] ?? null,
            'declared_mime' => $mime,
            'filename' => $filename,
            'preset' => $preset,
            'metadata_json' => $metadata,
            'checksum' => $checksum,
            'created_at' => $now,
            'parts_json' => '[]',
        ];
        $this->store()->transaction(function () use ($file, $session, $describe) {
            $this->store()->insertAsset($file);
            $this->store()->saveSession($session);
            if ($describe) {
                $this->markDescribePending($file['id']);
            }
        });
        if ($transport === 's3-multipart') {
            $key = Keys::originalKey($tenant, $fileId, $mime);
            try {
                $upload = $this->s3()->createMultipartUpload($key, $mime);
            } catch (\Throwable) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            $session['storage_upload_id'] = $upload['uploadId'];
            $session['object_key'] = $key;
            $this->store()->saveSession($session);
        }

        return $this->presentSession($session);
    }

    /** @param array<string, mixed> $ctx */
    public function getUploadSession(string $sessionId, array $ctx): array
    {
        return $this->presentSession($this->requireSession($sessionId, $ctx, false));
    }

    /** @param array<string, mixed> $ctx @return array<string, string> */
    public function partUploadUrls(string $sessionId, array $ctx): array
    {
        $session = $this->requireSession($sessionId, $ctx, false);
        if (($session['transport'] ?? '') !== 's3-multipart' || empty($session['storage_upload_id']) || empty($session['object_key'])) {
            return [];
        }
        $urls = [];
        $ttl = (int) $this->config['storage']['s3']['uploadGrantTtlSeconds'];
        for ($part = 1; $part <= (int) $session['part_count']; $part++) {
            $signed = $this->s3()->signPart((string) $session['object_key'], (string) $session['storage_upload_id'], $part, $ttl);
            $urls[(string) $part] = $signed['url'];
        }

        return $urls;
    }

    /** @param array<string, mixed> $ctx @return array{partNumber:int,etag:string,bytes:int} */
    public function writePart(string $sessionId, int $partNumber, string|StreamInterface $body, array $ctx): array
    {
        $session = $this->requireSession($sessionId, $ctx, true);
        if ($partNumber < 1 || $partNumber > (int) $session['part_count']) {
            throw \Filevora\fail('UPLOAD_PART_MISSING', ['message' => 'The part number is outside the session.']);
        }
        $expected = $this->expectedPartBytes($session, $partNumber);
        $stream = is_string($body) ? Utils::streamFor($body) : $body;
        // Reads at most one byte past the expected size. An oversized part is cut off.
        $key = Keys::partKey((string) $session['tenant_id'], (string) $session['file_id'], $partNumber);
        $stored = $this->storage()->putObjectStream($key, new LimitStream($stream, $expected + 1, 0), 'application/octet-stream');
        if ($stored['bytes'] !== $expected) {
            $this->storage()->deleteObject($key);
            throw \Filevora\fail('UPLOAD_SIZE_MISMATCH');
        }
        $this->store()->savePart($sessionId, [
            'upload_session_id' => $sessionId,
            'part_number' => $partNumber,
            'etag' => $stored['etag'],
            'checksum' => $stored['checksum'],
            'bytes' => $stored['bytes'],
            'object_key' => $key,
            'completed_at' => Support::nowIso(),
        ]);
        $session['status'] = 'uploading';
        $this->store()->saveSession($session);
        $this->store()->updateAsset((string) $session['file_id'], [
            'upload_state' => 'uploading',
            'updated_at' => Support::nowIso(),
        ]);

        return ['partNumber' => $partNumber, 'etag' => $stored['etag'], 'bytes' => $stored['bytes']];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function completeUpload(string $sessionId, array $input, array $ctx): array
    {
        $session = $this->requireSession($sessionId, $ctx, false);
        if (($session['status'] ?? '') === 'verified') {
            return $this->get((string) $session['file_id'], $ctx);
        }
        $session = $this->requireSession($sessionId, $ctx, true);
        if (($session['transport'] ?? '') === 's3-multipart') {
            return $this->completeDirectUpload($sessionId, $input, $ctx);
        }
        $parts = $this->store()->parts($sessionId);
        $count = (int) $session['part_count'];
        if (count($parts) !== $count) {
            throw \Filevora\fail('UPLOAD_PART_MISSING');
        }
        $byNumber = [];
        $sum = 0;
        foreach ($parts as $part) {
            $byNumber[(int) $part['part_number']] = $part;
            $sum += (int) $part['bytes'];
        }
        for ($n = 1; $n <= $count; $n++) {
            if (!isset($byNumber[$n])) {
                throw \Filevora\fail('UPLOAD_PART_MISSING');
            }
        }
        if (!empty($input['parts']) && is_array($input['parts'])) {
            foreach ($input['parts'] as $claimed) {
                $number = (int) ($claimed['partNumber'] ?? 0);
                $etag = (string) ($claimed['etag'] ?? '');
                if (!isset($byNumber[$number]) || !hash_equals((string) $byNumber[$number]['etag'], $etag)) {
                    throw \Filevora\fail('UPLOAD_PART_MISSING');
                }
            }
        }
        if ($sum !== (int) $session['declared_bytes']) {
            throw \Filevora\fail('UPLOAD_SIZE_MISMATCH');
        }
        $prefix = $this->storage()->getObjectRange((string) $byNumber[1]['object_key'], 0, 63);
        $detected = $this->resolveDetected($prefix, (string) $session['declared_mime']);
        $this->assertDetectedSize(strlen($prefix) > 0 ? $sum : $sum, $detected);
        $keys = [];
        for ($n = 1; $n <= $count; $n++) {
            $keys[] = (string) $byNumber[$n]['object_key'];
        }
        $dest = Keys::originalKey((string) $session['tenant_id'], (string) $session['file_id'], $detected);
        $assembled = $this->storage()->concat($keys, $dest, $detected);
        if ($assembled['bytes'] !== (int) $session['declared_bytes']) {
            $this->storage()->deleteObject($dest);
            throw \Filevora\fail('UPLOAD_SIZE_MISMATCH');
        }
        $stripped = $this->applyExifStrip($dest, $detected);
        if ($stripped !== null) {
            $assembled = $stripped;
        }
        $expected = $this->normalizeChecksum($input['checksum'] ?? ($session['checksum'] ?? null));
        if ($expected !== null && !hash_equals($expected, (string) $assembled['checksum'])) {
            $this->storage()->deleteObject($dest);
            throw \Filevora\fail('CHECKSUM_MISMATCH');
        }
        $now = Support::nowIso();
        $this->store()->updateAsset((string) $session['file_id'], [
            'detected_mime' => $detected,
            'bytes' => $assembled['bytes'],
            'checksum' => $assembled['checksum'],
            'original_object_key' => $dest,
            'upload_state' => 'verified',
            'updated_at' => $now,
        ]);
        $session['status'] = 'verified';
        $this->store()->saveSession($session);
        foreach ($keys as $key) {
            $this->storage()->deleteObject($key);
        }
        $this->afterVerified((string) $session['file_id'], $ctx);

        return $this->get((string) $session['file_id'], $ctx);
    }

    /** @param array<string, mixed> $ctx */
    public function abortUpload(string $sessionId, array $ctx): void
    {
        $session = $this->requireSession($sessionId, $ctx, false);
        if (($session['status'] ?? '') === 'verified') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'A verified upload cannot be aborted.']);
        }
        foreach ($this->store()->parts($sessionId) as $part) {
            if (!empty($part['object_key'])) {
                $this->storage()->deleteObject((string) $part['object_key']);
            }
        }
        $session['status'] = 'aborted';
        $this->store()->saveSession($session);
        $now = Support::nowIso();
        $this->store()->updateAsset((string) $session['file_id'], [
            'upload_state' => 'aborted',
            'deleted_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function createDirectUpload(array $input, array $ctx): array
    {
        if ($this->config['storage']['driver'] !== 's3') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Direct upload needs S3 storage. Set storage.driver to s3 or FILES_S3_BUCKET.']);
        }
        $this->assertUploadFields($input);
        $bytes = (int) $input['bytes'];
        $mime = (string) $input['mimeType'];
        if ($bytes < 1 || $bytes > (int) $this->config['defaults']['maxFileBytes']) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
        if (!Mime::allowed($mime, $this->config['defaults']['allowedMimeTypes'])) {
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }
        $preset = (string) ($input['preset'] ?? $this->config['defaults']['preset']);
        if (isset($input['preset'])) {
            Presets::assertConfigured($preset, $this->config['presets']);
        }
        $describe = $this->describeIntent($input['describe'] ?? null);
        $mode = (string) ($input['mode'] ?? ($bytes >= (int) $this->config['storage']['s3']['multipartThresholdBytes'] ? 'multipart' : 'single'));
        $partSize = $mode === 'single' ? $bytes : (int) $this->config['upload']['chunkBytes'];
        $partCount = $mode === 'single' ? 1 : (int) ceil($bytes / $partSize);
        if ($partCount > 10000) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
        $now = Support::nowIso();
        $tenant = $this->tenant($ctx);
        $fileId = Support::createId('file');
        $sessionId = Support::createId('upl');
        $metadata = $this->hostMetadataJson($input);
        $file = $this->newAsset($fileId, $tenant, (string) $ctx['principal']['id'], Support::sanitizeFilename((string) $input['filename']), $mime, $bytes, 'private', $preset, $metadata, $now);
        $session = [
            'id' => $sessionId,
            'file_id' => $fileId,
            'tenant_id' => $tenant,
            'owner_id' => (string) $ctx['principal']['id'],
            'status' => 'authorized',
            'transport' => $mode === 'single' ? 's3-put' : 's3-multipart',
            'part_size' => $partSize,
            'declared_bytes' => $bytes,
            'part_count' => $partCount,
            'expires_at' => Support::addSeconds($now, (int) $this->config['upload']['sessionTtlSeconds']),
            'idempotency_key' => null,
            'declared_mime' => $mime,
            'filename' => $file['original_name'],
            'preset' => $preset,
            'metadata_json' => $metadata,
            'checksum' => null,
            'created_at' => $now,
            'parts_json' => '[]',
        ];
        $this->store()->insertAsset($file);
        $this->store()->saveSession($session);
        if ($describe) {
            $this->markDescribePending($fileId);
        }
        $key = Keys::originalKey($tenant, $fileId, $mime);
        $ttl = (int) $this->config['storage']['s3']['uploadGrantTtlSeconds'];
        try {
            if ($mode === 'single') {
                $signed = $this->s3()->signPut($key, $mime, $bytes, $ttl);
                $session['object_key'] = $key;
                $this->store()->saveSession($session);

                return [
                    'mode' => 'single',
                    'sessionId' => $sessionId,
                    'fileId' => $fileId,
                    'key' => $key,
                    'expiresAt' => $signed['expiresAt'],
                    'url' => $signed['url'],
                    'headers' => $signed['headers'],
                ];
            }
            $created = $this->s3()->createMultipartUpload($key, $mime);
            $session['object_key'] = $key;
            $session['storage_upload_id'] = $created['uploadId'];
            $this->store()->saveSession($session);
            $parts = [];
            for ($part = 1; $part <= $partCount; $part++) {
                $signed = $this->s3()->signPart($key, $created['uploadId'], $part, $ttl);
                $parts[] = ['partNumber' => $part, 'url' => $signed['url'], 'expiresAt' => $signed['expiresAt']];
            }

            return [
                'mode' => 'multipart',
                'sessionId' => $sessionId,
                'fileId' => $fileId,
                'key' => $key,
                'expiresAt' => $session['expires_at'],
                'uploadId' => $created['uploadId'],
                'partSize' => $partSize,
                'parts' => $parts,
            ];
        } catch (\Filevora\Errors\FileSdkError $error) {
            throw $error;
        } catch (\Throwable) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function completeDirectUpload(string $sessionId, array $input, array $ctx): array
    {
        if (array_key_exists('describe', $input)) {
            if ($input['describe'] === false) {
                $this->store()->updateAsset((string) $this->requireSession($sessionId, $ctx, false)['file_id'], [
                    'describe_requested' => 0,
                    'description_status' => null,
                ]);
            } elseif ($input['describe'] === true) {
                $this->describeIntent(true);
                $this->markDescribePending((string) $this->requireSession($sessionId, $ctx, false)['file_id']);
            }
        }
        $session = $this->requireSession($sessionId, $ctx, true);
        if (empty($session['object_key'])) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'This session is not a direct S3 upload.']);
        }
        if (($session['transport'] ?? '') === 's3-multipart') {
            $claimed = [];
            foreach ($input['parts'] ?? [] as $part) {
                if (is_array($part) && isset($part['partNumber'], $part['etag'])) {
                    $claimed[] = ['partNumber' => (int) $part['partNumber'], 'etag' => (string) $part['etag']];
                }
            }
            if (count($claimed) !== (int) $session['part_count'] || empty($session['storage_upload_id'])) {
                throw \Filevora\fail('UPLOAD_PART_MISSING');
            }
            usort($claimed, static fn ($a, $b) => $a['partNumber'] <=> $b['partNumber']);
            $done = $this->s3()->completeMultipartUpload((string) $session['object_key'], (string) $session['storage_upload_id'], $claimed);
            if ((int) $done['bytes'] !== (int) $session['declared_bytes']) {
                throw \Filevora\fail('UPLOAD_SIZE_MISMATCH');
            }
        } else {
            $head = $this->storage()->headObject((string) $session['object_key']);
            if ($head === null) {
                throw \Filevora\fail('UPLOAD_PART_MISSING', ['message' => 'The object is not in the bucket yet.']);
            }
            if ((int) $head['bytes'] !== (int) $session['declared_bytes']) {
                throw \Filevora\fail('UPLOAD_SIZE_MISMATCH');
            }
            $this->applyExifStrip((string) $session['object_key']);
        }
        $inspected = $this->inspectObject((string) $session['object_key']);
        $detected = $this->resolveDetected($inspected['prefix'], (string) $session['declared_mime']);
        $checksum = $inspected['checksum'];
        $given = $this->normalizeChecksum($input['checksum'] ?? null);
        if ($given !== null && !hash_equals($given, $checksum)) {
            throw \Filevora\fail('CHECKSUM_MISMATCH');
        }
        $this->assertDetectedSize($inspected['bytes'], $detected);
        $now = Support::nowIso();
        $this->store()->updateAsset((string) $session['file_id'], [
            'detected_mime' => $detected,
            'bytes' => $inspected['bytes'],
            'checksum' => $checksum,
            'original_object_key' => $session['object_key'],
            'upload_state' => 'verified',
            'updated_at' => $now,
        ]);
        $session['status'] = 'verified';
        $this->store()->saveSession($session);
        $this->afterVerified((string) $session['file_id'], $ctx);

        return $this->get((string) $session['file_id'], $ctx);
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function createFromUrl(array $input, array $ctx): array
    {
        if (empty($input['url']) || !is_string($input['url'])) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'url is required.']);
        }
        Remote::assertUrl($input['url'], $this->config['remote'], true);
        $preset = (string) ($input['preset'] ?? $this->config['defaults']['preset']);
        Presets::assertConfigured($preset, $this->config['presets']);
        $describe = $this->describeIntent($input['describe'] ?? null);
        $visibility = $this->visibility($input['visibility'] ?? null);
        $metadata = $this->metadataWithWebhook($input);
        $meta = json_decode($metadata, true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $meta['filevoraSource'] = 'remote-url';
        $meta['filevoraImportUrl'] = $input['url'];
        $metadata = Support::json($meta);
        $path = (string) (parse_url($input['url'], PHP_URL_PATH) ?? '');
        $filename = Support::sanitizeFilename($path !== '' ? basename($path) : 'remote');
        $now = Support::nowIso();
        $fileId = Support::createId('file');
        $file = $this->newAsset($fileId, $this->tenant($ctx), (string) $ctx['principal']['id'], $filename, 'application/octet-stream', 0, $visibility, $preset, $metadata, $now);
        $file['upload_state'] = 'uploading';
        $this->store()->insertAsset($file);
        if ($describe) {
            $this->markDescribePending($fileId);
        }
        $record = $this->get($fileId, $ctx);
        $job = $this->job('import', $fileId, $this->tenant($ctx), ['url' => $input['url']]);
        if ($this->config['processing']['mode'] === 'sync') {
            try {
                $this->finishImport($fileId, $input['url']);
            } catch (\Throwable) {
                // The asset row records the failure. Callers still receive the id.
            }

            return $this->get($fileId, $ctx);
        }
        $this->enqueue($job);

        return $record;
    }

    /** @return array{variants:list<string>,processingState:string} */
    public function finishImport(string $fileId, ?string $url = null): array
    {
        $row = $this->store()->getAsset($fileId);
        if ($row === null) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        $meta = json_decode((string) $row['metadata_json'], true);
        if (!is_array($meta)) {
            $meta = [];
        }
        if ($url === null) {
            $url = (string) ($meta['filevoraImportUrl'] ?? '');
        }
        $scratch = tempnam(sys_get_temp_dir(), 'fvimport');
        if ($scratch === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $startedAtMs = (int) round(microtime(true) * 1000);
        try {
            $downloaded = Remote::download(
                $url,
                $this->config['remote'],
                $scratch,
                function (int $received, ?int $total) use ($fileId, $startedAtMs): void {
                    $ratio = ($total !== null && $total > 0) ? min(1.0, $received / $total) : null;
                    $this->queue()->recordProgress($fileId, $ratio, $startedAtMs, 'download', $received, $total);
                },
            );
            $detected = $downloaded['mime'];
            if ($detected === null || !Mime::allowed($detected, $this->config['defaults']['allowedMimeTypes'])) {
                throw \Filevora\fail('UNSUPPORTED_MIME');
            }
            $this->assertDetectedSize($downloaded['bytes'], $detected);
            $this->stripFileInPlace($scratch);
            $key = Keys::originalKey((string) $row['tenant_id'], $fileId, $detected);
            $stored = $this->storage()->putObjectFile($key, $scratch, $detected);
            $this->store()->updateAsset($fileId, [
                'detected_mime' => $detected,
                'bytes' => $stored['bytes'],
                'checksum' => $stored['checksum'],
                'original_object_key' => $key,
                'upload_state' => UploadState::Verified->value,
                'updated_at' => Support::nowIso(),
            ]);
            $this->afterVerified($fileId, ['principal' => ['id' => $row['owner_id'], 'tenantId' => $row['tenant_id']]]);

            return ['variants' => [], 'processingState' => (string) ($this->store()->getAsset($fileId)['processing_state'] ?? ProcessingState::Ready->value)];
        } catch (\Throwable $error) {
            if (!empty($row['original_object_key'])) {
                $this->storage()->deleteObject((string) $row['original_object_key']);
            }
            $code = $error instanceof \Filevora\Errors\FileSdkError ? $error->code : 'REMOTE_URL_BLOCKED';
            $this->logger->warning('import.failed', ['fileId' => $fileId, 'code' => $code]);
            $meta['filevoraImportError'] = $code;
            $this->store()->updateAsset($fileId, [
                'upload_state' => UploadState::Expired->value,
                'processing_state' => ProcessingState::Failed->value,
                'metadata_json' => Support::json($meta),
                'updated_at' => Support::nowIso(),
            ]);
            $this->emitWebhook($fileId, 'processing.failed');
            if ($error instanceof \Filevora\Errors\FileSdkError) {
                throw $error;
            }

            throw \Filevora\fail('REMOTE_URL_BLOCKED');
        } finally {
            $this->queue()->clearProgress($fileId);
            @unlink($scratch);
        }
    }

    /** @param array<string, mixed> $ctx @param array{detailed?:bool} $options */
    public function get(string $fileId, array $ctx, array $options = []): array
    {
        $row = $this->requireAsset($fileId, $ctx);

        return $this->record($row, $options['detailed'] ?? true, (string) ($ctx['principal']['id'] ?? ''));
    }

    /** @param list<mixed> $assetIds @param array<string, mixed> $ctx @return list<array<string, mixed>> */
    public function getMany(array $assetIds, array $ctx): array
    {
        $ids = [];
        foreach ($assetIds as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }
        if ($this->config['metadata']['mode'] === 'lite' && count($ids) > 20) {
            throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', ['message' => 'Lite batch get is capped at 20 asset ids.']);
        }
        $detailed = count($ids) <= 20;
        $out = [];
        foreach ($ids as $id) {
            try {
                $out[] = $this->get($id, $ctx, ['detailed' => $detailed]);
            } catch (\Filevora\Errors\FileSdkError $error) {
                if ($error->code !== 'ASSET_NOT_FOUND') {
                    throw $error;
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $ctx */
    public function list(array $query, array $ctx): array
    {
        $parsed = ListQuery::parse($query);
        if (!empty($parsed['favorited']) && $this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', [
                'message' => 'Favorites need stored metadata. Set FILEVORA_DATABASE_URL.',
            ]);
        }
        $this->assertListMode($parsed);
        $rows = $this->matching($ctx, $parsed);
        $limit = $parsed['limit'];
        $page = array_slice($rows, 0, $limit);
        $principalId = (string) ($ctx['principal']['id'] ?? '');
        $items = [];
        foreach ($page as $row) {
            $items[] = $this->record($row, true, $principalId);
        }
        $next = null;
        if (isset($rows[$limit])) {
            $last = $page[$limit - 1];
            $next = Support::base64Url($this->sortValue($last, $parsed['sort']) . "\n" . $last['id']);
        }

        return ['items' => $items, 'nextCursor' => $next];
    }

    /** @param array<string, mixed> $query @param array<string, mixed> $ctx */
    public function listAssetIds(array $query, array $ctx): array
    {
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE');
        }
        $page = $this->list($query, $ctx);

        return [
            'assetIds' => array_map(static fn ($item) => $item['id'], $page['items']),
            'nextCursor' => $page['nextCursor'],
        ];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function semanticSearch(array $input, array $ctx): array
    {
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE');
        }
        if ($this->config['gemini']['apiKey'] === '') {
            throw \Filevora\fail('DESCRIPTION_NOT_CONFIGURED');
        }
        $query = trim(preg_replace('/\s+/', ' ', (string) ($input['query'] ?? '')) ?? '');
        if ($query === '' || strlen($query) > 2000) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => 'query must be 1 to 2000 characters.']);
        }
        $minScore = (float) ($input['minScore'] ?? $this->config['gemini']['semanticSearchMinScore']);
        if ($minScore < 0 || $minScore > 1) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => 'minScore must be from 0 to 1.']);
        }
        $maxResults = (int) ($input['maxResults'] ?? $this->config['gemini']['semanticSearchMaxResults']);
        if ($maxResults < 1 || $maxResults > 1000) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => 'maxResults must be from 1 to 1000.']);
        }
        $limit = (int) ($input['limit'] ?? 20);
        if ($limit < 1 || $limit > 100) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => 'limit must be from 1 to 100.']);
        }
        try {
            $filters = ListQuery::parse($input);
        } catch (\Filevora\Errors\FileSdkError $error) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => $error->getMessage()]);
        }
        $vector = Gemini::embedQuery($this->config['gemini'], $query, $this->httpClient());
        $model = (string) $this->config['gemini']['embeddingModel'];
        $dimensions = count($vector);
        $hits = [];
        $after = null;
        $scored = 0;
        do {
            $batch = $this->store()->scanEmbeddings($this->tenant($ctx), $model, $dimensions, $after, 500);
            if ($batch === []) {
                break;
            }
            foreach ($batch as $row) {
                $after = (string) $row['asset_id'];
                $blob = $row['embedding'];
                if (!is_string($blob) || strlen($blob) !== $dimensions * 4) {
                    continue;
                }
                $asset = $this->store()->getAsset((string) $row['asset_id']);
                if ($asset === null || !$this->rowMatches($asset, $filters, $this->tenant($ctx), (string) ($ctx['principal']['id'] ?? ''))) {
                    continue;
                }
                $candidate = array_values(unpack('g*', $blob) ?: []);
                $score = 0.0;
                foreach ($vector as $i => $component) {
                    $score += $component * ($candidate[$i] ?? 0);
                }
                $scored++;
                if ($score < $minScore) {
                    continue;
                }
                $hits[] = ['score' => round($score, 6), 'id' => (string) $row['asset_id']];
            }
        } while (count($batch) === 500);
        usort($hits, static function ($a, $b) {
            if ($a['score'] === $b['score']) {
                return $b['id'] <=> $a['id'];
            }

            return $b['score'] <=> $a['score'];
        });
        $scope = $filters;
        unset($scope['limit'], $scope['cursor'], $scope['sort'], $scope['order']);
        $fingerprint = Cursor::fingerprint([
            'query' => $query,
            'minScoreMicros' => Cursor::scoreToMicros($minScore),
            'maxResults' => $maxResults,
            'filters' => $scope,
            'model' => $model,
            'dimensions' => $dimensions,
        ]);
        $returned = 0;
        $after = null;
        if (!empty($input['cursor'])) {
            if (!is_string($input['cursor'])) {
                throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => Cursor::MISMATCH]);
            }
            $decoded = Cursor::decode($input['cursor'], $fingerprint);
            $returned = $decoded['n'];
            $after = $decoded;
        }
        $remaining = $maxResults - $returned;
        if ($remaining <= 0) {
            throw \Filevora\fail('SEMANTIC_SEARCH_QUERY_INVALID', ['message' => Cursor::MISMATCH]);
        }
        $rankedCount = count($hits);
        $budget = array_slice($hits, 0, $maxResults);
        $start = 0;
        if ($after !== null) {
            $start = count($budget);
            foreach ($budget as $index => $hit) {
                $micros = Cursor::scoreToMicros((float) $hit['score']);
                if ($micros < $after['s'] || ($micros === $after['s'] && $hit['id'] < $after['id'])) {
                    $start = $index;
                    break;
                }
            }
        }
        $pageLimit = min($limit, $remaining);
        $page = array_slice($budget, $start, $pageLimit);
        $items = [];
        foreach ($page as $hit) {
            $items[] = ['score' => $hit['score'], 'file' => $this->get($hit['id'], $ctx)];
        }
        $more = $start + count($page) < count($budget);
        $capped = $rankedCount > $maxResults && $returned + count($page) >= $maxResults;
        $last = $page === [] ? null : $page[count($page) - 1];
        $next = ($more && !$capped && $last !== null) ? Cursor::encode([
            'v' => 1,
            's' => Cursor::scoreToMicros((float) $last['score']),
            'id' => $last['id'],
            'n' => $returned + count($page),
            'qh' => $fingerprint,
        ]) : null;

        return [
            'items' => $items,
            'nextCursor' => $next,
            'meta' => [
                'model' => $model,
                'dimensions' => $dimensions,
                'minScore' => $minScore,
                'maxResults' => $maxResults,
                'candidatesScored' => $scored,
                'capped' => $capped,
            ],
        ];
    }

    /** @param array<string, mixed> $ctx */
    public function delete(string $fileId, array $ctx): void
    {
        $row = $this->requireAsset($fileId, $ctx);
        $prefix = Keys::tenantPath((string) $row['tenant_id']) . '/' . $fileId . '_';
        foreach ($this->storage()->list($prefix) as $object) {
            $this->storage()->deleteObject($object['key']);
        }
        if (!empty($row['original_object_key'])) {
            $this->storage()->deleteObject((string) $row['original_object_key']);
        }
        $now = Support::nowIso();
        $this->store()->updateAsset($fileId, ['deleted_at' => $now, 'processing_state' => 'deleted', 'updated_at' => $now]);
        $this->store()->markVariantsDeleted($fileId);
        if ($this->config['metadata']['mode'] === 'stored') {
            $this->store()->deleteEmbedding($fileId);
        }
        $this->invalidateDeliveryCache((string) $row['tenant_id'], $fileId);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $ctx */
    public function getDeliveryUrls(string $fileId, array $options, array $ctx): array
    {
        $record = $this->get($fileId, $ctx);
        $row = $this->requireAsset($fileId, $ctx);
        $textContent = $row['text_content'] ?? null;
        $hasText = is_string($textContent) && $textContent !== '';
        if (($row['upload_state'] ?? '') !== 'verified' || (empty($row['checksum']) && !$hasText)) {
            throw \Filevora\fail('NOT_FOUND');
        }
        $this->store()->updateAsset($fileId, ['last_accessed_at' => Support::nowIso()]);
        $ttl = (int) ($options['expiresInSeconds'] ?? $this->config['delivery']['urlTtlSeconds']);
        if ($ttl < 30 || $ttl > 86400) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Delivery TTL is outside the allowed range.']);
        }
        $base = rtrim((string) ($options['baseUrl'] ?? ($this->config['publicBaseUrl'] ?? 'http://localhost')), '/');
        $proxy = ($options['proxy'] ?? false) === true;
        $visibility = ($row['visibility'] ?? '') === 'public' ? 'public' : 'private';
        $cacheKey = DeliveryCache::key(
            (string) $row['tenant_id'],
            $fileId,
            (string) ($row['url_salt'] ?? ''),
            $visibility . ':' . ($proxy ? 'proxy' : 'direct') . ':' . $ttl,
        );
        $cacheable = ($record['processingState'] ?? '') === 'ready';
        if ($cacheable) {
            $cached = DeliveryCache::read($this->config, $cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }
        $versions = $this->versionTargets($row, $base, $ttl, $proxy);
        $original = $versions['_original'] ?? null;
        unset($versions['_original']);

        $result = [
            'id' => $fileId,
            'assetId' => $fileId,
            'status' => $record['processingState'],
            'original' => $original,
            'variants' => $versions,
            'versions' => $original ? ['_original' => $original] + $versions : $versions,
            'asset' => $record['asset'],
        ];
        if ($cacheable) {
            $cacheTtl = min($ttl, (int) ($this->config['delivery']['urlCacheTtlSeconds'] ?? 300));
            DeliveryCache::write($this->config, $cacheKey, $result, $cacheTtl);
        }

        return $result;
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $ctx @return array{url:string,expiresAt:string} */
    public function signUrl(string $assetId, array $options, array $ctx): array
    {
        $row = $this->requireAsset($assetId, $ctx);
        $ttlSource = $options['expiresIn'] ?? null;
        $ttl = is_numeric($ttlSource) ? (int) $ttlSource : (int) $this->config['delivery']['urlTtlSeconds'];
        if ($ttl < 30 || $ttl > 86400) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Delivery TTL is outside the allowed range.']);
        }
        $requested = $options['version'] ?? null;
        $version = Tokens::versionTokenName(is_string($requested) && $requested !== '' ? $requested : '_original');
        $claims = [
            'f' => $assetId,
            'n' => $version,
            'exp' => time() + $ttl,
            's' => (string) ($row['url_salt'] ?? ''),
        ];
        if (!empty($options['download'])) {
            $claims['d'] = Support::safeDownloadName((string) $options['download']);
        }
        if (!empty($options['ip'])) {
            $claims['ip'] = (string) $options['ip'];
        }
        if (($options['disposition'] ?? null) === 'inline' || ($options['disposition'] ?? null) === 'attachment') {
            $claims['disp'] = $options['disposition'];
        }
        $secrets = Tokens::secrets($this->config);
        if ($secrets === []) {
            throw \Filevora\fail('DELIVERY_MALFORMED', ['message' => 'The delivery token is not a signed payload.']);
        }
        $token = Tokens::sign($secrets[0], $claims);
        $base = rtrim((string) ($options['baseUrl'] ?? ($this->config['publicBaseUrl'] ?? 'http://localhost')), '/');
        $this->store()->updateAsset($assetId, ['last_accessed_at' => Support::nowIso()]);

        return ['url' => $base . '/content/' . rawurlencode($token), 'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', $claims['exp'])];
    }

    /**
     * Always an HMAC URL on this service, played inline. Never an S3 presign.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $ctx
     * @return array{url:string,expiresAt:string}
     */
    public function signProxyUrl(string $assetId, array $options, array $ctx): array
    {
        $options['disposition'] = 'inline';

        return $this->signUrl($assetId, $options, $ctx);
    }

    /**
     * Short-lived attachment URL. TTL is 30–600 seconds and defaults to 120.
     *
     * @param array<string, mixed> $options
     * @param array<string, mixed> $ctx
     * @return array{url:string,expiresAt:string}
     */
    public function mintDownloadTicket(string $assetId, array $options, array $ctx): array
    {
        $row = $this->requireAsset($assetId, $ctx);
        $ttlSource = $options['expiresIn'] ?? null;
        $ttl = is_numeric($ttlSource) ? (int) $ttlSource : 120;
        if ($ttl < 30 || $ttl > 600) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Download tickets last between 30 and 600 seconds.']);
        }

        $signed = [
            'expiresIn' => $ttl,
            'download' => $options['filename'] ?? $row['original_name'],
            'disposition' => 'attachment',
        ];
        if (!empty($options['version'])) {
            $signed['version'] = $options['version'];
        }
        if (!empty($options['baseUrl'])) {
            $signed['baseUrl'] = $options['baseUrl'];
        }

        return $this->signUrl($assetId, $signed, $ctx);
    }

    /**
     * Merge or replace host attributes. Keys starting with filevora stay internal.
     *
     * @param array<string, mixed> $attrs
     * @param array<string, mixed> $ctx
     */
    public function patchAttrs(string $assetId, array $attrs, array $ctx, string $mode = 'merge'): array
    {
        if ($mode !== 'merge' && $mode !== 'replace') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'attrs mode must be merge or replace.']);
        }
        $row = $this->requireAsset($assetId, $ctx);
        $current = json_decode((string) ($row['metadata_json'] ?? '{}'), true);
        if (!is_array($current)) {
            $current = [];
        }
        $internal = [];
        $host = [];
        foreach ($current as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (str_starts_with($key, 'filevora')) {
                $internal[$key] = $value;
            } elseif (is_string($value)) {
                $host[$key] = $value;
            }
        }
        $incoming = json_decode(Support::metadataObject($attrs), true);
        if (!is_array($incoming)) {
            $incoming = [];
        }
        $nextHost = $mode === 'replace' ? $incoming : array_merge($host, $incoming);
        Support::metadataObject($nextHost);
        $this->store()->updateAsset($assetId, [
            'metadata_json' => Support::json($internal + $nextHost),
            'updated_at' => Support::nowIso(),
        ]);

        return $this->get($assetId, $ctx);
    }

    /**
     * @param list<array{tag:string,category?:string}> $tags
     * @param array<string, mixed> $ctx
     */
    public function replaceTags(string $assetId, array $tags, array $ctx): array
    {
        $this->requireStored('Tags');
        $this->requireAsset($assetId, $ctx);
        $this->store()->replaceTags($assetId, $this->normaliseManualTags($tags), 'manual');

        return $this->get($assetId, $ctx);
    }

    /**
     * @param list<array{tag:string,category?:string}> $tags
     * @param array<string, mixed> $ctx
     */
    public function addTags(string $assetId, array $tags, array $ctx): array
    {
        $this->requireStored('Tags');
        $this->requireAsset($assetId, $ctx);
        $this->store()->addManualTags($assetId, $this->normaliseManualTags($tags));

        return $this->get($assetId, $ctx);
    }

    /**
     * @param list<array{tag:string,category?:string}> $tags
     * @param array<string, mixed> $ctx
     */
    public function removeTags(string $assetId, array $tags, array $ctx): array
    {
        $this->requireStored('Tags');
        $this->requireAsset($assetId, $ctx);
        $this->store()->removeManualTags($assetId, $this->normaliseManualTags($tags));

        return $this->get($assetId, $ctx);
    }

    /** @param array<string, mixed> $ctx */
    public function setFavorite(string $assetId, bool $favorite, array $ctx): array
    {
        $this->requireStored('Favorites');
        $this->requireAsset($assetId, $ctx);
        $this->store()->setFavorite($this->tenant($ctx), (string) $ctx['principal']['id'], $assetId, $favorite);

        return $this->get($assetId, $ctx);
    }

    /** @param array<string, mixed> $ctx */
    public function setLibraryHidden(string $assetId, bool $hidden, array $ctx): array
    {
        $this->requireAsset($assetId, $ctx);
        $this->store()->updateAsset($assetId, [
            'library_hidden' => $hidden ? 1 : 0,
            'updated_at' => Support::nowIso(),
        ]);

        return $this->get($assetId, $ctx);
    }

    /**
     * A text asset has no object bytes and no encode job.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $ctx
     */
    public function createTextAsset(array $input, array $ctx): array
    {
        $text = $input['text'] ?? null;
        if (!is_string($text) || $text === '') {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'text is required.']);
        }
        if (strlen($text) > 200000) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'text is longer than 200000 characters.']);
        }
        $visibility = $this->visibility($input['visibility'] ?? null);
        $now = Support::nowIso();
        $fileId = Support::createId('file');
        $filename = Support::sanitizeFilename((string) ($input['name'] ?? 'note.txt'));
        $meta = json_decode($this->hostMetadataJson($input), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $meta['filevoraKind'] = 'text';
        $file = $this->newAsset($fileId, $this->tenant($ctx), (string) $ctx['principal']['id'], $filename, 'text/plain', 0, $visibility, '', Support::json($meta), $now);
        $file['detected_mime'] = 'text/plain';
        $file['upload_state'] = 'verified';
        $file['processing_state'] = 'ready';
        $file['preset'] = null;
        $file['checksum'] = Support::sha256($text);
        $this->store()->insertAsset($file);
        $this->store()->updateAsset($fileId, ['text_content' => $text]);

        return $this->get($fileId, $ctx);
    }

    /** @param array{start?:int,end?:int}|null $range @return array<string, mixed> */
    public function openOriginal(string $token, ?array $range = null, ?string $ip = null): array
    {
        $claims = Tokens::verify($token, Tokens::secrets($this->config));
        if (!empty($claims['ip']) && $claims['ip'] !== $ip) {
            throw \Filevora\fail('DELIVERY_IP_DENIED', ['message' => 'This URL is bound to ' . $claims['ip'] . '.']);
        }

        return $this->openClaims($claims, $range, false);
    }

    /** @param array{start?:int,end?:int}|null $range @return array<string, mixed> */
    public function openPublic(string $assetId, string $version, ?array $range = null): array
    {
        $row = $this->store()->getAsset($assetId);
        if ($row === null || !empty($row['deleted_at']) || ($row['visibility'] ?? '') !== 'public') {
            throw \Filevora\fail('DELIVERY_PRIVATE', ['message' => 'A missing or private asset is not served from /public.']);
        }

        return $this->openClaims(['f' => $assetId, 'n' => Tokens::versionTokenName($version), 'exp' => time() + 60, 's' => ''], $range, true);
    }

    /** @param array<string, mixed> $ctx */
    public function setVisibility(string $assetId, string $visibility, array $ctx): array
    {
        if (Visibility::tryFrom($visibility) === null) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'visibility must be public or private.']);
        }
        $this->requireAsset($assetId, $ctx);
        if ($visibility === Visibility::Public->value && !$this->config['defaults']['allowPublicFiles']) {
            throw \Filevora\fail('FORBIDDEN', ['message' => 'Public files are disabled.']);
        }
        $this->store()->updateAsset($assetId, ['visibility' => $visibility, 'updated_at' => Support::nowIso()]);
        $this->invalidateDeliveryCache($this->tenant($ctx), $assetId);

        return $this->get($assetId, $ctx);
    }

    /** @param array<string, mixed> $ctx @return array{assetId:string,revoked:true} */
    public function revokeUrls(string $assetId, array $ctx): array
    {
        $row = $this->requireAsset($assetId, $ctx);
        $this->store()->updateAsset($assetId, ['url_salt' => Support::base64Url(random_bytes(16)), 'updated_at' => Support::nowIso()]);
        $this->invalidateDeliveryCache((string) $row['tenant_id'], $assetId);

        return ['assetId' => $assetId, 'revoked' => true];
    }

    /** @param array<string, mixed> $ctx */
    public function touch(string $fileId, array $ctx): void
    {
        $this->requireAsset($fileId, $ctx);
        $now = Support::nowIso();
        $this->store()->updateAsset($fileId, ['last_touch_at' => $now, 'updated_at' => $now]);
    }

    /** @param array{dryRun?:bool} $opts @param array<string, mixed> $ctx */
    public function retentionSweep(array $opts, array $ctx): array
    {
        return (new Cleanup($this))->run($this->tenant($ctx), (bool) ($opts['dryRun'] ?? false));
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function transform(string $assetId, array $input, array $ctx): array
    {
        $row = $this->requireAsset($assetId, $ctx);
        if (empty($row['original_object_key'])) {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }
        // `describe: true` asks for a new description of this asset. A new asset (replace: false) also
        // follows the global setting. An in-place transform keeps what the asset already asked for.
        $describeExplicit = ($input['describe'] ?? null) === true;
        $describeCopy = $this->describeIntent($input['describe'] ?? null);
        $preset = isset($input['preset']) ? (string) $input['preset'] : null;
        if ($preset !== null) {
            Presets::assertConfigured($preset, $this->config['presets']);
            $def = Presets::get($preset, $this->config['presets']);
            if (($def['delivery'] ?? '') !== 'transform') {
                $this->store()->updateAsset($assetId, ['preset' => $preset, 'processing_state' => 'queued', 'updated_at' => Support::nowIso()]);
                if ($describeExplicit) {
                    $this->markDescribePending($assetId);
                }
                $job = $this->job('preset', $assetId, (string) $row['tenant_id'], ['preset' => $preset]);
                $this->enqueue($job);

                return ['launched' => true, 'jobId' => $job['id'], 'assetId' => $assetId, 'sourceAssetId' => $assetId, 'replace' => false];
            }
            $ops = $def['versions'][0]['ops'] ?? [];
            foreach ($input['operations'] ?? [] as $extra) {
                $ops[] = $extra;
            }
            $input['operations'] = $ops;
        }
        $ops = $input['operations'] ?? [];
        if (!is_array($ops) || $ops === []) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'operations is required.']);
        }
        $prefix = $this->storage()->getObjectRange((string) $row['original_object_key'], 0, 63);
        $detected = Mime::sniff($prefix) ?? (string) $row['detected_mime'];
        if ($detected === '') {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'The original could not be sniffed.']);
        }
        $replace = ($input['replace'] ?? true) !== false;
        $target = $assetId;
        if (!$replace) {
            $now = Support::nowIso();
            $target = Support::createId('file');
            $meta = json_decode((string) $row['metadata_json'], true);
            if (!is_array($meta)) {
                $meta = [];
            }
            $meta['filevoraTransform'] = '1';
            $copy = $this->newAsset($target, (string) $row['tenant_id'], (string) $row['owner_id'], (string) $row['original_name'], $detected, 0, 'private', (string) $this->config['defaults']['preset'], Support::json($meta), $now);
            $copy['upload_state'] = 'verified';
            $copy['processing_state'] = 'queued';
            $copy['detected_mime'] = $detected;
            $this->store()->insertAsset($copy);
            if ($describeCopy) {
                $this->markDescribePending($target);
            }
        } else {
            $this->store()->updateAsset($assetId, ['processing_state' => 'queued', 'updated_at' => Support::nowIso()]);
            if ($describeExplicit) {
                $this->markDescribePending($assetId);
            }
        }
        $job = $this->job('transform', $target, (string) $row['tenant_id'], [
            'targetFileId' => $target,
            'sourceFileId' => $assetId,
            'sourceKey' => $row['original_object_key'],
            'mime' => $detected,
            'operations' => $ops,
        ], 1);
        $this->enqueue($job);

        return ['launched' => true, 'jobId' => $job['id'], 'assetId' => $target, 'sourceAssetId' => $assetId, 'replace' => $replace];
    }

    /** @param list<string> $assetIds @param array<string, mixed> $ctx @return array{assetId:string,jobId:string,sourceAssetIds:list<string>} */
    public function mergePdfs(array $assetIds, array $ctx, mixed $describe = null): array
    {
        if (count($assetIds) < 2 || count($assetIds) > 20) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'merge needs 2 to 20 PDF assets.']);
        }
        $wantDescribe = $this->describeIntent($describe);
        foreach ($assetIds as $id) {
            $row = $this->requireAsset((string) $id, $ctx);
            if (($row['detected_mime'] ?? '') !== 'application/pdf') {
                throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'Every merged asset must be a PDF.']);
            }
        }
        $now = Support::nowIso();
        $fileId = Support::createId('file');
        $file = $this->newAsset($fileId, $this->tenant($ctx), (string) $ctx['principal']['id'], 'merged.pdf', 'application/pdf', 0, 'private', 'pdf-text', '{}', $now);
        $file['upload_state'] = 'verified';
        $file['processing_state'] = 'queued';
        $file['detected_mime'] = 'application/pdf';
        $this->store()->insertAsset($file);
        if ($wantDescribe) {
            $this->markDescribePending($fileId);
        }
        $job = $this->job('pdf.merge', $fileId, $this->tenant($ctx), ['sourceIds' => $assetIds], 1);
        $this->enqueue($job);

        return ['assetId' => $fileId, 'jobId' => $job['id'], 'sourceAssetIds' => $assetIds];
    }

    /** @param list<list<int>> $ranges @param array<string, mixed> $ctx */
    public function splitPdf(string $assetId, array $ranges, array $ctx, mixed $describe = null): array
    {
        $source = $this->requireAsset($assetId, $ctx);
        if (($source['detected_mime'] ?? '') !== 'application/pdf') {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'split requires a PDF.']);
        }
        if (count($ranges) < 1 || count($ranges) > 20) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'split accepts 1 to 20 ranges.']);
        }
        $wantDescribe = $this->describeIntent($describe);
        $outputs = [];
        $ids = [];
        $now = Support::nowIso();
        foreach ($ranges as $range) {
            $id = Support::createId('file');
            $file = $this->newAsset($id, (string) $source['tenant_id'], (string) $source['owner_id'], 'split.pdf', 'application/pdf', 0, 'private', 'pdf-text', '{}', $now);
            $file['upload_state'] = 'verified';
            $file['processing_state'] = 'queued';
            $file['detected_mime'] = 'application/pdf';
            $this->store()->insertAsset($file);
            if ($wantDescribe) {
                $this->markDescribePending($id);
            }
            $ids[] = $id;
            $outputs[] = ['assetId' => $id, 'pages' => array_map('intval', $range)];
        }
        $this->store()->updateAsset($assetId, ['processing_state' => 'queued', 'updated_at' => $now]);
        $job = $this->job('pdf.split', $assetId, (string) $source['tenant_id'], ['outputs' => $outputs], 1);
        $this->enqueue($job);

        return ['sourceAssetId' => $assetId, 'assetIds' => $ids, 'jobId' => $job['id']];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $ctx */
    public function normalize(string $fileId, array $input, array $ctx): array
    {
        $row = $this->requireAsset($fileId, $ctx);
        if (empty($row['original_object_key'])) {
            throw \Filevora\fail('NOT_FOUND');
        }
        $bytes = $this->storage()->getObject((string) $row['original_object_key']);
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        if ($mime === 'application/pdf' || ($input['kind'] ?? '') === 'pdf') {
            $parsed = Documents::pdfText($bytes);
            $body = ['metadata' => $parsed['metadata'], 'pages' => $parsed['pages']];
        } elseif ($mime === 'text/csv' || ($row['declared_mime'] ?? '') === 'text/csv') {
            $schema = is_array($input['schema']['columns'] ?? null) ? $input['schema']['columns'] : [];
            $table = Documents::csv($bytes, $schema, (string) ($input['invalidRows'] ?? 'collect'));
            $body = $table;
        } elseif ($mime === 'application/zip' || str_contains((string) $row['declared_mime'], 'spreadsheetml')) {
            $body = ['rows' => Documents::xlsxRows($bytes, isset($input['sheet']) ? (string) $input['sheet'] : null)];
        } else {
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }
        $json = Support::json($body);
        $key = Keys::objectKey((string) $row['tenant_id'], $fileId, 'normalized', 'json');
        $stored = $this->storage()->putObject($key, $json, 'application/json');
        $variantId = Support::createId('variant');
        $this->store()->insertVariant([
            'id' => $variantId,
            'file_id' => $fileId,
            'name' => 'normalized',
            'recipe_id' => 'normalize',
            'recipe_version' => 1,
            'storage_key' => $key,
            'mime' => 'application/json',
            'bytes' => $stored['bytes'],
            'checksum' => $stored['checksum'],
            'width' => null,
            'height' => null,
            'duration_ms' => null,
            'status' => 'ready',
            'created_at' => Support::nowIso(),
        ]);

        return [
            'fileId' => $fileId,
            'schemaVersion' => 1,
            'output' => ['format' => 'json', 'variantId' => $variantId],
            'body' => $body,
        ];
    }

    /** @param array<string, mixed> $ctx */
    public function describeAsset(string $fileId, array $ctx): array
    {
        $this->get($fileId, $ctx);
        $this->describeIntent(true);
        $this->markDescribePending($fileId);
        $this->maybeDescribe($fileId, true);

        return $this->get($fileId, $ctx);
    }

    /** @param array<string, mixed> $options @param array<string, mixed> $ctx */
    public function process(string $fileId, array $options, array $ctx): array
    {
        $row = $this->requireAsset($fileId, $ctx);
        if (isset($options['delayMs']) && ($this->config['env'] ?? '') !== 'test') {
            throw \Filevora\fail('INVALID_RECIPE');
        }
        $type = isset($options['delayMs']) ? 'test.hold' : 'preset';
        $job = $this->job($type, $fileId, (string) $row['tenant_id'], [
            'preset' => $row['preset'],
            'delayMs' => $options['delayMs'] ?? null,
        ]);
        if ($this->config['processing']['mode'] !== 'sync') {
            $this->store()->updateAsset($fileId, ['processing_state' => 'queued', 'updated_at' => Support::nowIso()]);
        }
        $this->enqueue($job);
        $state = $this->config['processing']['mode'] === 'sync' ? 'succeeded' : 'queued';

        return $this->presentJob($job, $state);
    }

    /** @param array<string, mixed> $ctx */
    public function getJob(string $jobId, array $ctx): array
    {
        $job = $this->queue()->get($jobId);
        if ($job === null || (($job['data']['tenantId'] ?? '') !== $this->tenant($ctx))) {
            throw \Filevora\fail('NOT_FOUND');
        }
        $state = $this->jobStateName($job);

        return $this->presentJob($job, $state);
    }

    /** @param array<string, mixed> $ctx */
    public function cancelJob(string $jobId, array $ctx): array
    {
        $current = $this->getJob($jobId, $ctx);
        if (JobState::tryFrom((string) $current['state'])?->isFinished() === true) {
            return $current;
        }
        $pid = $this->queue()->readRunnerPid($jobId);
        if ($pid !== null && $pid > 0 && function_exists('posix_kill')) {
            @posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
            $this->queue()->recordRunnerPid($jobId, null);
        }
        $this->queue()->remove($jobId);
        $job = $this->queue()->get($jobId);
        if ($job !== null) {
            $fileId = (string) ($job['data']['fileId'] ?? '');
            $this->store()->updateAsset($fileId, ['processing_state' => 'failed', 'updated_at' => Support::nowIso()]);
            $this->queue()->clearProgress($fileId);
        }
        $current['state'] = 'cancelled';

        return $current;
    }

    /** @param array<string, mixed> $ctx @param array{baseUrl?:string} $options */
    public function processingSnapshot(string $fileId, array $ctx, array $options = []): array
    {
        $row = $this->requireAsset($fileId, $ctx);
        $meta = json_decode((string) ($row['metadata_json'] ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $state = (string) $row['processing_state'];
        $upload = (string) $row['upload_state'];
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $phase = 'processing';
        $percentage = null;
        $etaMs = null;
        $quiet = !Estimate::streamsDetailedProgress($mime);
        $terminal = ProcessingState::tryFrom($state)?->isTerminal() ?? false;
        $eventState = $state;
        if (($meta['filevoraSource'] ?? '') === 'remote-url' && $upload !== UploadState::Verified->value) {
            $phase = 'download';
            $eventState = $state === ProcessingState::Failed->value ? 'failed' : 'downloading';
            $terminal = $eventState === 'failed';
            $quiet = false;
            if (!$terminal) {
                $prog = $this->queue()->readProgress($fileId);
                if ($prog['total'] !== null && $prog['total'] > 0 && $prog['received'] !== null) {
                    $percentage = (int) min(100, round(($prog['received'] / $prog['total']) * 100));
                } elseif ($prog['ratio'] !== null) {
                    $percentage = (int) round($prog['ratio'] * 100);
                }
                $etaMs = $prog['etaMs'];
            }
        } elseif ($upload === UploadState::Uploading->value || $upload === UploadState::Authorized->value) {
            $phase = 'upload';
            $eventState = $upload;
            $terminal = false;
            $quiet = false;
            $percentage = $this->uploadPercentage($fileId);
        } elseif (!$terminal) {
            $prog = $this->queue()->readProgress($fileId);
            if ($prog['ratio'] !== null) {
                $percentage = (int) round($prog['ratio'] * 100);
                $quiet = false;
            }
            $etaMs = $quiet ? null : $prog['etaMs'];
        }
        $event = [
            'fileId' => $fileId,
            'assetId' => $fileId,
            'jobId' => $meta['filevoraJobId'] ?? null,
            'phase' => $phase,
            'state' => $eventState,
            'percentage' => $percentage,
            'etaMs' => $etaMs,
            'quiet' => $quiet,
            'terminal' => $terminal,
        ];
        if (!empty($meta['filevoraImportError'])) {
            $event['errorCode'] = $meta['filevoraImportError'];
        } elseif (!empty($meta['filevoraSafetyError'])) {
            $event['errorCode'] = $meta['filevoraSafetyError'];
        }
        if ($terminal && $eventState !== 'failed' && $upload === UploadState::Verified->value && !empty($options['baseUrl'])) {
            $delivery = $this->getDeliveryUrls($fileId, ['baseUrl' => $options['baseUrl']], $ctx);
            $event['versions'] = $delivery['versions'];
        }
        $description = Snapshot::description($row);
        if ($description !== null) {
            $event['description'] = $description;
        }

        return $event;
    }

    /**
     * Share of bytes received by the chunked-http transport. Direct S3 uploads do not
     * pass through Filevora, so they report null until completion.
     */
    private function uploadPercentage(string $fileId): ?int
    {
        $session = $this->store()->sessionForFile($fileId);
        if ($session === null || ($session['transport'] ?? '') !== 'chunked-http' || (int) $session['declared_bytes'] <= 0) {
            return null;
        }
        $received = 0;
        foreach ($this->store()->parts((string) $session['id']) as $part) {
            $received += (int) $part['bytes'];
        }

        return (int) min(100, intdiv($received * 100, (int) $session['declared_bytes']));
    }

    /** @param array<string, mixed> $ctx @param array{baseUrl?:string,intervalMs?:int} $options */
    public function watchProgress(string $fileId, array $ctx, array $options = []): \Generator
    {
        $previous = '';
        $interval = (int) ($options['intervalMs'] ?? 100);
        while (true) {
            $event = $this->processingSnapshot($fileId, $ctx, $options);
            $json = Support::json($event);
            if ($json !== $previous && (!$event['quiet'] || $event['terminal'])) {
                $previous = $json;
                yield $event;
            }
            if (Snapshot::isFinal($event)) {
                return;
            }
            usleep(max(1, $interval) * 1000);
        }
    }

    /** @return list<array{name:string,families:list<string>,delivery:string}> */
    public function listPresets(): array
    {
        return Presets::summaries($this->config['presets']);
    }

    public function migrate(): array
    {
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE');
        }
        $this->store()->migrate();

        return ['ok' => true, 'mode' => 'stored'];
    }

    public function doctor(): array
    {
        return (new \Filevora\Diagnostics\Doctor($this))->report();
    }

    public function ensureWorker(): int
    {
        if (($this->config['processing']['mode'] ?? '') !== 'worker' || ($this->config['processing']['spawn'] ?? '') !== 'on-demand') {
            return 0;
        }
        $dir = $this->storageRoot() . '/.filevora';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $leasePath = $dir . '/worker-lease.json';
        if (is_file($leasePath)) {
            $lease = json_decode((string) @file_get_contents($leasePath), true);
            $pid = is_array($lease) ? (int) ($lease['pid'] ?? 0) : 0;
            $expires = is_array($lease) ? (strtotime((string) ($lease['expires_at'] ?? '')) ?: 0) : 0;
            if ($pid > 0 && $expires > time() && (!function_exists('posix_kill') || @posix_kill($pid, 0))) {
                return $pid;
            }
        }
        $configPath = $dir . '/worker-config.json';
        $workerOptions = $this->workerConfigOptions();
        @file_put_contents($configPath, Support::json($workerOptions));
        @chmod($configPath, 0600);

        $bin = dirname(__DIR__, 2) . '/bin/filevora';
        $cmd = [PHP_BINARY, $bin, 'worker', '--detach', '--config=' . $configPath];
        if (($this->config['env'] ?? '') === 'test') {
            $cmd[] = '--max-idle-ms=5000';
        }
        $proc = @proc_open(
            $cmd,
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'a']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($proc)) {
            return 0;
        }
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        proc_close($proc);
        $pid = ctype_digit($out) ? (int) $out : 0;
        if ($pid > 0) {
            $leaseSeconds = max(10, (int) ($this->config['queue']['leaseSeconds'] ?? 120));
            @file_put_contents($leasePath, Support::json([
                'id' => 'embedded',
                'pid' => $pid,
                'heartbeat_at' => Support::nowIso(),
                'expires_at' => gmdate('Y-m-d\TH:i:s.000\Z', time() + $leaseSeconds),
            ]));
        }

        return $pid;
    }

    /** @return array<string, mixed> */
    private function workerConfigOptions(): array
    {
        $options = $this->config;
        $options['runtime'] = 'long-running';
        $options['singleHostAcknowledged'] = true;
        $options['processing']['mode'] = 'worker';
        $options['processing']['spawn'] = 'never';
        $options['storage']['root'] = $this->storageRoot();
        if (($options['metadata']['filename'] ?? '') === '') {
            unset($options['metadata']['filename']);
        }

        return $options;
    }

    public function markFailed(string $fileId, \Throwable $error): void
    {
        if ($fileId === '') {
            return;
        }
        $code = $error instanceof \Filevora\Errors\FileSdkError ? $error->code : 'FFMPEG_FAILED';
        $state = $code === 'MALWARE_DETECTED' ? 'quarantined' : 'failed';
        $this->logger->error('processing.failed', ['fileId' => $fileId, 'code' => $code]);
        $row = $this->store()->getAsset($fileId);
        if ($row === null) {
            return;
        }
        $meta = json_decode((string) $row['metadata_json'], true);
        if (!is_array($meta)) {
            $meta = [];
        }
        if (str_starts_with($code, 'MALWARE_')) {
            $meta['filevoraSafetyError'] = $code;
        }
        $this->store()->updateAsset($fileId, [
            'processing_state' => $state,
            'metadata_json' => Support::json($meta),
            'updated_at' => Support::nowIso(),
        ]);
        $this->emitWebhook($fileId, 'processing.failed');
    }

    /**
     * Records a final description failure. The asset's processing state is not touched. The stored
     * error is the catalog message of a Filevora error, or a fixed text for anything else, so a
     * provider message or an internal path never reaches the asset record.
     */
    public function markDescriptionFailed(string $fileId, \Throwable $error): void
    {
        $code = $error instanceof \Filevora\Errors\FileSdkError ? $error->code : Snapshot::DESCRIPTION_ERROR_CODE;
        $message = $error instanceof \Filevora\Errors\FileSdkError ? $error->getMessage() : 'The description could not be created.';
        $this->logger->warning('description.failed', ['fileId' => $fileId, 'code' => $code]);
        $this->store()->updateAsset($fileId, [
            'description_status' => 'failed',
            'description_error' => substr($message, 0, 500),
            'updated_at' => Support::nowIso(),
        ]);
        $this->emitDescriptionWebhook($fileId, 'description.failed');
    }

    /** A webhook that cannot be queued must not change the outcome of the description. */
    private function emitDescriptionWebhook(string $fileId, string $event): void
    {
        try {
            $this->emitWebhook($fileId, $event);
        } catch (\Throwable $error) {
            $this->logger->warning('description.webhook_failed', ['fileId' => $fileId, 'event' => $event]);
        }
    }

    /**
     * Queues the description of an asset when one was requested (per asset or by the global
     * setting). Safe to call from every place that ends processing: it does nothing when no
     * description was requested, when the description is already done, or when a description job
     * for this asset is already queued or running. A failure to queue never fails the caller.
     */
    public function maybeDescribe(string $fileId, bool $allowOriginal): void
    {
        $row = $this->store()->getAsset($fileId);
        if ($row === null || empty($row['describe_requested'])) {
            return;
        }
        if (($row['description_status'] ?? '') === 'done') {
            return;
        }
        $job = $this->job('describe', $fileId, (string) $row['tenant_id'], ['allowOriginal' => $allowOriginal]);
        if ($this->config['processing']['mode'] !== 'sync' && $this->describeJobIsActive((string) $job['id'])) {
            return;
        }
        try {
            $this->enqueue($job);
        } catch (\Throwable) {
            // A description failure must not fail the upload that queued it.
        }
    }

    /** A describe job is active while it is queued, or processing and not older than the stale limit. */
    private function describeJobIsActive(string $jobId): bool
    {
        $existing = $this->queue()->get($jobId);
        if ($existing === null) {
            return false;
        }
        $state = (string) ($existing['state'] ?? '');
        if ($state === JobState::Queued->value) {
            return true;
        }
        if ($state === JobState::Processing->value) {
            $updated = strtotime((string) ($existing['updatedAt'] ?? '')) ?: 0;

            return $updated > time() - self::DESCRIBE_STALE_SECONDS;
        }

        return false;
    }

    public function runDescription(string $fileId, bool $allowOriginal): void
    {
        $row = $this->store()->getAsset($fileId);
        if ($row === null || empty($row['describe_requested'])) {
            return;
        }
        if (($row['description_status'] ?? '') === 'done') {
            return;
        }
        if (($row['description_status'] ?? '') === 'failed' && !$allowOriginal) {
            return;
        }
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE');
        }
        if ($this->config['gemini']['apiKey'] === '') {
            throw \Filevora\fail('DESCRIPTION_NOT_CONFIGURED');
        }
        $bytes = $this->storage()->getObject((string) $row['original_object_key']);
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $result = Gemini::describe($this->config['gemini'], $bytes, $mime, $this->httpClient());
        $tags = [];
        foreach ($result['tags'] as $tag) {
            if (is_array($tag) && isset($tag['tag'], $tag['category'])) {
                $tags[] = ['tag' => (string) $tag['tag'], 'category' => (string) $tag['category']];
            }
        }
        $this->store()->replaceTags($fileId, $tags);
        try {
            $vector = Gemini::embedDocument($this->config['gemini'], (string) $row['original_name'], $result, $this->httpClient());
            $packed = pack('g*', ...$vector);
            $this->store()->putEmbedding([
                'asset_id' => $fileId,
                'tenant_id' => $row['tenant_id'],
                'model' => $this->config['gemini']['embeddingModel'],
                'dimensions' => count($vector),
                'embedding' => $packed,
                'source' => 'description',
                'content_hash' => Support::sha256((string) $row['original_name'] . "\n" . $result['description_long']),
                'embedded_at' => Support::nowIso(),
            ]);
        } catch (\Throwable) {
            $this->store()->deleteEmbedding($fileId);
        }
        // The status flips to done last, so a client that sees `done` also finds the tags and embedding.
        $this->store()->updateAsset($fileId, [
            'description_long' => $result['description_long'],
            'description_short' => $result['description_short'],
            'description_status' => 'done',
            'description_error' => null,
            'described_at' => Support::nowIso(),
            'description_model' => $this->config['gemini']['model'],
            'updated_at' => Support::nowIso(),
        ]);
        $this->emitDescriptionWebhook($fileId, 'description.completed');
    }

    public function emitWebhook(string $fileId, string $event): void
    {
        $row = $this->store()->getAsset($fileId);
        if ($row === null) {
            return;
        }
        $meta = json_decode((string) $row['metadata_json'], true);
        if (!is_array($meta)) {
            $meta = [];
        }
        $url = (string) ($meta['filevoraWebhookUrl'] ?? ($this->config['webhooks']['url'] ?? ''));
        $secret = (string) ($meta['filevoraWebhookSecret'] ?? ($this->config['webhooks']['secret'] ?? ''));
        if ($url === '' || $secret === '') {
            return;
        }
        $body = Support::json($this->processingSnapshot($fileId, [
            'principal' => ['id' => $row['owner_id'], 'tenantId' => $row['tenant_id']],
        ]));
        $job = $this->job('webhook', $fileId, (string) $row['tenant_id'], [
            'url' => $url,
            'secret' => $secret,
            'event' => $event,
            'body' => $body,
        ]);
        if ($this->config['processing']['mode'] === 'sync') {
            try {
                $this->pipeline()->run(Job::fromRow($job));
            } catch (\Throwable) {
                // Webhook delivery is retried by the worker. It does not fail the upload.
            }

            return;
        }
        $this->queue()->push($job['id'], 'webhook', $job['data'], (int) $job['maxAttempts']);
    }

    /** @param array<string, mixed> $job */
    public function enqueue(array $job): void
    {
        if ($this->config['processing']['mode'] === 'sync' && ($job['data']['type'] ?? '') !== 'webhook') {
            $this->pipeline()->run(Job::fromRow($job));

            return;
        }
        $this->queue()->push((string) $job['id'], (string) $job['data']['type'], $job['data'], (int) $job['maxAttempts']);
        if (($this->config['processing']['spawn'] ?? '') === 'on-demand' && $this->config['processing']['mode'] === 'worker') {
            $this->ensureWorker();
        }
    }

    /** Rewrite a stored original when EXIF location data must not survive. @return array{key:string,bytes:int,etag:string,checksum:string}|null */
    private function applyExifStrip(string $key, ?string $mime = null): ?array
    {
        $mode = (string) ($this->config['safety']['exif'] ?? 'gps');
        if ($mode === 'none') {
            return null;
        }
        if ($mime !== null && !str_starts_with($mime, 'image/')) {
            return null;
        }
        $prefix = $this->storage()->getObjectRange($key, 0, 15);
        if (!str_starts_with($prefix, "\xFF\xD8") && !str_starts_with($prefix, "\x89PNG")) {
            return null;
        }
        $bytes = $this->storage()->getObject($key);
        $stripped = Exif::strip($bytes, $mode);
        if ($stripped === $bytes) {
            return null;
        }

        return $this->storage()->putObject($key, $stripped, $mime);
    }

    private function stripFileInPlace(string $path): void
    {
        $mode = (string) ($this->config['safety']['exif'] ?? 'gps');
        if ($mode === 'none' || !is_file($path)) {
            return;
        }
        $prefix = file_get_contents($path, false, null, 0, 16);
        if ($prefix === false || (!str_starts_with($prefix, "\xFF\xD8") && !str_starts_with($prefix, "\x89PNG"))) {
            return;
        }
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            return;
        }
        $stripped = Exif::strip($bytes, $mode);
        if ($stripped !== $bytes) {
            file_put_contents($path, $stripped);
        }
    }

    /** @param array<string, mixed> $ctx */
    private function afterVerified(string $fileId, array $ctx): void
    {
        $row = $this->store()->getAsset($fileId);
        $this->logger->info('upload.verified', ['fileId' => $fileId]);
        if ($row === null || empty($row['original_object_key'])) {
            return;
        }
        $scan = Scanner::scan($this->config, $this->storage(), (string) $row['original_object_key']);
        if ($scan !== null) {
            $meta = json_decode((string) $row['metadata_json'], true);
            if (!is_array($meta)) {
                $meta = [];
            }
            $meta['filevoraSafetyError'] = $scan;
            $this->store()->updateAsset($fileId, [
                'upload_state' => 'expired',
                'processing_state' => $scan === 'MALWARE_DETECTED' ? 'quarantined' : 'failed',
                'metadata_json' => Support::json($meta),
                'updated_at' => Support::nowIso(),
            ]);

            return;
        }
        $mime = (string) $row['detected_mime'];
        $preset = (string) ($row['preset'] ?: $this->config['defaults']['preset']);
        $this->emitWebhook($fileId, 'upload.completed');
        if (!Presets::shouldQueue($preset, $mime, $this->config['presets'])) {
            $this->maybeDescribe($fileId, true);

            return;
        }
        $this->store()->updateAsset($fileId, ['processing_state' => 'queued', 'updated_at' => Support::nowIso()]);
        $job = $this->job('preset', $fileId, (string) $row['tenant_id'], ['preset' => $preset]);
        $this->enqueue($job);
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $filters */
    private function rowMatches(array $row, array $filters, string $tenant, string $principalId = ''): bool
    {
        if (($row['tenant_id'] ?? '') !== $tenant || !empty($row['deleted_at']) || ($row['upload_state'] ?? '') !== 'verified') {
            return false;
        }
        if (empty($filters['includeHidden']) && (int) ($row['library_hidden'] ?? 0) === 1) {
            return false;
        }
        if (!empty($filters['favorited']) && !$this->store()->isFavorite($tenant, $principalId, (string) $row['id'])) {
            return false;
        }
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        if ($filters['type'] !== []) {
            $text = $row['text_content'] ?? null;
            $isText = is_string($text) && $text !== '';
            $kind = $isText ? 'text' : match (Mime::family($mime)) {
                'image' => 'image',
                'video' => 'video',
                'audio' => 'audio',
                default => 'document',
            };
            if (!in_array($kind, $filters['type'], true)) {
                return false;
            }
        }
        if ($filters['visibility'] !== null && ($row['visibility'] ?? '') !== $filters['visibility']) {
            return false;
        }
        if ($filters['preset'] !== null && ($row['preset'] ?? '') !== $filters['preset']) {
            return false;
        }
        if ($filters['status'] !== null) {
            $state = $filters['status'] === 'completed' ? 'ready' : $filters['status'];
            if (($row['processing_state'] ?? '') !== $state) {
                return false;
            }
        }
        if ($filters['filename'] !== null && !str_contains(strtolower((string) $row['original_name']), strtolower($filters['filename']))) {
            return false;
        }
        if ($filters['sizeMin'] !== null && (int) $row['bytes'] < $filters['sizeMin']) {
            return false;
        }
        if ($filters['sizeMax'] !== null && (int) $row['bytes'] > $filters['sizeMax']) {
            return false;
        }
        if ($filters['mime'] !== null && !str_starts_with($mime, $filters['mime'])) {
            return false;
        }
        $created = (string) ($row['created_at'] ?? '');
        if ($filters['createdFrom'] !== null && $created < $filters['createdFrom']) {
            return false;
        }
        if ($filters['createdTo'] !== null && $created > $filters['createdTo']) {
            return false;
        }
        $updated = (string) ($row['updated_at'] ?? '');
        if ($filters['updatedFrom'] !== null && $updated < $filters['updatedFrom']) {
            return false;
        }
        if ($filters['updatedTo'] !== null && $updated > $filters['updatedTo']) {
            return false;
        }
        if (!$this->rowMatchesMedia($row, $filters)) {
            return false;
        }

        return $this->rowMatchesDescription($row, $filters);
    }

    /** Duration and pixel filters match any ready variant. @param array<string, mixed> $row @param array<string, mixed> $filters */
    private function rowMatchesMedia(array $row, array $filters): bool
    {
        $needs = $filters['durationMin'] !== null || $filters['durationMax'] !== null
            || $filters['widthMin'] !== null || $filters['heightMin'] !== null;
        if (!$needs) {
            return true;
        }
        $ready = [];
        foreach ($this->store()->variants((string) $row['id']) as $variant) {
            if (($variant['status'] ?? '') === 'ready') {
                $ready[] = $variant;
            }
        }
        if ($filters['durationMin'] !== null) {
            $hit = false;
            foreach ($ready as $variant) {
                if ((int) ($variant['duration_ms'] ?? -1) >= $filters['durationMin']) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return false;
            }
        }
        if ($filters['durationMax'] !== null) {
            $hit = false;
            foreach ($ready as $variant) {
                if ($variant['duration_ms'] !== null && $variant['duration_ms'] !== '' && (int) $variant['duration_ms'] <= $filters['durationMax']) {
                    $hit = true;
                    break;
                }
            }
            if (!$hit) {
                return false;
            }
        }
        if ($filters['widthMin'] !== null && !$this->variantAtLeast($ready, 'width', $filters['widthMin'])) {
            return false;
        }
        if ($filters['heightMin'] !== null && !$this->variantAtLeast($ready, 'height', $filters['heightMin'])) {
            return false;
        }

        return true;
    }

    /** @param list<array<string, mixed>> $variants */
    private function variantAtLeast(array $variants, string $field, int $min): bool
    {
        foreach ($variants as $variant) {
            if ((int) ($variant[$field] ?? -1) >= $min) {
                return true;
            }
        }

        return false;
    }

    /**
     * Description, tag, and text filters. They need stored mode and a Gemini key (see assertListMode).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $filters
     */
    private function rowMatchesDescription(array $row, array $filters): bool
    {
        $description = (string) ($row['description_long'] ?? '');
        if ($filters['descriptionStatus'] !== null && (string) ($row['description_status'] ?? '') !== $filters['descriptionStatus']) {
            return false;
        }
        if ($filters['hasDescription'] !== null && ($description !== '') !== $filters['hasDescription']) {
            return false;
        }
        if ($filters['q'] !== null) {
            $short = strtolower((string) ($row['description_short'] ?? ''));
            $long = strtolower($description);
            foreach (preg_split('/\s+/', strtolower((string) $filters['q'])) ?: [] as $word) {
                if ($word === '') {
                    continue;
                }
                if (!str_contains($short, $word) && !str_contains($long, $word)) {
                    return false;
                }
            }
        }
        if ($filters['tags'] === [] && $filters['tagsAll'] === [] && $filters['tagCategory'] === null) {
            return true;
        }
        $names = [];
        foreach ($this->store()->tags((string) $row['id']) as $tag) {
            if ($filters['tagCategory'] !== null && $tag['category'] !== $filters['tagCategory']) {
                continue;
            }
            $names[] = $tag['tag'];
        }
        if ($filters['tags'] !== [] && array_intersect($filters['tags'], $names) === []) {
            return false;
        }
        if ($filters['tagsAll'] !== [] && array_diff($filters['tagsAll'], $names) !== []) {
            return false;
        }

        return $names !== [] || ($filters['tags'] === [] && $filters['tagsAll'] === []);
    }

    /** @param array<string, mixed> $ctx @param array<string, mixed> $filters @return list<array<string, mixed>> */
    private function matching(array $ctx, array $filters): array
    {
        $rows = [];
        foreach ($this->store()->assetsForTenant($this->tenant($ctx)) as $row) {
            if ($this->rowMatches($row, $filters, $this->tenant($ctx), (string) ($ctx['principal']['id'] ?? ''))) {
                $rows[] = $row;
            }
        }
        $sort = $filters['sort'];
        $dir = $filters['order'] === 'asc' ? 1 : -1;
        usort($rows, function ($a, $b) use ($sort, $dir) {
            $left = $this->sortValue($a, $sort);
            $right = $this->sortValue($b, $sort);
            $cmp = $left <=> $right;
            if ($cmp === 0) {
                $cmp = $a['id'] <=> $b['id'];
            }

            return $cmp * $dir;
        });
        if ($filters['cursor'] !== null) {
            $raw = Support::base64UrlDecode($filters['cursor']);
            $parts = explode("\n", $raw, 2);
            $cursorValue = $parts[0];
            $cursorId = $parts[1] ?? '';
            $rows = array_values(array_filter($rows, function ($row) use ($sort, $dir, $cursorValue, $cursorId) {
                $value = $this->sortValue($row, $sort);
                if ($dir < 0) {
                    return $value < $cursorValue || ($value === $cursorValue && $row['id'] < $cursorId);
                }

                return $value > $cursorValue || ($value === $cursorValue && $row['id'] > $cursorId);
            }));
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function sortValue(array $row, string $sort): string
    {
        return match ($sort) {
            'updated' => (string) ($row['updated_at'] ?? ''),
            'size' => str_pad((string) ($row['bytes'] ?? 0), 20, '0', STR_PAD_LEFT),
            'filename' => strtolower((string) ($row['original_name'] ?? '')),
            default => (string) ($row['created_at'] ?? ''),
        };
    }

    /** @param array<string, mixed> $filters */
    private function assertListMode(array $filters): void
    {
        $tagFilter = $filters['tags'] !== [] || $filters['tagsAll'] !== [] || $filters['tagCategory'] !== null;
        $descriptionFilter = $filters['q'] !== null || $filters['descriptionStatus'] !== null || $filters['hasDescription'] !== null;
        if ($tagFilter && $this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE', [
                'message' => 'Tag filters need a database. Set FILEVORA_DATABASE_URL.',
            ]);
        }
        if (!$descriptionFilter) {
            return;
        }
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE', [
                'message' => 'Description filters need a database. Set FILEVORA_DATABASE_URL.',
            ]);
        }
        if ($this->config['gemini']['apiKey'] === '') {
            throw \Filevora\fail('DESCRIPTION_NOT_CONFIGURED', [
                'message' => 'Description filters need a Gemini API key. Set FILEVORA_GEMINI_API_KEY.',
            ]);
        }
    }

    /** @param array<string, mixed> $row */
    private function record(array $row, bool $detailed, string $principalId = ''): array
    {
        $meta = json_decode((string) ($row['metadata_json'] ?? '{}'), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        unset($meta['filevoraWebhookSecret']);
        $tags = $this->store()->tags((string) $row['id']);
        $text = $row['text_content'] ?? null;
        $variants = [];
        foreach ($this->store()->variants((string) $row['id']) as $variant) {
            if (($variant['status'] ?? '') !== 'ready') {
                continue;
            }
            $item = [
                'id' => $variant['id'],
                'fileId' => $variant['file_id'],
                'name' => $variant['name'],
                'recipeId' => $variant['recipe_id'],
                'recipeVersion' => (int) $variant['recipe_version'],
                'mimeType' => $variant['mime'],
                'bytes' => (int) $variant['bytes'],
                'checksum' => $variant['checksum'],
                'status' => 'ready',
                'createdAt' => $variant['created_at'],
            ];
            if ($detailed && !empty($variant['width'])) {
                $item['width'] = (int) $variant['width'];
                $item['height'] = (int) $variant['height'];
            }
            if ($detailed && !empty($variant['duration_ms'])) {
                $item['durationMs'] = (int) $variant['duration_ms'];
            }
            $variants[] = $item;
        }
        $record = [
            'id' => $row['id'],
            'tenantId' => $row['tenant_id'],
            'ownerId' => $row['owner_id'],
            'originalName' => $row['original_name'],
            'declaredMime' => $row['declared_mime'],
            'detectedMime' => $row['detected_mime'],
            'bytes' => (int) $row['bytes'],
            'checksum' => $row['checksum'],
            'visibility' => $row['visibility'],
            'uploadState' => $row['upload_state'],
            'processingState' => $row['processing_state'],
            'preset' => $row['preset'],
            'metadata' => $meta,
            'attrs' => Support::publicAttrs($meta),
            'tags' => $tags,
            'libraryHidden' => (int) ($row['library_hidden'] ?? 0) === 1,
            'textContent' => is_string($text) ? $text : null,
            'pinned' => !empty($row['pinned']),
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
            'deletedAt' => $row['deleted_at'],
            'variants' => $variants,
            'asset' => $this->assetInfo($row, $variants, $detailed),
        ];
        if (!empty($row['describe_requested']) || !empty($row['description_status'])) {
            $record['description'] = [
                'long' => $row['description_long'] ?? null,
                'short' => $row['description_short'] ?? null,
                'status' => $row['description_status'] ?? null,
                'error' => $row['description_error'] ?? null,
                'describedAt' => $row['described_at'] ?? null,
                'model' => $row['description_model'] ?? null,
                'tags' => $tags,
            ];
        }
        if ($this->config['metadata']['mode'] === 'stored' && $principalId !== '') {
            $record['favorited'] = $this->store()->isFavorite((string) $row['tenant_id'], $principalId, (string) $row['id']);
        }

        return $record;
    }

    /** @param array<string, mixed> $row @param list<array<string, mixed>> $variants */
    private function assetInfo(array $row, array $variants, bool $detailed): array
    {
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $status = match ($row['processing_state'] ?? '') {
            'queued' => 'queued',
            'processing', 'retrying' => 'processing',
            'ready' => 'completed',
            'partially_ready' => 'partial',
            'failed', 'deleted' => 'failed',
            default => 'none',
        };
        $versions = [];
        if (($row['upload_state'] ?? '') === 'verified') {
            $versions['_original'] = [
                'version' => '_original',
                'status' => 'ready',
                'mime' => $mime,
                'bytes' => (int) $row['bytes'],
            ];
        }
        foreach ($variants as $variant) {
            $entry = [
                'version' => $variant['name'],
                'status' => 'ready',
                'mime' => $variant['mimeType'],
                'bytes' => $variant['bytes'],
            ];
            if ($detailed && isset($variant['width'])) {
                $entry['width'] = $variant['width'];
                $entry['height'] = $variant['height'];
            }
            $versions[$variant['name']] = $entry;
        }

        $text = $row['text_content'] ?? null;
        $kind = is_string($text) && $text !== '' ? 'text' : Mime::kind($mime);

        return [
            'assetId' => $row['id'],
            'kind' => $kind,
            'processingStatus' => $status,
            'versions' => $versions,
            'createdAt' => $row['created_at'],
            'updatedAt' => $row['updated_at'],
        ];
    }

    /** @param array<string, mixed> $row @return array<string, array<string, mixed>> */
    private function versionTargets(array $row, string $base, int $ttl, bool $proxy = false): array
    {
        $targets = [];
        $public = ($row['visibility'] ?? '') === 'public';
        $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
        $expires = gmdate('Y-m-d\TH:i:s.000\Z', time() + $ttl);
        if ($public) {
            $targets['_original'] = [
                'url' => $base . '/public/' . rawurlencode((string) $row['id']) . '/_original',
                'expiresAt' => $expires,
                'mimeType' => $mime,
                'bytes' => (int) $row['bytes'],
            ];
        } elseif (!$proxy && $this->config['storage']['driver'] === 's3' && !empty($row['original_object_key'])) {
            $signed = $this->s3()->signDownload((string) $row['original_object_key'], $ttl, Support::safeDownloadName((string) $row['original_name']), $mime);
            $targets['_original'] = [
                'url' => $signed['url'],
                'expiresAt' => $signed['expiresAt'],
                'mimeType' => $mime,
                'bytes' => (int) $row['bytes'],
            ];
        } else {
            $signed = $this->signUrl((string) $row['id'], ['version' => '_original', 'expiresIn' => $ttl, 'baseUrl' => $base], [
                'principal' => ['id' => $row['owner_id'], 'tenantId' => $row['tenant_id']],
            ]);
            $targets['_original'] = [
                'url' => $signed['url'],
                'expiresAt' => $signed['expiresAt'],
                'mimeType' => $mime,
                'bytes' => (int) $row['bytes'],
            ];
        }
        foreach ($this->store()->variants((string) $row['id']) as $variant) {
            if (($variant['status'] ?? '') !== 'ready') {
                continue;
            }
            if ($public) {
                $url = $base . '/public/' . rawurlencode((string) $row['id']) . '/' . rawurlencode((string) $variant['name']);
                $exp = $expires;
            } else {
                $signed = $this->signUrl((string) $row['id'], ['version' => $variant['name'], 'expiresIn' => $ttl, 'baseUrl' => $base], [
                    'principal' => ['id' => $row['owner_id'], 'tenantId' => $row['tenant_id']],
                ]);
                $url = $signed['url'];
                $exp = $signed['expiresAt'];
            }
            $targets[$variant['name']] = [
                'url' => $url,
                'expiresAt' => $exp,
                'mimeType' => $variant['mime'],
                'bytes' => (int) $variant['bytes'],
                'variantId' => $variant['id'],
            ];
            if (!empty($variant['width'])) {
                $targets[$variant['name']]['width'] = (int) $variant['width'];
                $targets[$variant['name']]['height'] = (int) $variant['height'];
            }
        }

        return $targets;
    }

    /** @param array{f:string,n:string,exp:int,s:string,d?:string,disp?:string} $claims @param array{start?:int,end?:int}|null $range */
    private function openClaims(array $claims, ?array $range, bool $skipSalt): array
    {
        $row = $this->store()->getAsset($claims['f']);
        if ($row === null || !empty($row['deleted_at'])) {
            throw \Filevora\fail('DELIVERY_NOT_FOUND');
        }
        if (!$skipSalt && (string) ($row['url_salt'] ?? '') !== $claims['s']) {
            throw \Filevora\fail('DELIVERY_REVOKED');
        }
        $version = $claims['n'];
        $text = $this->openTextContent($row, $claims, $range, $version);
        if ($text !== null) {
            return $text;
        }
        if (empty($row['original_object_key'])) {
            throw \Filevora\fail('DELIVERY_NOT_FOUND');
        }
        if ($version === 'original' || $version === '_original') {
            $key = (string) $row['original_object_key'];
            $mime = (string) ($row['detected_mime'] ?: $row['declared_mime']);
            $total = (int) $row['bytes'];
            $download = $claims['d'] ?? Support::safeDownloadName((string) $row['original_name']);
        } else {
            $found = null;
            foreach ($this->store()->variants($claims['f']) as $variant) {
                if (($variant['status'] ?? '') === 'ready' && ($variant['name'] === $version || $variant['id'] === $version)) {
                    $found = $variant;
                    break;
                }
            }
            if ($found === null) {
                throw \Filevora\fail('DELIVERY_NOT_FOUND');
            }
            $key = (string) $found['storage_key'];
            $mime = (string) $found['mime'];
            $total = (int) $found['bytes'];
            $download = $claims['d'] ?? $version;
        }
        $this->store()->updateAsset($claims['f'], ['last_accessed_at' => Support::nowIso()]);
        $start = $range['start'] ?? null;
        if ($start !== null) {
            $end = $range['end'] ?? ($total - 1);
            if ($start < 0 || $start >= $total || $end < $start || $end >= $total) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The requested byte range is outside the object.']);
            }
            return $this->withDisposition([
                'status' => 206,
                'mimeType' => $mime,
                'bytes' => $end - $start + 1,
                'total' => $total,
                'start' => $start,
                'end' => $end,
                'fileName' => $download,
                'body' => $this->storage()->openRange($key, $start, $end - $start + 1),
            ], $claims);
        }

        return $this->withDisposition([
            'status' => 200,
            'mimeType' => $mime,
            'bytes' => $total,
            'total' => $total,
            'fileName' => $download,
            'body' => $this->storage()->openRead($key),
        ], $claims);
    }

    /**
     * Text assets have no object. The original version is the stored text.
     *
     * @param array<string, mixed> $row
     * @param array{f:string,n:string,exp:int,s:string,d?:string,disp?:string} $claims
     * @param array{start?:int,end?:int}|null $range
     * @return array<string, mixed>|null
     */
    private function openTextContent(array $row, array $claims, ?array $range, string $version): ?array
    {
        if ($version !== 'original' && $version !== '_original') {
            return null;
        }
        $text = $row['text_content'] ?? null;
        if (!is_string($text) || $text === '') {
            return null;
        }
        $total = strlen($text);
        $start = $range['start'] ?? null;
        if ($start !== null) {
            $end = $range['end'] ?? ($total - 1);
            if ($start < 0 || $start >= $total || $end < $start || $end >= $total) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'The requested byte range is outside the object.']);
            }
            $slice = substr($text, $start, $end - $start + 1);

            return $this->withDisposition([
                'status' => 206,
                'mimeType' => 'text/plain; charset=utf-8',
                'bytes' => strlen($slice),
                'total' => $total,
                'start' => $start,
                'end' => $end,
                'fileName' => $claims['d'] ?? Support::safeDownloadName((string) $row['original_name']),
                'body' => $slice,
            ], $claims);
        }

        return $this->withDisposition([
            'status' => 200,
            'mimeType' => 'text/plain; charset=utf-8',
            'bytes' => $total,
            'total' => $total,
            'fileName' => $claims['d'] ?? Support::safeDownloadName((string) $row['original_name']),
            'body' => $text,
        ], $claims);
    }

    /**
     * @param array<string, mixed> $opened
     * @param array{disp?:string} $claims
     * @return array<string, mixed>
     */
    private function withDisposition(array $opened, array $claims): array
    {
        if (($claims['disp'] ?? null) === 'inline' || ($claims['disp'] ?? null) === 'attachment') {
            $opened['disposition'] = $claims['disp'];
        }

        return $opened;
    }

    public function invalidateDeliveryCache(string $tenantId, string $assetId): void
    {
        DeliveryCache::invalidate($this->config, $tenantId, $assetId);
    }

    /** @param array<string, mixed> $session */
    private function presentSession(array $session): array
    {
        $parts = [];
        foreach ($this->store()->parts((string) $session['id']) as $part) {
            $parts[] = [
                'partNumber' => (int) $part['part_number'],
                'etag' => $part['etag'],
                'bytes' => (int) $part['bytes'],
                'checksum' => $part['checksum'],
                'completedAt' => $part['completed_at'],
            ];
        }

        return [
            'id' => $session['id'],
            'assetId' => $session['file_id'],
            'fileId' => $session['file_id'],
            'tenantId' => $session['tenant_id'],
            'ownerId' => $session['owner_id'],
            'status' => $session['status'],
            'transport' => $session['transport'],
            'partSize' => (int) $session['part_size'],
            'declaredBytes' => (int) $session['declared_bytes'],
            'partCount' => (int) $session['part_count'],
            'expiresAt' => $session['expires_at'],
            'receivedParts' => $parts,
        ];
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    private function requireSession(string $sessionId, array $ctx, bool $open): array
    {
        $session = $this->store()->sessionById($sessionId);
        if ($session === null || ($session['tenant_id'] ?? '') !== $this->tenant($ctx) || ($session['owner_id'] ?? '') !== (string) $ctx['principal']['id']) {
            throw \Filevora\fail('NOT_FOUND');
        }
        if (!$open) {
            return $session;
        }
        if (in_array($session['status'], ['aborted', 'expired'], true)) {
            throw \Filevora\fail('UPLOAD_SESSION_EXPIRED');
        }
        if (strtotime((string) $session['expires_at']) !== false && strtotime((string) $session['expires_at']) <= time()) {
            $session['status'] = 'expired';
            $this->store()->saveSession($session);
            throw \Filevora\fail('UPLOAD_SESSION_EXPIRED');
        }

        return $session;
    }

    /** @param array<string, mixed> $ctx @return array<string, mixed> */
    private function requireAsset(string $fileId, array $ctx): array
    {
        $row = $this->store()->getAsset($fileId);
        if ($row === null || ($row['tenant_id'] ?? '') !== $this->tenant($ctx) || !empty($row['deleted_at']) || ($row['upload_state'] ?? '') === 'aborted') {
            throw \Filevora\fail('ASSET_NOT_FOUND');
        }

        return $row;
    }

    /** @param array<string, mixed> $input */
    private function assertUploadFields(array $input): void
    {
        if (!isset($input['filename'], $input['mimeType'], $input['bytes']) || !is_numeric($input['bytes'])) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'filename, mimeType, and bytes are required.']);
        }
    }

    private function normalizeChecksum(mixed $checksum): ?string
    {
        if ($checksum === null || $checksum === '') {
            return null;
        }
        if (!is_string($checksum) || !preg_match('/^[a-f0-9]{64}$/i', $checksum)) {
            throw \Filevora\fail('CHECKSUM_MISMATCH', ['message' => 'checksum must be a SHA-256 hex digest.']);
        }

        return strtolower($checksum);
    }

    /** @param array<string, mixed> $input */
    private function metadataWithWebhook(array $input): string
    {
        $meta = json_decode($this->hostMetadataJson($input), true);
        if (!is_array($meta)) {
            $meta = [];
        }
        if (isset($input['webhook']) && is_array($input['webhook'])) {
            $url = (string) ($input['webhook']['url'] ?? '');
            $secret = (string) ($input['webhook']['secret'] ?? ($this->config['webhooks']['secret'] ?? ''));
            if ($url === '' || $secret === '') {
                throw \Filevora\fail('WEBHOOK_REJECTED');
            }
            Webhook::assertTarget($url, $this->config);
            $meta['filevoraWebhookUrl'] = $url;
            $meta['filevoraWebhookSecret'] = $secret;
        }

        return Support::json($meta);
    }

    /** Host attrs or metadata. Keys starting with filevora are rejected here and added by the caller. */
    private function hostMetadataJson(array $input): string
    {
        if (array_key_exists('attrs', $input)) {
            return Support::metadataObject($input['attrs']);
        }
        if (array_key_exists('metadata', $input)) {
            return Support::metadataObject($input['metadata']);
        }

        return '{}';
    }

    private function requireStored(string $feature): void
    {
        if ($this->config['metadata']['mode'] === 'stored') {
            return;
        }
        throw \Filevora\fail('FEATURE_REQUIRES_STORED_MODE', [
            'message' => $feature . ' requires stored metadata mode.',
        ]);
    }

    /**
     * @param list<mixed> $tags
     * @return list<array{tag:string,category:string}>
     */
    private function normaliseManualTags(array $tags): array
    {
        $allowed = ['subject', 'action', 'style', 'purpose', 'emotion', 'kind', 'language', 'custom'];
        $seen = [];
        $output = [];
        foreach ($tags as $entry) {
            if (!is_array($entry)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'A tag name is invalid.']);
            }
            $tag = strtolower(trim((string) ($entry['tag'] ?? '')));
            $category = strtolower(trim((string) ($entry['category'] ?? 'custom')));
            if ($tag === '' || strlen($tag) > 64 || !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $tag)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'A tag name is invalid.']);
            }
            if (!in_array($category, $allowed, true)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'A tag category is invalid.']);
            }
            $key = $category . ':' . $tag;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $output[] = ['tag' => $tag, 'category' => $category];
        }
        if (count($output) > 32) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'An asset can have at most 32 tags.']);
        }

        return $output;
    }

    private function visibility(mixed $value): string
    {
        if ($value === 'public') {
            if (!$this->config['defaults']['allowPublicFiles']) {
                throw \Filevora\fail('FORBIDDEN', ['message' => 'Public files are disabled.']);
            }

            return 'public';
        }

        return 'private';
    }

    private function describeIntent(mixed $flag): bool
    {
        $wanted = $flag === true || ($flag === null && $this->config['gemini']['describeAssets'] === true);
        if ($flag === false || !$wanted) {
            return false;
        }
        if ($this->config['metadata']['mode'] !== 'stored') {
            throw \Filevora\fail('DESCRIPTION_REQUIRES_DATABASE');
        }
        if ($this->config['gemini']['apiKey'] === '') {
            throw \Filevora\fail('DESCRIPTION_NOT_CONFIGURED');
        }

        return true;
    }

    private function markDescribePending(string $fileId): void
    {
        $this->store()->updateAsset($fileId, [
            'describe_requested' => 1,
            'description_status' => 'pending',
            'description_error' => null,
        ]);
    }

    /** @param array<string, mixed> $ctx */
    private function assertQuota(array $ctx, int $bytes): void
    {
        $quota = (int) ($this->config['defaults']['tenantQuotaBytes'] ?? 0);
        if ($quota <= 0) {
            return;
        }
        if ($this->store()->sumBytes($this->tenant($ctx)) + $bytes > $quota) {
            throw \Filevora\fail('QUOTA_EXCEEDED');
        }
    }

    private function resolveDetected(string $prefix, string $declared): string
    {
        $detected = Mime::sniff($prefix);
        if ($detected === null && $declared === 'text/csv' && !str_contains($prefix, "\0")) {
            $detected = 'text/csv';
        }
        if ($detected === null) {
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }
        if (!Mime::compatible($declared, $detected)) {
            throw \Filevora\fail('MIME_MISMATCH', ['context' => ['declared' => $declared, 'detected' => $detected]]);
        }
        if (!Mime::allowed($detected, $this->config['defaults']['allowedMimeTypes'])) {
            throw \Filevora\fail('UNSUPPORTED_MIME');
        }

        return $detected;
    }

    private function assertDetectedSize(int $bytes, string $mime): void
    {
        $max = Mime::maxBytes($mime, $this->config['safety']['typeMaxBytes'], (int) $this->config['defaults']['maxFileBytes']);
        if ($bytes > $max) {
            throw \Filevora\fail('FILE_TOO_LARGE');
        }
    }

    /** @param array<string, mixed> $session */
    private function expectedPartBytes(array $session, int $partNumber): int
    {
        $partSize = (int) $session['part_size'];
        $count = (int) $session['part_count'];
        if ($partNumber < $count) {
            return $partSize;
        }

        return (int) $session['declared_bytes'] - $partSize * ($count - 1);
    }

    /** @return array<string, mixed> */
    private function newAsset(string $id, string $tenant, string $owner, string $filename, string $mime, int $bytes, string $visibility, string $preset, string $metadata, string $now): array
    {
        return [
            'id' => $id,
            'tenant_id' => $tenant,
            'owner_id' => $owner,
            'original_name' => $filename,
            'declared_mime' => $mime,
            'detected_mime' => null,
            'bytes' => $bytes,
            'checksum' => null,
            'original_object_key' => null,
            'visibility' => $visibility,
            'upload_state' => 'authorized',
            'processing_state' => 'none',
            'preset' => $preset,
            'metadata_json' => $metadata,
            'pinned' => 0,
            'created_at' => $now,
            'updated_at' => $now,
            'deleted_at' => null,
            'url_salt' => Support::base64Url(random_bytes(16)),
            'describe_requested' => 0,
        ];
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function job(string $type, string $fileId, string $tenantId, array $payload, ?int $maxAttempts = null): array
    {
        $sync = $this->config['processing']['mode'] === 'sync';
        $id = $sync ? 'inline_' . $fileId . '_' . $type : (in_array($type, ['preset', 'describe'], true) ? $type . '_' . $fileId : Support::createId('job'));

        return [
            'id' => $id,
            'maxAttempts' => $maxAttempts ?? (int) $this->config['queue']['maxAttempts'],
            'data' => [
                'fileId' => $fileId,
                'tenantId' => $tenantId,
                'type' => $type,
                'payload' => $payload,
                'schemaVersion' => Support::JOB_SCHEMA_VERSION,
            ],
        ];
    }

    /** @param array<string, mixed> $job */
    private function jobStateName(array $job): string
    {
        $state = JobState::tryFrom((string) ($job['state'] ?? ''));

        return $state === null ? JobState::Queued->value : $state->value;
    }

    /** @param array<string, mixed> $job */
    private function presentJob(array $job, string $state): array
    {
        $error = $job['error'] ?? null;
        $code = null;
        $message = null;
        if (is_string($error) && str_contains($error, ': ')) {
            [$code, $message] = explode(': ', $error, 2);
        } elseif (is_string($error)) {
            $code = 'FFMPEG_FAILED';
            $message = $error;
        }

        return [
            'id' => $job['id'],
            'fileId' => $job['data']['fileId'] ?? '',
            'tenantId' => $job['data']['tenantId'] ?? '',
            'type' => $job['data']['type'] ?? $job['type'] ?? '',
            'state' => $state,
            'attempts' => (int) ($job['attempts'] ?? 0),
            'maxAttempts' => (int) ($job['maxAttempts'] ?? $this->config['queue']['maxAttempts']),
            'schemaVersion' => Support::JOB_SCHEMA_VERSION,
            'errorCode' => $code,
            'errorMessage' => $message,
            'result' => $job['result'] ?? null,
            'createdAt' => $job['createdAt'] ?? Support::nowIso(),
            'updatedAt' => $job['updatedAt'] ?? Support::nowIso(),
            'runAfter' => isset($job['runAfter']) ? gmdate('Y-m-d\TH:i:s.000\Z', (int) $job['runAfter']) : Support::nowIso(),
        ];
    }

    /** @param array<string, mixed> $ctx */
    /**
     * Size, SHA-256, and first 64 bytes of a stored object. Local files are read in
     * place. Remote objects are downloaded to a scratch file for the duration of the call.
     *
     * @return array{bytes:int,checksum:string,prefix:string}
     */
    private function inspectObject(string $key): array
    {
        $local = $this->storage()->localPath($key);
        $scratch = null;
        if ($local === null || !is_file($local)) {
            $scratch = tempnam(sys_get_temp_dir(), 'fvinspect');
            if ($scratch === false) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            $this->storage()->getObjectToFile($key, $scratch);
            $local = $scratch;
        }
        try {
            return [
                'bytes' => (int) filesize($local),
                'checksum' => (string) hash_file('sha256', $local),
                'prefix' => (string) file_get_contents($local, false, null, 0, 64),
            ];
        } finally {
            if ($scratch !== null) {
                @unlink($scratch);
            }
        }
    }

    private function tenant(array $ctx): string
    {
        return Principal::fromContext($ctx)->tenantId;
    }

    private function s3(): S3Storage
    {
        $storage = $this->storage();
        if (!$storage instanceof S3Storage) {
            throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Direct upload needs S3 storage. Set storage.driver to s3 or FILES_S3_BUCKET.']);
        }

        return $storage;
    }
}
