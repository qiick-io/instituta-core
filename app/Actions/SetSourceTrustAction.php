<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\TrustLevelEnum;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/** Sets an operator ceiling. Demotions take effect immediately, while promotions require a sync. */
final class SetSourceTrustAction
{
    public function execute(Source $source, TrustLevelEnum $ceiling): void
    {
        DB::transaction(function () use ($source, $ceiling): void {
            $current = Source::query()->lockForUpdate()->findOrFail($source->id);

            if ($current->maximum_trust_level === $ceiling) {
                return;
            }

            $current->forceFill([
                'maximum_trust_level' => $ceiling,
                'trust_level' => $current->trust_level->cappedBy($ceiling),
                'last_synced_commit' => null,
            ])->save();

            activity('sources')->performedOn($current)->event('source.trust_changed')
                ->withProperties(['organisation_id' => $current->organisation_id, 'trust_level' => $ceiling->value])
                ->log('source.trust_changed');
        });
    }
}
