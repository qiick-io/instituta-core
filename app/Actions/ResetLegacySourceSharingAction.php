<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Setting;
use App\Models\Source;
use Illuminate\Support\Facades\DB;

/** Old beta flags predate cross-company disclosure. Require a fresh operator choice once. */
final class ResetLegacySourceSharingAction
{
    public const string MARKER_KEY = 'legacy_source_sharing_reset';

    /** @return array{scope: string, scope_id: string, group: string, key: string} */
    public static function marker(): array
    {
        return ['scope' => 'instance', 'scope_id' => '', 'group' => 'upgrades', 'key' => self::MARKER_KEY];
    }

    public function execute(): void
    {
        DB::transaction(static function (): void {
            $marker = Setting::query()->firstOrCreate(self::marker(), ['value' => true]);
            if ($marker->wasRecentlyCreated) {
                Source::query()->shared()->update(['is_shared' => false]);
            }
        }, attempts: 3);
    }
}
