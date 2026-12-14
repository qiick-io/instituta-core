<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\VisibilityEnum;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/** Reclassifies live items and fences historical reads while the caller holds the source write lock. */
final class RecapSourceVisibilityAction
{
    public function execute(Source $source): int
    {
        $ceiling = $source->default_visibility;
        $items = DB::table('items')->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
            ->whereNull('personal_data_consent_id');
        $reclassified = 0;

        foreach ([null, ...VisibilityEnum::cases()] as $declaration) {
            $effective = $ceiling->effectiveFor($declaration)->value;
            $reclassified += (clone $items)->where('declared_visibility', $declaration?->value)
                ->where('visibility', '!=', $effective)->update(['visibility' => $effective]);
        }

        // Historical pins and aliases retain the tightest cap already applied to them.
        $wider = array_column($ceiling->widerLevels(), 'value');
        if ($wider !== []) {
            foreach (['item_revisions', 'item_changes', 'item_aliases'] as $table) {
                DB::table($table)->where('organisation_id', $source->organisation_id)->where('source_id', $source->id)
                    ->whereIn('visibility', $wider)->update(['visibility' => $ceiling->value]);
            }
        }

        return $reclassified;
    }
}
