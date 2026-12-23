<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The decisions a person chose in chat, waiting for that person to confirm them once (#784). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('review_decision_sets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('organisation_id')->index()->constrained('organisations')->cascadeOnDelete();
            $table->string('scope_type', 32);
            $table->uuid('scope_id');
            // Without its key a set can never be confirmed.
            $table->foreignUuid('api_key_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('state', 16);
            // An entry disappears with its proposal or gap. The count shows that the list is no longer complete.
            $table->unsignedSmallInteger('entries_count');
            $table->uuid('idempotency_key')->nullable();
            $table->string('idempotency_fingerprint', 64)->nullable();
            $table->dateTime('expires_at')->index();
            $table->dateTime('confirmed_at')->nullable();
            $table->datetimes();
            $table->unique(['api_key_id', 'idempotency_key']);
            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_decision_sets');
    }
};
