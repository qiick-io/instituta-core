<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A browser or installed web app that receives notifications for its owner. It carries no
 * permission: a notification only opens a page.
 *
 * @property string $id
 * @property int $user_id
 * @property string $endpoint
 * @property string $p256dh
 * @property string $auth
 * @property string $endpoint_hash
 * @property string $label
 * @property Carbon|null $last_success_at
 * @property Carbon|null $created_at
 */
final class WebPushSubscription extends Model
{
    use HasUuids;

    public const int MAX_LABEL_LENGTH = 64;

    /** @var list<string> */
    protected $hidden = ['endpoint', 'p256dh', 'auth', 'endpoint_hash'];

    /** @var array<string, mixed> */
    protected $attributes = ['last_success_at' => null];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'endpoint' => 'encrypted',
            'p256dh' => 'encrypted',
            'auth' => 'encrypted',
            'last_success_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
