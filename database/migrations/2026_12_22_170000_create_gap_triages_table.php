<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What agents recorded for a gap: cited drafts waiting for review, or the last note on what is missing (#753). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gap_triages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            // Several rows: a draft that one key cannot read must not show in what that key records.
            $table->foreignUuid('gap_report_id')->index()->constrained('gap_reports')->cascadeOnDelete();
            $table->string('outcome', 16);
            $table->string('missing', 280)->nullable();
            $table->foreignUuid('could_answer_principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->string('could_answer_role', 80)->nullable();
            $table->foreignUuid('proposal_id')->nullable()->index()->constrained('proposals')->nullOnDelete();
            // The area a draft changes: each person has one draft limit per area, whichever key they use.
            $table->string('area')->nullable();
            $table->foreignUuid('principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->foreignUuid('api_key_id')->nullable()->index()->constrained('api_keys')->nullOnDelete();
            // The person the key acts for: draft limits follow them across rotated keys.
            $table->foreignId('created_by_user_id')->nullable()->index()->constrained('users')->nullOnDelete();
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gap_triages');
    }
};
