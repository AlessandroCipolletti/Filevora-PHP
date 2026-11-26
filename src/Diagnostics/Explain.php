<?php

declare(strict_types=1);

namespace Filevora\Diagnostics;

use Filevora\Errors\FileSdkError;
use Filevora\Support;

final class Explain
{
    /**
     * Returns the redacted error body with the original `code`. Adds `suggestion` when the
     * explainer returns a non-empty string.
     *
     * @return array<string, mixed>
     */
    public static function error(FileSdkError $error, ?Explainer $explainer = null): array
    {
        /** @var array<string, mixed> $report */
        $report = Support::redactValue($error->jsonSerialize());
        $suggestion = null;
        if ($explainer !== null) {
            try {
                $extra = $explainer->explain($report);
                $candidate = $extra['suggestion'] ?? null;
                $suggestion = is_string($candidate) && $candidate !== '' ? $candidate : null;
            } catch (\Throwable) {
                $suggestion = null;
            }
        }

        return array_merge($report, ['code' => $error->code], $suggestion !== null ? ['suggestion' => $suggestion] : []);
    }
}
