<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Since when each account has its email and username, so an export leaves out what concerns an earlier holder. */
return new class extends Migration
{
    /** General activity is kept at least this long, so a more recent change always has its entry. */
    private const int ACTIVITY_KEPT_DAYS = 365;

    public function up(): void
    {
        foreach (['email', 'username'] as $field) {
            // MySQL commits each column on its own, so a repeated run finds the first one.
            if (! Schema::hasColumn('users', "{$field}_set_at")) {
                Schema::table('users', static fn (Blueprint $table) => $table->dateTime("{$field}_set_at")->nullable()->instant());
            }

            $this->backfill($field);
        }
    }

    public function down(): void
    {
        foreach (['email_set_at', 'username_set_at'] as $column) {
            Schema::table('users', static fn (Blueprint $table) => $table->dropColumn($column));
        }
    }

    /**
     * The last entry that set the value gives its date. Without one, an older change may have been
     * purged: it was before the kept period, so the start of that period is the earliest safe date.
     */
    private function backfill(string $field): void
    {
        $keptSince = now('UTC')->subDays(self::ACTIVITY_KEPT_DAYS)->format('Y-m-d H:i:s');

        foreach (DB::table('users')->whereNull('deleted_at')->whereNotNull($field)->whereNull("{$field}_set_at")->select(['id', 'created_at'])->lazyById() as $user) {
            $setAt = DB::table('activity_log')->whereIn('event', ['created', 'updated'])
                // Rows hold the class name: the application has no morph map.
                ->where('subject_type', 'App\Models\User')->where('subject_id', (string) $user->id)
                ->whereNotNull("attribute_changes->attributes->{$field}")
                ->max('created_at');

            DB::table('users')->where('id', $user->id)->whereNull("{$field}_set_at")
                ->update(["{$field}_set_at" => max((string) $user->created_at, $setAt ?? $keptSince)]);
        }
    }
};
