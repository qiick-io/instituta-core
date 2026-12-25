<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\WebPushSubscription;
use App\Services\ActivityEventLoggerService;
use App\Services\WebPush\VapidKeyService;
use Illuminate\Support\Facades\DB;

/** Replaces the VAPID key pair and ends every phone registration, because push services accept a phone's messages only from its own pair. */
final readonly class RotateVapidKeysAction
{
    public function __construct(private VapidKeyService $keys, private ActivityEventLoggerService $audit) {}

    public function execute(): int
    {
        return DB::transaction(function (): int {
            $this->keys->replace();
            $ended = WebPushSubscription::query()->delete();
            $this->audit->log('security', 'web_push.keys_rotated', 'Push notification keys replaced', properties: ['count' => $ended]);

            return $ended;
        });
    }
}
