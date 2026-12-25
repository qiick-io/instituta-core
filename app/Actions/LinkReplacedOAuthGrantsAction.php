<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\ApiKey;
use App\Models\Proposal;
use App\Services\ActivityEventLoggerService;
use App\Services\CredentialLockService;
use App\Services\ProposerKeyService;
use Illuminate\Support\Facades\DB;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;

/**
 * Records which grant replaced each one that a new approval revoked before the link existed, so its
 * open proposals can be approved again. It only fills empty links, and a grant revoked for any other
 * reason stays without one.
 */
final readonly class LinkReplacedOAuthGrantsAction
{
    public function __construct(private ProposerKeyService $proposers, private CredentialLockService $locks, private ActivityEventLoggerService $activity) {}

    /** @return int How many grants were linked. */
    public function execute(): int
    {
        $linked = [];
        // Newest first, so an older grant finds the last one of its line.
        foreach (ApiKey::query()->useWritePdo()->whereNotNull('oauth_client_id')->whereNotNull('created_by')->whereNull('replaced_by_api_key_id')
            ->where('oauth_revocation_reason', RevocationReasonEnum::Reconsent->value)->whereNotNull('revoked_at')->lazyByIdDesc() as $key) {
            // An approval revokes every active grant of its line, so the first one issued after this grant and before its revocation replaced it.
            $next = ApiKey::query()->useWritePdo()->where('oauth_client_id', $key->oauth_client_id)->where('created_by', $key->created_by)
                ->where('organisation_id', $key->organisation_id)->where('owner_principal_id', $key->owner_principal_id)
                ->where('id', '>', $key->id)->where('created_at', '<=', $key->revoked_at)->orderBy('id')->first();
            if ($next === null) {
                continue;
            }

            $successorId = DB::transaction(function () use ($key, $next): ?string {
                // Read under the locks: another approval or a revocation can commit while the upgrade runs.
                $replacement = $this->locks->lock([], [$key->id, $next->id])['keys']->get($next->id);
                if ($replacement === null) {
                    return null;
                }

                $successorId = $this->proposers->current($replacement)->id;
                $isLinked = ApiKey::query()->whereKey($key->id)->whereNull('replaced_by_api_key_id')
                    ->where('oauth_revocation_reason', RevocationReasonEnum::Reconsent->value)->update(['replaced_by_api_key_id' => $successorId]) === 1;

                return $isLinked ? $successorId : null;
            });
            if ($successorId !== null) {
                $linked[(string) $key->organisation_id][$key->id] = $successorId;
            }
        }

        foreach ($linked as $organisationId => $links) {
            $this->activity->logDurably('api-keys', 'oauth_grant.replacements_linked', 'oauth_grant.replacements_linked', properties: [
                'organisation_id' => $organisationId,
                'links' => $links,
                'open_proposal_ids' => Proposal::query()->open()->whereIn('api_key_id', array_keys($links))->orderBy('id')->pluck('id')->all(),
            ]);
        }

        return array_sum(array_map(count(...), $linked));
    }
}
