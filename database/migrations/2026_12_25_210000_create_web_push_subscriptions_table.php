<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The phones and browsers a person registered for notifications. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('web_push_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->index()->constrained('users')->cascadeOnDelete();
            // Encrypted: whoever knows them could try to send to the phone.
            $table->text('endpoint');
            $table->text('p256dh');
            $table->text('auth');
            // A keyed hash, so one browser belongs to one account at a time.
            $table->string('endpoint_hash', 64)->unique();
            $table->string('label', 64);
            $table->dateTime('last_success_at')->nullable();
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_subscriptions');
    }
};
