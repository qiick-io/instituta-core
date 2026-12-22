<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dateTime('suspended_at')->nullable();
        });

        Schema::create('agent_lesson_deliveries', function (Blueprint $table): void {
            $table->foreignUuid('lesson_id')->constrained('agent_lessons')->cascadeOnDelete();
            $table->foreignUuid('agent_session_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained()->cascadeOnDelete();
            $table->string('activity_type', 32);
            $table->dateTime('delivered_at');
            $table->primary(['lesson_id', 'agent_session_id']);
            $table->index(['product_id', 'activity_type', 'delivered_at'], 'agent_lesson_delivery_metrics');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_lesson_deliveries');
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dropColumn('suspended_at');
        });
    }
};
