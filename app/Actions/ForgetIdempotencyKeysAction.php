<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ProposalStatusEnum;
use App\Models\ApiKey;
use App\Models\GapReport;
use App\Models\GapResolution;
use App\Models\McpAdminChange;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Services\ActivityEventLoggerService;
use App\Services\CredentialLockService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Qiick\ApiKeys\Enums\ApiKeyRevocationReasonEnum;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

/**
 * Clears the Idempotency-Key (#379) and its request fingerprint from the proposals and gap reports
 * of revoked, deleted or erased API keys. Such a key can never send a retry again, so the binding
 * has no further use; the proposals and reports themselves keep their own retention.
 * Unfinished native batches also lose eligibility when their initiating key or actor is removed.
 *
 * Lock order (#379, CredentialLockService): revocation, deactivation and erasure lock and revoke
 * the key rows, then clear, in one transaction; a keyed create locks the same rows in the same
 * order and refuses once the key or an owner is inactive (IdempotencyKeyService::bindable). Either the create
 * commits first and the clear removes its binding, or it sees the revocation and writes nothing.
 * It only clears, so a retried revocation or erasure clears again.
 */
final class ForgetIdempotencyKeysAction
{
    private const int REPLAY_SWEEP_LIMIT = 1000;

    /**
     * @param  list<string>  $apiKeyIds
     */
    public function execute(array $apiKeyIds): void
    {
        foreach ([Proposal::class, GapReport::class] as $model) {
            $model::query()
                ->whereNotNull('idempotency_key')
                // A key deleted in the database (an owner's cascade) leaves api_key_id null: clear those too.
                ->where(fn ($query) => $query->whereIn('api_key_id', $apiKeyIds)->orWhereNull('api_key_id'))
                ->update(['idempotency_key' => null, 'idempotency_fingerprint' => null]);
        }

        Proposal::query()->whereNotNull('replay_hash')
            ->where(fn ($query) => $query->whereIn('api_key_id', $apiKeyIds)->orWhereNull('api_key_id'))->update(['replay_hash' => null]);
        GapResolution::query()->whereIn('api_key_id', $apiKeyIds)->delete();
        McpAdminChange::query()->whereIn('api_key_id', $apiKeyIds)->delete();
        ReviewDecisionSet::query()->whereIn('api_key_id', $apiKeyIds)->update(['idempotency_key' => null, 'idempotency_fingerprint' => null]);
        DB::table('agent_lesson_submissions')->whereNotNull('idempotency_key')
            ->where(fn ($query) => $query->whereIn('api_key_id', $apiKeyIds)->orWhereNull('api_key_id'))->delete();

        $this->expireBatches($apiKeyIds);
    }

    /** During a rollout the previous release still revokes keys and decides drafts, and it does not know the replay hash. */
    public function forgetUnusableReplays(): void
    {
        // Read the keys on their own: an update that joined them would lock drafts before keys.
        $apiKeyIds = ApiKey::query()->revoked()->whereIn('id', Proposal::query()->whereNotNull('replay_hash')->select('api_key_id'))->pluck('id')->all();
        if ($apiKeyIds !== []) {
            Proposal::query()->whereIn('api_key_id', $apiKeyIds)->whereNotNull('replay_hash')->update(['replay_hash' => null]);
        }

        // Only an open draft is replayed, and a decision is final. The index holds the decided rows with a hash
        // together, so this reads none of the open ones. The rest of a large set follows in the next run.
        $decided = array_values(array_filter(ProposalStatusEnum::cases(), static fn (ProposalStatusEnum $status): bool => $status !== ProposalStatusEnum::Open));
        $proposalIds = Proposal::query()->whereIn('status', $decided)->whereNotNull('replay_hash')->limit(self::REPLAY_SWEEP_LIMIT)->pluck('id')->all();
        if ($proposalIds !== []) {
            // The base query leaves updated_at alone: nothing changed for a reader.
            Proposal::query()->whereIn('id', $proposalIds)->toBase()->update(['replay_hash' => null]);
        }
    }

    /**
     * A batch cannot be resumed after a database cascade removes its initiating key.
     *
     * @param  list<string>  $apiKeyIds
     */
    public function expireBatches(array $apiKeyIds = []): void
    {
        DB::table('proposal_batches')->whereIn('status', ['draft', 'open'])
            ->where(fn ($query) => $query->whereIn('api_key_id', $apiKeyIds)->orWhereNull('api_key_id'))
            ->update(['status' => 'expired', 'updated_at' => now('UTC')]);
    }

    /**
     * Revokes and clears the matching credentials of these principals and every agent they own.
     * Takes the mutex, the principal rows and the key rows in the global order first
     * (CredentialLockService), so no keyed create can bind after the clear.
     *
     * @param  list<string>  $principalIds
     * @return list<string> The principal IDs covered by the revocation.
     */
    public function forPrincipals(array $principalIds, bool $isAccountDeactivation = false): array
    {
        $locks = app(CredentialLockService::class);
        // The mutex before enumerating: issuance takes it too, so the set below is complete.
        $locks->mutex();
        $ownerIds = $locks->withOwnedAgents($principalIds);
        $apiKeyIds = $locks->keysOf($ownerIds, $isAccountDeactivation ? CredentialKindEnum::ApiKey : null);
        $lockedKeys = $locks->lock($ownerIds, $apiKeyIds)['keys'];

        if ($apiKeyIds !== [] || ! $isAccountDeactivation) {
            ApiKey::query()->whereIn('id', $apiKeyIds)->whereNull('revoked_at')->update([
                'revoked_at' => now(),
                // laravel-api-keys freezes the stored reasons. A product must not invent one.
                ...($isAccountDeactivation ? ['revocation_reason' => ApiKeyRevocationReasonEnum::Admin->value] : []),
            ]);
            $this->execute($apiKeyIds);
        }

        if ($isAccountDeactivation) {
            $actor = Auth::user();
            $activity = app(ActivityEventLoggerService::class);
            foreach ($lockedKeys->whereNull('revoked_at') as $key) {
                $activity->logDurably('api-keys', 'revoked', 'API key revoked on account deactivation', $actor instanceof User ? $actor : null, [
                    'name' => $key->name,
                    'key_prefix' => $key->key_prefix,
                    'organisation_id' => $key->organisation_id,
                    'owner_principal_id' => $key->owner_principal_id,
                    'reason' => 'account_deactivated',
                ], $key);
            }
        } else {
            DB::table('proposal_batches')->whereIn('status', ['draft', 'open'])
                ->whereIn('proposed_by_principal_id', $ownerIds)
                ->update(['status' => 'expired', 'updated_at' => now('UTC')]);
        }

        return $ownerIds;
    }

    /**
     * Scrubs batch attribution during erasure after forPrincipals has locked the actors
     * and expired their unfinished batches. A principal can then be removed without deleting history.
     *
     * @param  list<string>  $principalIds
     */
    public function forgetBatchActors(array $principalIds): void
    {
        DB::table('proposal_batches')->whereIn('proposed_by_principal_id', $principalIds)
            ->update(['proposed_by_principal_id' => null, 'updated_at' => now('UTC')]);
    }
}
