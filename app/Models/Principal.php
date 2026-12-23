<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\RevokePendingOrganisationInvitationsForInviteeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviterAction;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Traits\LogsApplicationActivityTrait;
use Database\Factories\PrincipalFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Person, agent or service with an organisation or instance boundary.
 *
 * @property string $id
 * @property string|null $organisation_id
 * @property PrincipalTypeEnum $type
 * @property int|null $user_id
 * @property string|null $owner_principal_id
 * @property string $name
 * @property Carbon|null $expires_at
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'organisation_id',
    'type',
    'user_id',
    'owner_principal_id',
    'name',
    'expires_at',
    'deactivated_at',
])]
class Principal extends Model
{
    /** @use HasFactory<PrincipalFactory> */
    use HasFactory, HasUuids, LogsApplicationActivityTrait;

    public const string HUMAN_TYPE = 'user';

    private const int NAME_MAX_LENGTH = 255;

    /**
     * When a person loses membership, revoke invitations they issued in that organisation.
     */
    protected static function booted(): void
    {
        static::updated(function (Principal $principal): void {
            if (
                $principal->wasChanged('deactivated_at')
                && $principal->deactivated_at !== null
                && $principal->user_id !== null
            ) {
                $inviter = User::query()->find($principal->user_id);

                if ($inviter instanceof User) {
                    app(RevokePendingOrganisationInvitationsForInviterAction::class)
                        ->execute($inviter, $principal->organisation_id);
                    app(RevokePendingOrganisationInvitationsForInviteeAction::class)
                        ->execute((string) $inviter->email, $principal->organisation_id);
                }
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()->useLogName('keys');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    /**
     * A person's first and last name can each fill their own column, so together they can be longer
     * than this one.
     *
     * @return Attribute<string, string>
     */
    protected function name(): Attribute
    {
        return Attribute::make(set: static fn (string $name): string => mb_substr($name, 0, self::NAME_MAX_LENGTH));
    }

    /** @return Attribute<PrincipalTypeEnum, PrincipalTypeEnum|string> */
    protected function type(): Attribute
    {
        // The access directory stores "user" while the public brain contract reports "person".
        return Attribute::make(
            get: static fn (string $type): PrincipalTypeEnum => $type === self::HUMAN_TYPE ? PrincipalTypeEnum::Person : PrincipalTypeEnum::from($type),
            set: static fn (PrincipalTypeEnum|string $type): string => match ($type) {
                PrincipalTypeEnum::Person, PrincipalTypeEnum::Person->value => self::HUMAN_TYPE,
                default => $type instanceof PrincipalTypeEnum ? $type->value : $type,
            },
        );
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Principal, $this>
     */
    public function ownerPrincipal(): BelongsTo
    {
        return $this->belongsTo(self::class, 'owner_principal_id');
    }

    /**
     * @return HasMany<Principal, $this>
     */
    public function ownedPrincipals(): HasMany
    {
        return $this->hasMany(self::class, 'owner_principal_id');
    }

    /**
     * @return HasMany<ApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'owner_principal_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('deactivated_at')
            ->where(function (Builder $builder): void {
                $builder->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            });
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDeactivated(Builder $query): Builder
    {
        return $query->whereNotNull('deactivated_at');
    }
}
