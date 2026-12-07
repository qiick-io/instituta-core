<?php

declare(strict_types=1);

namespace App\Enums;

enum SyncStatusEnum: string
{
    case Idle = 'idle';
    case Queued = 'queued';
    case Syncing = 'syncing';
    case Restarting = 'restarting';
    case Ok = 'ok';
    case Failed = 'failed';

    public function isActive(): bool
    {
        return in_array($this, [self::Queued, self::Syncing, self::Restarting], true);
    }
}
