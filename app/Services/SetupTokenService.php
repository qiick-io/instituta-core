<?php

declare(strict_types=1);

namespace App\Services;

use App\Data\ProvisionedFirstOwnerData;
use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Serializes first-run link issuance and ownership claims in a private settings row.
 * The claim, its permanent closure marker and owner provisioning commit together.
 */
class SetupTokenService
{
    public const string SETTING_KEY = 'first_owner';

    private const array STATE_SETTING = [
        'scope' => SettingsRepositoryService::SCOPE_INSTANCE,
        'scope_id' => SettingsRepositoryService::SCOPE_ID_INSTANCE,
        'group' => 'setup',
        'key' => self::SETTING_KEY,
    ];

    public function isClosed(): bool
    {
        return $this->isStateClosed($this->state()->first()?->value) || $this->hasUsers();
    }

    /** Replaces any pending link, storing only its digest and expiration. */
    public function issue(): ?string
    {
        return $this->withLockedState(function (Setting $setting): ?string {
            if ($this->isStateClosed($setting->value) || $this->hasUsers()) {
                return null;
            }

            $token = Str::random(48);
            $setting->update(['value' => [
                'hash' => hash('sha256', $token),
                'expires_at' => now()->addHour()->getTimestamp(),
            ]]);

            return $token;
        });
    }

    /** The setup form and empty submissions use the same installation name. */
    public function defaultOrganisationName(): string
    {
        $instanceName = str(config()->string('app.name'))->trim()->substr(0, 255)->toString();

        return $instanceName !== '' ? $instanceName : 'Instituta';
    }

    public function isValid(mixed $token): bool
    {
        $state = $this->state()->first()?->value;

        return ! $this->isStateClosed($state) && $this->matches($state, $token) && ! $this->hasUsers();
    }

    /**
     * Rechecks the link under the write lock immediately before provisioning.
     *
     * @param  Closure(): ?ProvisionedFirstOwnerData  $provision
     */
    public function claim(Closure $provision, #[\SensitiveParameter] string $token): ?ProvisionedFirstOwnerData
    {
        return $this->complete($provision, $token);
    }

    /**
     * The compatibility path is available only through the explicitly opted-in installer.
     *
     * @param  Closure(): ?ProvisionedFirstOwnerData  $provision
     */
    public function claimFromInstaller(Closure $provision): ?ProvisionedFirstOwnerData
    {
        return $this->complete($provision, token: null);
    }

    /** @param  Closure(): ?ProvisionedFirstOwnerData  $provision */
    private function complete(Closure $provision, #[\SensitiveParameter] ?string $token): ?ProvisionedFirstOwnerData
    {
        return $this->withLockedState(function (Setting $setting) use ($provision, $token): ?ProvisionedFirstOwnerData {
            if ($this->isStateClosed($setting->value) || $this->hasUsers() || ($token !== null && ! $this->matches($setting->value, $token))) {
                return null;
            }

            $owner = $provision();

            if ($owner !== null) {
                $setting->update(['value' => ['is_closed' => true]]);
            }

            return $owner;
        });
    }

    private function isStateClosed(mixed $state): bool
    {
        // The new code can start serving requests before the upgrade runs the data migration.
        return $state === true || (is_array($state) && ($state['is_closed'] ?? null) === true);
    }

    private function matches(mixed $state, #[\SensitiveParameter] mixed $token): bool
    {
        return is_string($token) && strlen($token) === 48
            && is_array($state) && is_string($state['hash'] ?? null)
            && is_int($state['expires_at'] ?? null) && $state['expires_at'] > now()->getTimestamp()
            && hash_equals($state['hash'], hash('sha256', $token));
    }

    private function hasUsers(): bool
    {
        // Soft-deleted accounts also close setup.
        return User::withTrashed()->useWritePdo()->exists();
    }

    /** @return Builder<Setting> */
    private function state(): Builder
    {
        return Setting::query()->useWritePdo()->where(self::STATE_SETTING);
    }

    /**
     * The upsert is the first statement so SQLite gets a write lock before reading any state.
     * MySQL and PostgreSQL lock the same unique row until the transaction commits.
     *
     * @template TResult
     *
     * @param  Closure(Setting): TResult  $operation
     * @return TResult
     */
    private function withLockedState(Closure $operation): mixed
    {
        return DB::transaction(function () use ($operation): mixed {
            $timestamp = now();
            Setting::query()->toBase()->upsert(
                [[...self::STATE_SETTING, 'created_at' => $timestamp, 'updated_at' => $timestamp]],
                array_keys(self::STATE_SETTING),
                ['key'],
            );

            return $operation($this->state()->lockForUpdate()->firstOrFail());
        }, attempts: 3);
    }
}
