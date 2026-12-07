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

    public const array AWAITING_WORKER = [self::Queued, self::Restarting];

    public function isActive(): bool
    {
        return $this === self::Syncing || $this->isAwaitingWorker();
    }

    public function isAwaitingWorker(): bool
    {
        return in_array($this, self::AWAITING_WORKER, true);
    }
}
