<?php

declare(strict_types=1);

namespace Filevora\Retention;

use Filevora\Server\FileService;
use Filevora\Support;

final class Cleanup
{
    public function __construct(private FileService $files)
    {
    }

    /** @return array<string, mixed> */
    public function run(string $tenantId, bool $dryRun): array
    {
        $policy = $this->files->config['retention'];
        $items = [];
        $eligible = 0;
        $bytes = 0;
        $deleted = 0;
        $now = time();
        $day = 86400;
        if ($policy['enabled']) {
            foreach ($this->files->store()->assetsForTenant($tenantId) as $row) {
                if (!empty($row['pinned'])) {
                    continue;
                }
                $reason = $this->reason($row, $policy, $now, $day);
                if ($reason === null) {
                    continue;
                }
                $eligible++;
                $bytes += (int) $row['bytes'];
                $items[] = ['fileId' => $row['id'], 'bytes' => (int) $row['bytes'], 'reason' => $reason];
                if ($dryRun) {
                    continue;
                }
                $immediate = $reason === 'grace-elapsed' || (int) $policy['gracePeriodDays'] === 0;
                if (!$immediate) {
                    $this->files->store()->updateAsset((string) $row['id'], [
                        'deleted_at' => $row['deleted_at'] ?: Support::nowIso(),
                        'grace_until' => gmdate('Y-m-d\TH:i:s.000\Z', $now + ((int) $policy['gracePeriodDays'] * $day)),
                        'updated_at' => Support::nowIso(),
                    ]);
                    continue;
                }
                $this->erase($row);
                $deleted++;
            }
        }
        $orphans = $dryRun ? [] : $this->orphans();
        $report = [
            'dryRun' => $dryRun,
            'filesEligible' => $eligible,
            'bytesEligible' => $bytes,
            'filesDeleted' => $deleted,
            'items' => $items,
            'orphans' => $orphans,
        ];
        if (!$dryRun && ($deleted > 0 || $orphans !== [])) {
            $log = $this->files->storageRoot() . '/.filevora/cleanup.log';
            $dir = dirname($log);
            if (!is_dir($dir)) {
                mkdir($dir, 0700, true);
            }
            file_put_contents($log, Support::nowIso() . ' ' . Support::json(['deleted' => $deleted, 'orphans' => count($orphans)]) . "\n", FILE_APPEND);
        }

        return $report;
    }

    /** @param array<string, mixed> $row @param array<string, mixed> $policy */
    private function reason(array $row, array $policy, int $now, int $day): ?string
    {
        if (!empty($row['deleted_at']) && !empty($row['grace_until'])) {
            $grace = strtotime((string) $row['grace_until']);
            if ($grace !== false && $grace <= $now) {
                return 'grace-elapsed';
            }
            if ($grace !== false && $grace > $now) {
                return null;
            }
        }
        if ($policy['maxAgeDays'] !== null) {
            $created = strtotime((string) ($row['created_at'] ?? '')) ?: $now;
            if ($created + ((int) $policy['maxAgeDays'] * $day) <= $now) {
                return 'max-age';
            }
        }
        if ($policy['unusedAfterDays'] !== null) {
            $stamp = strtotime((string) ($row['last_accessed_at'] ?: ($row['last_touch_at'] ?: $row['created_at']))) ?: $now;
            if ($stamp + ((int) $policy['unusedAfterDays'] * $day) <= $now) {
                return 'unused';
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row */
    private function erase(array $row): void
    {
        if (!empty($row['original_object_key'])) {
            $this->files->storage()->deleteObject((string) $row['original_object_key']);
        }
        foreach ($this->files->store()->variants((string) $row['id']) as $variant) {
            if (!empty($variant['storage_key'])) {
                $this->files->storage()->deleteObject((string) $variant['storage_key']);
            }
        }
        $this->files->store()->markVariantsDeleted((string) $row['id']);
        $this->files->store()->updateAsset((string) $row['id'], [
            'original_object_key' => null,
            'processing_state' => 'deleted',
            'updated_at' => Support::nowIso(),
        ]);
        if ($this->files->config['metadata']['mode'] === 'stored') {
            $this->files->store()->deleteEmbedding((string) $row['id']);
        }
    }

    /** @return list<array{path:string,reason:string}> */
    private function orphans(): array
    {
        return [];
    }
}
