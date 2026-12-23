<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Marks an account whose erasure is unfinished, and moves erasures that wait for a legal hold to the erasure requests. */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits each step on its own, so a repeated run finds the finished ones.
        foreach (['erasure_requests' => 'resume_after', 'users' => 'erasure_pending_at'] as $table => $column) {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, static fn (Blueprint $blueprint) => $blueprint->dateTime($column)->nullable()->instant());
            }
        }

        foreach (DB::table('held_activity_erasures')->get() as $held) {
            DB::table('erasure_requests')->insertOrIgnore([
                'id' => $held->id, 'mode' => 'anonymise', 'status' => 'pending', 'steps' => '{}', 'subject' => $held->subject,
                'requested_at' => $held->created_at, 'created_at' => $held->created_at, 'updated_at' => $held->updated_at,
            ]);
            // The empty table stays: `instituta:check` expects every table of the create migrations.
            DB::table('held_activity_erasures')->where('id', $held->id)->delete();
        }
    }

    public function down(): void
    {
        foreach (DB::table('erasure_requests')->whereNotNull('subject')->get() as $request) {
            DB::table('held_activity_erasures')->insert([
                'id' => $request->id, 'subject' => $request->subject, 'created_at' => $request->created_at, 'updated_at' => $request->updated_at,
            ]);
        }

        Schema::table('users', static fn (Blueprint $table) => $table->dropColumn('erasure_pending_at'));
        Schema::table('erasure_requests', static fn (Blueprint $table) => $table->dropColumn('resume_after'));
    }
};
