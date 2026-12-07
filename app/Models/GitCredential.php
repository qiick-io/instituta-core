<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\GitCredentialKindEnum;
use App\Traits\LogsApplicationActivityTrait;
use Carbon\CarbonInterface;
use Database\Factories\GitCredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Organisation-scoped Git remote credential. The secret is encrypted at rest and write-only.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $name
 * @property string $host
 * @property GitCredentialKindEnum $kind
 * @property string|null $username
 * @property string $secret
 * @property string $secret_hint
 * @property bool $is_read_only
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'name',
    'host',
    'kind',
    'username',
    'secret',
    'secret_hint',
    'is_read_only',
    'expires_at',
    'last_used_at',
    'created_by',
])]
#[Hidden(['secret'])]
class GitCredential extends Model
{
    /** @use HasFactory<GitCredentialFactory> */
    use HasFactory, HasUuids, LogsApplicationActivityTrait;

    protected $attributes = ['is_read_only' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => GitCredentialKindEnum::class,
            'secret' => 'encrypted',
            'is_read_only' => 'boolean',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organisation, $this>
     */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<Source, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(Source::class, 'git_credential_id');
    }

    public function isExpired(?CarbonInterface $moment = null): bool
    {
        return $this->expires_at->lte($moment ?? now());
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query, ?CarbonInterface $moment = null): Builder
    {
        return $query->where('expires_at', '>', $moment ?? now());
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->useLogName('git-credentials')
            ->logExcept(['secret']);
    }
}
