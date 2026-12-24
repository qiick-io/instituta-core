<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lesson switches are on by default from this version. A product whose owner already set one of them keeps
 * what its page showed: the switches that were never stored counted as off, so they are stored as off here.
 * Products that nobody configured follow the new defaults.
 */
return new class extends Migration
{
    private const array SWITCHES = [
        'is_agent_lesson_capture_enabled',
        'is_agent_lesson_recall_enabled',
        'is_agent_lesson_user_correction_draft_enabled',
        'is_agent_lesson_reopened_ticket_draft_enabled',
        'is_agent_lesson_failed_test_draft_enabled',
        'is_agent_lesson_review_comment_draft_enabled',
    ];

    public function up(): void
    {
        $configured = DB::table('settings')->where('scope', 'product')->where('group', 'agent_lessons')
            ->select(['scope_id', 'organisation_id'])->distinct()->get();

        foreach ($configured as $product) {
            DB::table('settings')->insertOrIgnore(array_map(static fn (string $key): array => [
                'scope' => 'product',
                'scope_id' => $product->scope_id,
                'organisation_id' => $product->organisation_id,
                'group' => 'agent_lessons',
                'key' => $key,
                'value' => 'false',
                'created_at' => now(),
                'updated_at' => now(),
            ], self::SWITCHES));
        }
    }
};
