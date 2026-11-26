<?php

declare(strict_types=1);

namespace Filevora\Model;

enum JobState: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isFinished(): bool
    {
        return $this === self::Succeeded || $this === self::Failed || $this === self::Cancelled;
    }
}
