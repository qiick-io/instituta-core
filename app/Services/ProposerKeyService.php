<?php

declare(strict_types=1);

namespace App\Services;

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ReviewBlockEnum;
use App\Exceptions\ProposerRefusedException;
use App\Models\ApiKey;
use App\Models\Principal;
use App\Models\Proposal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Which key vouches for an open proposal now. A revoked key stops its proposals. When the same person
 * approves the same connected app again, the new grant takes over and its access decides.
 */
final readonly class ProposerKeyService
{
    public function __construct(
        private CredentialLockService $locks,
        private PerimeterScopeColumnsService $scopeColumns,
        private ProposalTextScanService $scan,
    ) {}

    /** The grant that replaced this key, or the key itself. Never use it to authenticate a request. */
    public function current(ApiKey $key): ApiKey
    {
        if ($key->revoked_at === null || $key->oauth_client_id === null || $key->created_by === null || $key->replaced_by_api_key_id === null
            || $key->oauth_revocation_reason !== RevocationReasonEnum::Reconsent->value) {
            return $key;
        }

        return ApiKey::query()->useWritePdo()->whereKey($key->replaced_by_api_key_id)
            ->where('oauth_client_id', $key->oauth_client_id)->where('created_by', $key->created_by)
            ->where('organisation_id', $key->organisation_id)->where('owner_principal_id', $key->owner_principal_id)
            ->first() ?? $key;
    }

    /** Whether this key proposed the change or took over from the one that did. */
    public function vouchesFor(ApiKey $key, Proposal $proposal): bool
    {
        if ($key->id === $proposal->api_key_id) {
            return true;
        }

        $proposer = ApiKey::query()->useWritePdo()->find($proposal->api_key_id);

        return $proposer !== null && $this->current($proposer)->id === $key->id;
    }

    /** A key writes in its own scope. A broader one also creates lessons and their task records in a product it covers. */
    public function isInKeyScope(ApiKey $key, Proposal $proposal): bool
    {
        return $this->hasSameScope($key, $proposal)
            || ($this->isOpenToBroaderKeys($proposal) && $this->scopeColumns->coversProduct($key->scope_type, $key->scope_id, $proposal->scope_id));
    }

    private function hasSameScope(ApiKey $key, Proposal $proposal): bool
    {
        return $key->scope_type === $proposal->scope_type && $key->scope_id === $proposal->scope_id;
    }

    private function isOpenToBroaderKeys(Proposal $proposal): bool
    {
        return $proposal->scope_type === ScopeTypeEnum::Product && $proposal->action === ProposalActionEnum::Create
            && (AgentLessonService::isReservedPath($proposal->path) || AgentLessonTaskRecordService::isTaskRecordPath($proposal->path));
    }

    /** The stored client and organisation of the proposal save a list one query for each product. The approval reads the live ones. */
    private function isInStoredScope(ApiKey $key, Proposal $proposal): bool
    {
        return $this->hasSameScope($key, $proposal)
            || ($this->isOpenToBroaderKeys($proposal) && in_array($key->scope_id, [$proposal->company_id, $proposal->organisation_id], true));
    }

    /**
     * Why the keys behind these proposals no longer vouch for them. The approval checks the rest of
     * the proposer's access under its locks.
     *
     * @param  Collection<int, Proposal>  $proposals
     * @return array<string, array{block: ReviewBlockEnum, key_name: string|null, since: string|null}> By proposal ID, without the ones that are fine.
     */
    public function refusals(Collection $proposals): array
    {
        $proposers = ApiKey::query()->useWritePdo()->whereKey($proposals->pluck('api_key_id')->filter()->unique()->values()->all())->get()->keyBy('id');
        $current = $proposers->map($this->current(...));
        $stopped = $current->map(fn (ApiKey $key): ?ReviewBlockEnum => $this->stopped($key));

        $refusals = [];
        foreach ($proposals as $proposal) {
            // Someone who writes in the browser needs no key.
            if ($proposal->api_key_id === null && $proposal->getRawOriginal('client_kind') === 'web') {
                continue;
            }

            $proposer = $proposers->get((string) $proposal->api_key_id);
            $key = $current->get((string) $proposal->api_key_id);
            if ($proposer === null || $key === null) {
                $refusals[$proposal->id] = ['block' => ReviewBlockEnum::ProposerAccess, 'key_name' => null, 'since' => null];

                continue;
            }

            $block = $stopped->get($proposer->id) ?? ($this->isInStoredScope($key, $proposal) ? null : ReviewBlockEnum::ProposerAccess);
            // A grant that was replaced says so, unless the new one was itself revoked or expired.
            if ($block !== null && $proposer->oauth_revocation_reason === RevocationReasonEnum::Reconsent->value
                && ($key->is($proposer) || $block === ReviewBlockEnum::ProposerAccess)) {
                $block = ReviewBlockEnum::ProposerKeyReplaced;
            }
            if ($block === null) {
                continue;
            }

            $since = match ($block) {
                ReviewBlockEnum::ProposerKeyReplaced => $proposer->revoked_at,
                ReviewBlockEnum::ProposerKeyRevoked => $key->revoked_at,
                ReviewBlockEnum::ProposerKeyExpired => $key->expires_at,
                default => null,
            };
            $refusals[$proposal->id] = ['block' => $block, 'key_name' => $key->name, 'since' => $since?->toIso8601String()];
        }

        return $refusals;
    }

    /** @throws ProposerRefusedException */
    public function assertCanVouch(Proposal $proposal): void
    {
        $refusal = $this->refusals(collect([$proposal]))[$proposal->id] ?? null;
        if ($refusal === null) {
            return;
        }

        $key = 'The key “'.$this->scan->visible((string) $refusal['key_name']).'” that proposed this';
        $since = $refusal['since'] === null ? '' : Carbon::parse($refusal['since'])->utc()->format('Y-m-d H:i').' UTC';
        throw new ProposerRefusedException($refusal['block'], match ($refusal['block']) {
            ReviewBlockEnum::ProposerKeyRevoked => $key.' was revoked on '.$since.'.',
            ReviewBlockEnum::ProposerKeyExpired => $key.' expired on '.$since.'.',
            ReviewBlockEnum::ProposerKeyReplaced => $key.' was replaced on '.$since.', and the new connection may not make this change.',
            default => 'The key or person that proposed this may no longer write here.',
        }.' Reject it, or ask for the change to be proposed again with an active key.');
    }

    private function stopped(ApiKey $key): ?ReviewBlockEnum
    {
        $chain = $this->locks->ownerChain($key->owner_principal_id);

        return match (true) {
            $key->revoked_at !== null => ReviewBlockEnum::ProposerKeyRevoked,
            $key->expires_at?->isPast() === true => ReviewBlockEnum::ProposerKeyExpired,
            ! $key->hasScope(ApiKeyScopeEnum::BrainWrite),
            ! $this->locks->isChainActive($key->owner_principal_id, Principal::query()->useWritePdo()->whereKey($chain)->get()->keyBy('id')) => ReviewBlockEnum::ProposerAccess,
            default => null,
        };
    }
}
