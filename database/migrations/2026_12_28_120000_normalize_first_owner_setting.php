<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Preserve setup closure and pending links after retiring the settings upcaster. */
return new class extends Migration
{
    private const int CURRENT_VALUE_VERSION = 1;

    private const int RETIRED_VALUE_VERSION = 2;

    public function up(): void
    {
        $connection = DB::connection($this->getConnection());

        $connection->transaction(function () use ($connection): void {
            $setting = $connection->table('settings')->where([
                'scope' => 'instance',
                'scope_id' => '',
                'group' => 'setup',
                'key' => 'first_owner',
            ])->whereNull('organisation_id')->whereNull('encryption')
                ->whereIn('value_version', [self::CURRENT_VALUE_VERSION, self::RETIRED_VALUE_VERSION]);

            $row = $setting->lockForUpdate()->first(['value', 'value_version']);
            if ($row === null || ! is_string($row->value)) {
                return;
            }

            $value = json_decode($row->value, true);
            if ($value === true) {
                $setting->update([
                    'value' => json_encode(['is_closed' => true], JSON_THROW_ON_ERROR),
                    'value_version' => self::CURRENT_VALUE_VERSION,
                ]);
            } elseif (is_array($value) && (int) $row->value_version === self::RETIRED_VALUE_VERSION) {
                // The unversioned definition reads version 1. Leave current payloads byte-for-byte intact.
                $setting->update(['value_version' => self::CURRENT_VALUE_VERSION]);
            }
        });
    }

    public function down(): void
    {
        // The current payload carries no record of which rows used to be booleans.
    }
};
