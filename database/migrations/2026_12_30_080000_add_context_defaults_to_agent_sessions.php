<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table): void {
            $table->foreignUuid('context_product_id')->nullable()->index()->constrained('products')->nullOnDelete();
            $table->string('context_activity_type')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_sessions', function (Blueprint $table): void {
            $table->dropForeign(['context_product_id']);
            $table->dropIndex(['context_product_id']);
            $table->dropColumn(['context_product_id', 'context_activity_type']);
        });
    }
};
