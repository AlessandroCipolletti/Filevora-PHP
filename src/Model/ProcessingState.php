<?php

declare(strict_types=1);

namespace Filevora\Model;

enum ProcessingState: string
{
    case None = 'none';
    case Queued = 'queued';
    case Processing = 'processing';
    case Ready = 'ready';
    case PartiallyReady = 'partially_ready';
    case Failed = 'failed';
    case Quarantined = 'quarantined';
    case Deleted = 'deleted';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::None, self::Ready, self::PartiallyReady, self::Failed, self::Quarantined, self::Deleted => true,
            self::Queued, self::Processing => false,
        };
    }
}
