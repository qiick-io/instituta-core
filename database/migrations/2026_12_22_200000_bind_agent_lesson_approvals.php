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
            $table->json('evidence')->nullable();
            $table->foreignUuid('approved_by_principal_id')->nullable()->index()->constrained('principals')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->text('approval_reason')->nullable();
            $table->string('approval_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_lessons', function (Blueprint $table): void {
            $table->dropForeign(['approved_by_principal_id']);
            $table->dropIndex(['approved_by_principal_id']);
            $table->dropColumn(['approved_by_principal_id', 'evidence', 'approved_at', 'approval_reason', 'approval_fingerprint']);
        });
    }
};
