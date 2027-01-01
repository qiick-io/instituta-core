<?php

declare(strict_types=1);

namespace App\Models;

use App\Actions\EndWebPushSubscriptionsAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviteeAction;
use App\Actions\RevokePendingOrganisationInvitationsForInviterAction;
use App\Concerns\UsernameValidationRules;
use App\Enums\WebPushEndReasonEnum;
use App\Services\Authorization\PermissionsTeamContextService;
use App\Traits\LogsApplicationActivityTrait;
use App\Traits\NormalisesUserEmailTrait;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Qiick\Access\Resources\GuardsResourceRoleWritesTrait;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Authenticated application user (Fortify + passkeys + 2FA) with direct roles and user groups.
 *
 * Display name is composed from first_name / last_name like externa-core and excubia-app.
 * public_id is the fleet UUID v7 exposed outside the database; the primary key stays bigint.
 *
 * @property int $id
 * @property string $public_id
 * @property string $first_name
 * @property string|null $last_name
 * @property-read string $name
 * @property string|null $username
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property bool $is_email_verification_required_for_recovery
 * @property Carbon|null $email_set_at
 * @property Carbon|null $username_set_at
 * @property Carbon|null $erasure_pending_at Set while a deleted account still has activity to erase
 * @property string|null $password
 * @property string $locale
 * @property string $timezone
 * @property bool $notification_sound_enabled
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property string|null $last_login_ip
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $browser_session_version
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 */
#[Fillable([
    'first_name',
    'last_name',
    'username',
    'email',
    'password',
    'locale',
    'timezone',
    'notification_sound_enabled',
    'is_active',
    'last_login_at',
    'last_login_ip',
])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'browser_session_version', 'email_set_at', 'username_set_at', 'is_email_verification_required_for_recovery'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use GuardsResourceRoleWritesTrait, HasFactory, HasUuids, LogsApplicationActivityTrait, NormalisesUserEmailTrait, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable, UsernameValidationRules;

    /**
     * The full name travels with the user to the pages (avatar, menus).
     *
     * @var list<string>
     */
    protected $appends = ['name'];

    /**
     * Rules of a first or last name. Control characters and text-direction overrides are refused,
     * because a name with them can read as another one.
     */
    public const array NAME_RULES = ['string', 'max:255', 'not_regex:/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'];

    /**
     * Records when the email and username became this account's, and asks to verify a changed email.
     * Pending invitations this user issued die with the account (R3 / R4).
     */
    protected static function booted(): void
    {
        // Saved with the value itself: somebody else may have used the same email or username before.
        static::saving(function (User $user): void {
            foreach (['email', 'username'] as $field) {
                if (! $user->exists || $user->isDirty($field)) {
                    $user->setAttribute("{$field}_set_at", $user->getAttribute($field) === null ? null : now());
                }
            }
        });

        // Every write path: the new address is unproven until its owner opens the link sent there.
        static::updating(function (User $user): void {
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
                $user->is_email_verification_required_for_recovery = true;
            }
        });

        static::updated(function (User $user): void {
            if ($user->wasChanged('email')) {
                // The change is saved: a mail server that is down must not turn it into an error.
                $user->getConnection()->afterCommit(fn () => rescue(fn () => $user->sendEmailVerificationNotification()));
            }

            if ($user->wasChanged(['first_name', 'last_name'])) {
                $user->principals()->where('type', Principal::HUMAN_TYPE)->get()
                    ->each(static fn (Principal $principal): bool => $principal->update(['name' => $user->name]));
            }

            if ($user->wasChanged('is_active') && $user->is_active === false) {
                app(RevokePendingOrganisationInvitationsForInviterAction::class)->execute($user);
                app(RevokePendingOrganisationInvitationsForInviteeAction::class)->execute((string) $user->email);
                app(EndWebPushSubscriptionsAction::class)->execute($user, WebPushEndReasonEnum::Deactivated);
            }
        });
    }

    /**
     * Column defaults a freshly created user does not read back from the
     * database (same values as the users migration): strict models throw on a
     * missing attribute.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'browser_session_version' => null,
        'last_name' => null,
        'username' => null,
        'locale' => 'en',
        'timezone' => 'UTC',
        'notification_sound_enabled' => false,
        'last_login_at' => null,
        'last_login_ip' => null,
        'email_verified_at' => null,
        'is_email_verification_required_for_recovery' => false,
        'email_set_at' => null,
        'username_set_at' => null,
        'two_factor_secret' => null,
        'two_factor_recovery_codes' => null,
        'two_factor_confirmed_at' => null,
        'deleted_at' => null,
    ];

    /**
     * Only `public_id` is a generated UUID; the primary key stays an auto-increment id.
     *
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    /**
     * Route and Wayfinder bindings use the public UUID, never the bigint id.
     */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'notification_sound_enabled' => 'boolean',
            'email_verified_at' => 'datetime',
            'is_email_verification_required_for_recovery' => 'boolean',
            'email_set_at' => 'datetime',
            'username_set_at' => 'datetime',
            'erasure_pending_at' => 'datetime',
            'password' => 'hashed',
            // two_factor_* are encrypted by Fortify before persist (not an Eloquent cast; casting would double-encrypt).
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    /**
     * Store the canonical username: trimmed, lowercase, and null when blank.
     *
     * @return Attribute<string|null, mixed>
     */
    protected function username(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?string => self::normalizeUsername($value));
    }

    /**
     * The attributes qiick/laravel-access reads for context-specific password words, for an
     * account being created or edited (PasswordPolicyService::forAccount()). The new values
     * count, not the signed-in admin's. Takes raw input, since form requests build it before
     * validation: a value that is not a string adds no word.
     *
     * @return array{email: ?string, name: string, username: ?string}
     */
    public static function passwordOwner(mixed $firstName, mixed $lastName, mixed $email, mixed $username = null): array
    {
        return [
            'email' => is_string($email) ? $email : null,
            'name' => implode(' ', array_filter([$firstName, $lastName], is_string(...))),
            'username' => is_string($username) ? $username : null,
        ];
    }

    /**
     * Full display name composed from first and last name.
     */
    public function getNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    /**
     * Activity log options: all dirty attributes except secrets (excubia-app / externa-core).
     */
    public function getActivitylogOptions(): LogOptions
    {
        return $this->applicationActivityLogOptions()
            ->logExcept(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'browser_session_version', 'email_set_at', 'username_set_at', 'is_email_verification_required_for_recovery']);
    }

    /**
     * The users an actor may list or read in Access → Users and the command palette (#434):
     * every user for the instance super-admin, otherwise the members of the current organisation.
     * A member has a principal there, a role assigned in that team, or a seat in one of its
     * groups; inactive members count, as the Users list shows them.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $actor): void
    {
        $organisationId = app(PermissionsTeamContextService::class)->listedOrganisationIdFor($actor);

        if ($organisationId === null) {
            return;
        }

        if ($organisationId === '') {
            // No current organisation: nobody, without comparing a UUID column to ''.
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $members) => $members
            ->whereHas('principals', fn (Builder $principals) => $principals->where('organisation_id', $organisationId))
            ->orWhereExists(fn (QueryBuilder $teamRoles) => $this->teamRoleRows($teamRoles)->where('organisation_id', $organisationId))
            ->orWhereHas('groups', fn (Builder $groups) => $groups->where('organisation_id', $organisationId)));
    }

    /** Whether the actor may list or read this user (the same rule as visibleTo()). */
    public function isVisibleTo(User $actor): bool
    {
        return self::query()->whereKey($this->getKey())->visibleTo($actor)->exists();
    }

    /**
     * Whether the account reaches beyond one organisation: a principal, team role or group seat in
     * another organisation, or the instance group. Such a shared account's login, profile and
     * existence are instance-level: only the instance super-admin changes, resets or deletes it
     * (#434); an organisation admin manages only its roles and seats in their organisation.
     */
    public function belongsBeyond(string $organisationId): bool
    {
        return $this->principals()->where('organisation_id', '!=', $organisationId)->exists()
            // The instance group has no organisation, so it counts as beyond too.
            || $this->groups()->where(static fn (Builder $groups) => $groups
                ->whereNull('organisation_id')
                ->orWhere('organisation_id', '!=', $organisationId))->exists()
            || DB::table(config('permission.table_names.model_has_roles'))
                ->where('model_type', $this->getMorphClass())
                ->where('model_id', $this->getKey())
                ->where('organisation_id', '!=', $organisationId)
                ->exists();
    }

    /** The `model_has_roles` rows of the outer query's user. */
    private function teamRoleRows(QueryBuilder $query): QueryBuilder
    {
        return $query
            ->selectRaw('1')
            ->from(config('permission.table_names.model_has_roles'))
            ->whereColumn('model_id', $this->qualifyColumn('id'))
            ->where('model_type', $this->getMorphClass());
    }

    /**
     * @return HasMany<Principal, $this>
     */
    public function principals(): HasMany
    {
        return $this->hasMany(Principal::class);
    }

    /**
     * Groups the user belongs to; their roles add to the user's direct roles.
     *
     * @return BelongsToMany<UserGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return UserGroup::groupsFor($this);
    }

    /** A changed address needs its own verification before it can recover the account. */
    public function canRecoverPassword(): bool
    {
        return ! $this->is_email_verification_required_for_recovery || $this->hasVerifiedEmail();
    }

    /** A verification request may have loaded this account before its email changed. */
    public function markEmailAsVerified(): bool
    {
        return $this->getConnection()->transaction(function (): bool {
            $current = $this->newQuery()->whereKey($this->id)->lockForUpdate()->first();
            if ($current === null || $current->email !== $this->email || $current->hasVerifiedEmail()) {
                return false;
            }

            return parent::markEmailAsVerified();
        });
    }

    /**
     * Sends the mail after the response, so a slow mail server does not tell a known address from an
     * unknown one. The token never reaches the queue.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        defer(fn () => parent::sendPasswordResetNotification($token));
    }
}
