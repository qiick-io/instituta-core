<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Separates the session defaults, foreign key and index so interrupted upgrades can resume. */
return new class extends Migration
{
    private const string CONTEXT_PRODUCT_INDEX = 'agent_sessions_context_product_id_index';

    public function up(): void
    {
        if (! Schema::hasColumn('agent_sessions', 'context_product_id')) {
            Schema::table('agent_sessions', function (Blueprint $table): void {
                $table->foreignUuid('context_product_id')->nullable();
            });
        }

        if (! Schema::hasForeignKey('agent_sessions', ['context_product_id'])) {
            Schema::table('agent_sessions', function (Blueprint $table): void {
                $table->foreign('context_product_id')->references('id')->on('products')->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('agent_sessions', 'context_activity_type')) {
            Schema::table('agent_sessions', function (Blueprint $table): void {
                $table->string('context_activity_type')->nullable();
            });
        }

        if (! Schema::hasIndex('agent_sessions', self::CONTEXT_PRODUCT_INDEX)) {
            Schema::table('agent_sessions', function (Blueprint $table): void {
                $table->index('context_product_id', self::CONTEXT_PRODUCT_INDEX);
            });
        }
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
