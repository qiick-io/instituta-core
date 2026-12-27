<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The hourly rate and burst replaced the three daily draft limits. Their stored rows no longer have a
 * definition, so settings:verify would report them as invalid after the upgrade. They stopped applying
 * with that change and nothing reads them, so they are removed.
 */
return new class extends Migration
{
    private const array RETIRED_KEYS = [
        'agent_lesson_daily_draft_limit',
        'agent_lesson_person_draft_limit',
        'agent_lesson_organisation_draft_limit',
    ];

    public function up(): void
    {
        DB::table('settings')->where('group', 'agent_lessons')->whereIn('key', self::RETIRED_KEYS)->delete();
    }
};
