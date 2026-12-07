<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\VaultVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Organisation vault pin (`instituta@vN`) with per-source commits.
 *
 * @property string $id
 * @property string $organisation_id
 * @property string $label
 * @property int|null $sequence
 * @property Carbon|null $pruned_at
 * @property array<string, string> $source_commits
 * @property string|null $sync_source_id
 * @property string|null $sync_run_id
 * @property string|null $signature
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['organisation_id', 'label', 'sequence', 'source_commits', 'signature', 'sync_source_id'])]
class VaultVersion extends Model
{
    /** @use HasFactory<VaultVersionFactory> */
    use HasFactory, HasUuids;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_commits' => 'array',
            'sequence' => 'integer',
            'pruned_at' => 'datetime',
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
     * @return HasMany<ContextFreeze, $this>
     */
    public function contextFreezes(): HasMany
    {
        return $this->hasMany(ContextFreeze::class);
    }

    /**
     * @return HasMany<AgentSession, $this>
     */
    public function agentSessions(): HasMany
    {
        return $this->hasMany(AgentSession::class);
    }
}
