<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\Source;
use App\Models\VaultVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

it('accepts a nullable stored generated column', function (): void {
    if (DB::connection()->getDriverName() === 'pgsql') {
        // PostgreSQL supports the same stored expression with or without a NOT NULL constraint.
        DB::statement('ALTER TABLE principals ALTER COLUMN organisation_key DROP NOT NULL');
    }

    $generatedColumn = array_column(Schema::getColumns('principals'), null, 'name')['organisation_key'];

    expect($generatedColumn['generation']['type'])->toBe('stored')
        ->and($generatedColumn['nullable'])->toBeTrue();

    $this->artisan('instituta:check')
        ->expectsOutputToContain('Published-vault fallback is inactive.')
        ->assertSuccessful();
});

it('reports an organisation-wide published-vault fallback when a source has an unpublished draft', function (): void {
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    VaultVersion::factory()->create([
        'organisation_id' => $organisation->id,
        'sync_source_id' => $source->id,
        'sequence' => null,
    ]);

    $this->artisan('instituta:check')
        ->expectsOutputToContain('Published-vault fallback is active for organisation ['.$organisation->id.']')
        ->expectsOutputToContain('Unpinned contract reads across this organisation')
        ->assertSuccessful();
});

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
