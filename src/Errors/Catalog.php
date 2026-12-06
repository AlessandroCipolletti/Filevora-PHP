<?php

declare(strict_types=1);

namespace Filevora\Errors;

/** Stable error codes and HTTP statuses for FileSdkError. */
final class Catalog
{
    /** @var array<string, array{0:int,1:string,2:bool,3:string}> */
    public const CODES = [
        'UNAUTHORIZED' => [401, 'auth', false, 'Authentication is required.'],
        'FORBIDDEN' => [403, 'auth', false, 'The principal is not allowed to perform this operation.'],
        'NOT_FOUND' => [404, 'internal', false, 'The file or session was not found in this tenant.'],
        'QUOTA_EXCEEDED' => [429, 'quota', false, 'The tenant storage quota would be exceeded.'],
        'FILE_TOO_LARGE' => [413, 'upload', false, 'The file is larger than the configured maximum.'],
        'UNSUPPORTED_MIME' => [415, 'upload', false, 'The file type is not allowed.'],
        'MIME_MISMATCH' => [415, 'upload', false, 'The declared file type does not match the sniffed bytes.'],
        'UPLOAD_SESSION_EXPIRED' => [410, 'upload', false, 'The upload session has expired.'],
        'UPLOAD_PART_MISSING' => [409, 'upload', true, 'One or more upload parts are missing.'],
        'UPLOAD_SIZE_MISMATCH' => [422, 'upload', false, 'The stored object size does not match the authorized size.'],
        'CHECKSUM_MISMATCH' => [422, 'upload', false, 'The stored checksum does not match the expected checksum.'],
        'STORAGE_UNAVAILABLE' => [503, 'storage', true, 'Object storage is unavailable.'],
        'WORKER_NOT_RUNNING' => [503, 'processing', true, 'The processing worker is not running.'],
        'WORKER_UNSUPPORTED_RUNTIME' => [501, 'processing', false, 'This runtime cannot host a persistent Filevora worker.'],
        'FFMPEG_NOT_FOUND' => [501, 'processing', false, 'Video processing requires an FFmpeg executable.'],
        'FFMPEG_FAILED' => [422, 'processing', false, 'FFmpeg failed while processing media.'],
        'PROCESSING_TIMEOUT' => [504, 'processing', true, 'Processing exceeded the job timeout.'],
        'PDF_ENCRYPTED' => [422, 'processing', false, 'The PDF is encrypted and cannot be read.'],
        'OCR_NOT_CONFIGURED' => [422, 'processing', false, 'The PDF has no extractable text and OCR is not configured.'],
        'SCHEMA_VALIDATION_FAILED' => [422, 'processing', false, 'The tabular file failed schema validation.'],
        'RETENTION_POLICY_UNSAFE' => [400, 'config', false, 'The retention policy could delete data without an explicit safe rule.'],
        'FEATURE_REQUIRES_STORED_MODE' => [400, 'config', false, 'This API needs the host database. Set FILEVORA_DATABASE_URL.'],
        'ASSET_NOT_FOUND' => [404, 'storage', false, 'The id is missing from filevora_assets for this tenant. Redis is not an asset registry.'],
        'FEATURE_NOT_AVAILABLE' => [501, 'config', false, 'That Filevora feature is not available in this build. Use your own database, Redis, and S3.'],
        'INVALID_CONFIG' => [500, 'config', false, 'The Filevora configuration is invalid.'],
        'UNSAFE_PRODUCTION_CONFIG' => [500, 'config', false, 'Production SQLite metadata requires singleHostAcknowledged. Object storage is S3.'],
        'INVALID_STORAGE_KEY' => [400, 'storage', false, 'The object key is not allowed.'],
        'MALWARE_DETECTED' => [422, 'upload', false, 'The file was rejected by the malware scanner.'],
        'MALWARE_SCAN_FAILED' => [503, 'upload', true, 'The malware scan did not finish.'],
        'TRANSFORM_REJECTED' => [400, 'processing', false, 'The asset transform was rejected.'],
        'INVALID_RECIPE' => [400, 'processing', false, 'The processing recipe is not allowed.'],
        'PROCESSOR_UNAVAILABLE' => [501, 'processing', false, 'The processor dependency is not installed.'],
        'JOB_VERSION_UNSUPPORTED' => [409, 'processing', false, 'The worker cannot run this job schema version.'],
        'IDEMPOTENCY_CONFLICT' => [409, 'upload', false, 'The idempotency key was already used for a different request.'],
        'CANCELLED' => [409, 'processing', false, 'The job was cancelled.'],
        'REMOTE_URL_SCHEME' => [400, 'upload', false, 'The remote URL must be http or https.'],
        'REMOTE_URL_CREDENTIALS' => [400, 'upload', false, 'The remote URL must not include credentials.'],
        'REMOTE_URL_PORT' => [400, 'upload', false, 'The remote URL port is not allowed.'],
        'REMOTE_URL_HOST' => [400, 'upload', false, 'The remote host is not allowed.'],
        'REMOTE_URL_BLOCKED' => [400, 'upload', false, 'The remote address is blocked.'],
        'REMOTE_URL_REDIRECT' => [400, 'upload', false, 'The remote redirect was rejected.'],
        'REMOTE_URL_TIMEOUT' => [504, 'upload', true, 'The remote download timed out.'],
        'WEBHOOK_REJECTED' => [400, 'config', false, 'The webhook URL was rejected.'],
        'DELIVERY_MALFORMED' => [403, 'auth', false, 'The delivery token is malformed.'],
        'DELIVERY_BAD_SIGNATURE' => [403, 'auth', false, 'The delivery signature is invalid.'],
        'DELIVERY_EXPIRED' => [403, 'auth', false, 'The delivery URL has expired.'],
        'DELIVERY_REVOKED' => [403, 'auth', false, 'The delivery URL was revoked.'],
        'DELIVERY_IP_DENIED' => [403, 'auth', false, 'The delivery URL is bound to a different IP.'],
        'DELIVERY_PRIVATE' => [403, 'auth', false, 'This asset is private.'],
        'DESCRIPTION_NOT_CONFIGURED' => [422, 'config', false, 'A description cannot be created without a Gemini API key. Set FILEVORA_GEMINI_API_KEY.'],
        'DESCRIPTION_REQUIRES_DATABASE' => [422, 'config', false, 'Descriptions are stored in the host database. Set FILEVORA_DATABASE_URL.'],
        'DESCRIPTION_FAILED' => [500, 'processing', false, 'The description could not be created. The asset itself is not affected. Read description.error on the asset, then call POST /files/:fileId/describe to retry.'],
        'LIST_QUERY_INVALID' => [400, 'config', false, 'A list filter is invalid. The error names the parameter and the values it accepts.'],
        'SEMANTIC_SEARCH_QUERY_INVALID' => [400, 'config', false, 'A search field is invalid. The error names the field and the constraint it breaks.'],
        'EMBEDDING_UNAVAILABLE' => [503, 'processing', true, 'The Gemini embedding call failed. Retry 429, 5xx, and timeouts with backoff; a 400 to 403 is a key, billing, or permission problem and is not retryable.'],
        'DELIVERY_NOT_FOUND' => [403, 'auth', false, 'The delivery target was not found.'],
    ];

    /** @return array{httpStatus:int,category:string,retryable:bool,message:string} */
    public static function get(string $code): array
    {
        $row = self::CODES[$code] ?? [500, 'internal', false, 'The request failed.'];

        return [
            'httpStatus' => $row[0],
            'category' => $row[1],
            'retryable' => $row[2],
            'message' => $row[3],
        ];
    }
}
