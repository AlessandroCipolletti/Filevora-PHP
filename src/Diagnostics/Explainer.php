<?php

declare(strict_types=1);

namespace Filevora\Diagnostics;

/**
 * Optional AI explainer for errors. Port of TypeScript diagnostics/explain.ts.
 *
 * The explainer receives the redacted error body only. It can add a `suggestion`.
 * It cannot change the stable error code, and a failing explainer leaves the error unchanged.
 */
interface Explainer
{
    /**
     * @param array<string, mixed> $report Redacted error body (code, message, category, retryable, requestId, ...).
     * @return array{suggestion?: string}|null
     */
    public function explain(array $report): ?array;
}
