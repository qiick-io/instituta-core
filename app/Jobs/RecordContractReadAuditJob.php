<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\OffboardingStatusEnum;
use App\Models\ContractCall;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Replays an accepted audit using its original identity, result metadata and call time. */
final class RecordContractReadAuditJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 30;

    /** @param array<string, mixed> $attributes The original row, with its casts already applied. */
    public function __construct(private readonly array $attributes) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [15, 60, 300];
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $call = new ContractCall;
            $call->setRawAttributes($this->attributes);

            // Erasure or session pruning can finish while the job is queued. Take the
            // same credential and organisation locks as a live write before replaying.
            foreach ([
                'principal_id' => 'principals', 'api_key_id' => 'api_keys', 'organisation_id' => 'organisations',
                'company_id' => 'companies', 'product_id' => 'products', 'agent_session_id' => 'agent_sessions',
            ] as $column => $table) {
                $identifier = $call->getAttribute($column);
                if ($identifier !== null && DB::table($table)->where('id', $identifier)->sharedLock()->value('id') === null) {
                    $call->setAttribute($column, null);
                }
            }

            $erasedClients = DB::table('offboarding_requests')->where('status', OffboardingStatusEnum::Erased->value);
            if ($call->company_id !== null && (clone $erasedClients)->where('company_id', $call->company_id)->exists()) {
                return;
            }

            $targetCompany = $call->target_product_id === null ? null
                : DB::table('products')->where('id', $call->target_product_id)->value('company_id');
            if ($call->target_product_id !== null && ($targetCompany === null || $erasedClients->where('company_id', $targetCompany)->exists())) {
                $call->forceFill([
                    'target_product_id' => null,
                    'client_type' => null,
                    'response_token_estimate' => null,
                    'response_omitted_count' => null,
                    'response_has_session' => null,
                    'response_release' => null,
                    'response_visibility' => null,
                ]);
            }

            // Quota was committed alongside the job. A repeated delivery must not
            // charge again, or replace a row that was anonymised after the first write.
            DB::table('contract_calls')->upsert($call->updateTimestamps()->getAttributes(), ['id'], ['id']);
        }, attempts: 3);
    }

    public function failed(): void
    {
        Log::error('brain.contract_read_audit_replay_failed', ['public_id' => $this->attributes['id']]);
    }
}
