# Retention

Off by default. Turning it on without `maxAgeDays` or `unusedAfterDays` throws `RETENTION_POLICY_UNSAFE` at `createFiles` time.

```php
$files = createFiles([
    'retention' => [
        'enabled' => true,
        'maxAgeDays' => 30,
        'unusedAfterDays' => 14,
        'gracePeriodDays' => 7,
    ],
]);
$report = $files->retentionSweep(['dryRun' => true], $ctx);
```

CLI: `php bin/filevora cleanup --dry-run --tenant acme --json`. The tenant flag defaults to the string `tenant` when omitted. Do not run a non-dry cleanup unless the user asked to delete files.

HTTP: `POST /retention/cleanup` with `{ "dryRun": true }`. The tenant is the principal's tenant, not a body field.

Pinned assets are skipped. A matching asset is stamped with `deleted_at` and `grace_until` and is not erased yet. The next sweep erases it after `grace_until` (`reason: grace-elapsed`). `gracePeriodDays: 0` erases on the first sweep.

`max-age` uses `created_at`. `unused` uses `last_accessed_at`, then `last_touch_at`, then `created_at`. `touch($fileId, $ctx)` writes `last_touch_at`. Opening a delivery URL writes `last_accessed_at`.

The report is `dryRun`, `filesEligible`, `bytesEligible`, `filesDeleted`, `items` (`fileId`, `bytes`, `reason`), and `orphans`. `orphans` is always `[]`. Unreferenced objects are not deleted. A real deletion appends one line to `{storageRoot}/.filevora/cleanup.log`.

`dryRun: true` does not write `deleted_at` and does not erase bytes.
