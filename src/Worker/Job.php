<?php

declare(strict_types=1);

namespace Filevora\Worker;

/** One unit of processing work. Built from a queue row or from an enqueue shape. */
final readonly class Job
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $id,
        public string $type,
        public string $fileId,
        public string $tenantId,
        public array $payload,
        public int $schemaVersion,
        public int $attempts = 0,
        public int $maxAttempts = 1,
    ) {
    }

    /**
     * Accepts a queue row ({id, attempts, maxAttempts, data:{...}}) or the
     * enqueue shape produced by FileService::job(). Both carry data.type.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $data = is_array($row['data'] ?? null) ? $row['data'] : $row;
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];

        return new self(
            id: (string) ($row['id'] ?? ''),
            type: (string) ($data['type'] ?? $row['type'] ?? ''),
            fileId: (string) ($data['fileId'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            payload: $payload,
            schemaVersion: (int) ($data['schemaVersion'] ?? 1),
            attempts: (int) ($row['attempts'] ?? 0),
            maxAttempts: (int) ($row['maxAttempts'] ?? 1),
        );
    }
}
