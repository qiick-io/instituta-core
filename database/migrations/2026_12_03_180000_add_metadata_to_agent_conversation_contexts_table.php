<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Migrations\AiMigration;

return new class extends AiMigration
{
    public function up(): void
    {
        Schema::connection($this->getConnection() ?? DB::getDefaultConnection())
            ->table('agent_conversation_contexts', function (Blueprint $table): void {
                // Older application builds still create contexts without metadata.
                $table->json('metadata')->nullable();
            });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection() ?? DB::getDefaultConnection())
            ->table('agent_conversation_contexts', function (Blueprint $table): void {
                $table->dropColumn('metadata');
            });
    }
};
