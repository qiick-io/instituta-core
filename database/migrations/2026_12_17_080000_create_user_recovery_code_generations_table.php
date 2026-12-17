<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_recovery_code_generations', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            // A full replacement batch invalidates outstanding confirmation; claiming one code does not.
            $table->uuid('generation');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_recovery_code_generations');
    }
};
