<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('held_activity_erasures', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Encrypted by the model.
            $table->longText('subject');
            $table->datetimes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('held_activity_erasures');
    }
};
