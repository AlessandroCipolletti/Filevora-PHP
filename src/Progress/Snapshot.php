<?php

declare(strict_types=1);

namespace Filevora\Progress;

/**
 * Rules shared by the progress snapshot, the SSE stream, the generator behind it, and the PHP
 * upload client: what the optional `description` block looks like, and when a stream is over.
 */
final class Snapshot
{
    /** The only error code the progress feed exposes for a failed description. */
    public const DESCRIPTION_ERROR_CODE = 'DESCRIPTION_FAILED';

    /** Processing states after which no description job will follow. */
    private const NO_DESCRIPTION_STATES = ['failed', 'quarantined', 'deleted'];

    /**
     * The `description` block of a progress snapshot, or null when no description was requested.
     * The status mirrors the stored description status. `pending` covers queued and running.
     *
     * @param array<string, mixed> $row asset row
     * @return array{status:string,terminal:bool,errorCode?:string}|null
     */
    public static function description(array $row): ?array
    {
        if (empty($row['describe_requested'])) {
            return null;
        }
        $stored = (string) ($row['description_status'] ?? '');
        $status = in_array($stored, ['done', 'failed'], true) ? $stored : 'pending';
        $block = ['status' => $status, 'terminal' => $status !== 'pending'];
        if ($status === 'failed') {
            $block['errorCode'] = self::DESCRIPTION_ERROR_CODE;
        }

        return $block;
    }

    /**
     * True when a snapshot is the last one a stream should deliver.
     *
     * Without a `description` block this is the old rule: processing is terminal. With one, the
     * stream continues until the description is terminal. The exception is an asset whose
     * processing ended in failed, quarantined, or deleted: no description job follows, so
     * waiting for one would keep the stream open forever.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function isFinal(array $snapshot): bool
    {
        if (empty($snapshot['terminal'])) {
            return false;
        }
        $description = $snapshot['description'] ?? null;
        if (!is_array($description) || !empty($description['terminal'])) {
            return true;
        }

        return in_array((string) ($snapshot['state'] ?? ''), self::NO_DESCRIPTION_STATES, true);
    }
}
