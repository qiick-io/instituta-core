<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Brain\Data\PerimeterData;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ContractErrorCodeEnum;
use App\Exceptions\ContractException;
use App\Exceptions\ContractRateLimitedException;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\CredentialLockService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** The live state every MCP management tool checks: the key, the person behind it and write limits. */
final readonly class McpActingCredentialService
{
    private const int RATE_LIMIT_DECAY_SECONDS = 60;

    private const int RATE_LIMIT_LOCK_SECONDS = 5;

    private const int RATE_LIMIT_LOCK_WAIT_SECONDS = 3;

    public function __construct(
        private BrainRequestScopeService $scopes,
        private CredentialLockService $locks,
    ) {}

    /** The key's active creator. Nothing is cached between calls. */
    public function creator(ApiKey $key): ?User
    {
        $person = $key->created_by === null ? null : User::query()->useWritePdo()->find($key->created_by);

        return $person?->is_active === true ? $person : null;
    }

    /** A person's current perimeter in one scope of the organisation, from their own grants. */
    public function perimeterOf(User $person, ?string $organisationId, ScopeTypeEnum $scopeType, string $scopeId): ?PerimeterData
    {
        $principal = $person->principals()->useWritePdo()->active()
            ->where('type', Principal::HUMAN_TYPE)->where('organisation_id', $organisationId)->first();

        return $principal === null ? null : $this->scopes->forScope($principal, $scopeType, $scopeId);
    }

    /**
     * The key's owner chain, then the key, in the order client offboarding takes them
     * (CredentialLockService). Judged on the locked rows: a key revoked or an owner deactivated
     * meanwhile writes nothing. Call it first in the write transaction.
     *
     * On InnoDB the first plain read fixes what the whole transaction sees. Pass a chain read before the
     * transaction when it must also see what the call it waited for has written.
     *
     * @param  list<string>|null  $ownerChain  A chain that changed meanwhile is refused.
     *
     * @throws ContractException
     */
    public function lock(ApiKey $actingKey, ?array $ownerChain = null): ApiKey
    {
        $locked = $this->locks->lock($ownerChain ?? $this->ownerChain($actingKey), [$actingKey->id]);
        $key = $locked['keys']->get($actingKey->id);

        if ($key === null || $key->revoked_at !== null || $key->expires_at?->isPast() || ! $this->locks->isChainActive($key->owner_principal_id, $locked['principals'])) {
            throw new ContractException(ContractErrorCodeEnum::Unauthenticated, 'API key has been revoked.');
        }

        return $key;
    }

    /** @return list<string> */
    public function ownerChain(ApiKey $key): array
    {
        return $this->locks->ownerChain($key->owner_principal_id);
    }

    /** @throws ContractException When the limiter admits no more calls in this window. */
    public function hitLimit(string $limiterKey, int $maximum, string $refusal, int $decaySeconds = self::RATE_LIMIT_DECAY_SECONDS): void
    {
        try {
            // The check and the hit run under one shared lock, so no cache store can interleave
            // concurrent reservations or reset a window another call already counted in.
            $isAdmitted = Cache::lock($limiterKey.':reservation', self::RATE_LIMIT_LOCK_SECONDS)->block(self::RATE_LIMIT_LOCK_WAIT_SECONDS, static function () use ($limiterKey, $maximum, $decaySeconds): bool {
                if (RateLimiter::tooManyAttempts($limiterKey, $maximum)) {
                    return false;
                }

                RateLimiter::hit($limiterKey, $decaySeconds);

                return true;
            });
        } catch (LockTimeoutException) {
            $isAdmitted = false;
        }

        if (! $isAdmitted) {
            throw new ContractRateLimitedException($refusal, $maximum, max(1, RateLimiter::availableIn($limiterKey)));
        }
    }
}
