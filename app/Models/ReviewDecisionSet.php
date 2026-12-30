<?php

declare(strict_types=1);

namespace App\Models;

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Decisions an agent prepared for the person who created its key (#784), or that person selected in
 * the browser (#841). It decides nothing: only
 * that person can confirm it, once, before it expires. It cannot be edited.
 *
 * @property string $id
 * @property string $organisation_id
 * @property ScopeTypeEnum $scope_type
 * @property string $scope_id
 * @property string|null $api_key_id
 * @property int $user_id
 * @property bool $is_prepared_in_browser Selected by the person under Review, so there is no key.
 * @property ReviewDecisionPurposeEnum $purpose
 * @property ReviewDecisionSetStateEnum $state
 * @property int|null $preparation_position The last checked gap position.
 * @property list<array{proposal_id: null, gap_id: string, reason: string, message: string}>|null $preparation_refusals
 * @property int $entries_count
 * @property string|null $idempotency_key
 * @property string|null $idempotency_fingerprint
 * @property Carbon $expires_at
 * @property Carbon|null $confirmed_at
 * @property array<string, array{is_removing_check: bool, note: string|null}|null>|null $confirmation Selected entry IDs and their optional lesson answers.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Hidden(['confirmation', 'preparation_refusals'])]
final class ReviewDecisionSet extends Model
{
    use HasUuids, MassPrunable;

    public const int LIFETIME_MINUTES = 30;

    private const int REFERENCE_LENGTH = 4;

    private const int RETENTION_DAYS = 30;

    private const int PROCESSING_INACTIVITY_HOURS = 24;

    /** @var array<string, mixed> */
    protected $attributes = ['purpose' => ReviewDecisionPurposeEnum::Review->value, 'is_prepared_in_browser' => false];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scope_type' => ScopeTypeEnum::class,
            'purpose' => ReviewDecisionPurposeEnum::class,
            'state' => ReviewDecisionSetStateEnum::class,
            'is_prepared_in_browser' => 'boolean',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'confirmation' => 'encrypted:array',
            'preparation_refusals' => 'array',
        ];
    }

    /** @return HasMany<ReviewDecisionEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ReviewDecisionEntry::class)->orderBy('position');
    }

    /** @return BelongsTo<ApiKey, $this> */
    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function currentState(): ReviewDecisionSetStateEnum
    {
        return in_array($this->state, [ReviewDecisionSetStateEnum::Waiting, ReviewDecisionSetStateEnum::Preparing], true) && $this->expires_at->isPast()
            ? ReviewDecisionSetStateEnum::Expired
            : $this->state;
    }

    /** Helps a person tell two lists apart. It proves nothing, and the server never accepts it. */
    public function reference(): string
    {
        return strtoupper(substr($this->id, -self::REFERENCE_LENGTH));
    }

    public function isWaiting(): bool
    {
        return $this->currentState() === ReviewDecisionSetStateEnum::Waiting;
    }

    public function isApplying(): bool
    {
        return in_array($this->state, [ReviewDecisionSetStateEnum::Queued, ReviewDecisionSetStateEnum::Processing], true);
    }

    /** A link can expire while its confirmed work is still progressing. */
    public function hasStalled(): bool
    {
        return $this->isApplying()
            && ($this->updated_at ?? $this->confirmed_at)?->lte(now()->subHours(self::PROCESSING_INACTIVITY_HOURS)) === true;
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return self::query()->whereNotIn('state', [ReviewDecisionSetStateEnum::Queued, ReviewDecisionSetStateEnum::Processing])
            ->where('expires_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
