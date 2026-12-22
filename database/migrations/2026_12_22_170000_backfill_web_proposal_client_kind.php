<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Web drafts written before `client_kind` existed were recognised by their submission audit row.
 * Audit rows now expire, so record the answer on the proposal while the evidence is still there.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('proposals')->whereNull('client_kind')->whereNull('api_key_id')->whereNotNull('proposed_by_principal_id')
            ->select(['id', 'organisation_id', 'proposed_by_principal_id'])
            ->chunkById(500, function ($proposals): void {
                foreach ($proposals as $proposal) {
                    $isWebDraft = DB::table('contract_calls')->where('organisation_id', $proposal->organisation_id)
                        ->where('principal_id', $proposal->proposed_by_principal_id)->whereNull('api_key_id')
                        ->where('tool_or_endpoint', 'POST /review/proposals')
                        ->whereJsonContains('item_ids', $proposal->id)->exists();

                    if ($isWebDraft) {
                        DB::table('proposals')->where('id', $proposal->id)->update(['client_kind' => 'web']);
                    }
                }
            });
    }

    public function down(): void
    {
        // The recorded origin is correct for the previous release too.
    }
};
