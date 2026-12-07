<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

it('rejects a recorded create migration with a missing proposal column', function (): void {
    Schema::dropColumns('proposals', ['materialisation_attempt']);

    $this->artisan('instituta:check')
        ->expectsOutputToContain('proposals.materialisation_attempt')
        ->expectsOutputToContain('beta schema drift: reset the database (docs/upgrade.md)')
        ->assertFailed();
});

it('blocks an upgrade when a folded create migration left the live schema stale', function (): void {
    Process::fake();
    Schema::dropColumns('proposals', ['materialisation_attempt']);

    $this->artisan('instituta:upgrade')
        ->expectsOutputToContain('beta schema drift: reset the database (docs/upgrade.md)')
        ->doesntExpectOutputToContain('Running instituta:sync-permissions')
        ->doesntExpectOutputToContain('Automated subset done.')
        ->assertExitCode(3);
});

it('reports missing tables as well as altered column types and nullability', function (): void {
    Schema::drop('cache_locks');
    Schema::table('cache', function (Blueprint $table): void {
        $table->integer('value')->nullable()->change();
    });

    $this->artisan('instituta:check')
        ->expectsOutputToContain('Table [cache_locks] is missing.')
        ->expectsOutputToContain('Column [cache.value] has type [integer], expected [text].')
        ->expectsOutputToContain('Column [cache.value] must be non-nullable.')
        ->assertFailed();
});
