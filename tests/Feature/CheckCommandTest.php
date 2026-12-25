<?php

declare(strict_types=1);

use App\Models\Organisation;
use App\Models\Source;
use App\Models\VaultVersion;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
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
    useSharedLockStore();
    Process::fake();
    Schema::dropColumns('proposals', ['materialisation_attempt']);

    $this->artisan('instituta:upgrade')
        ->expectsOutputToContain('beta schema drift: reset the database (docs/upgrade.md)')
        ->doesntExpectOutputToContain('Running instituta:sync-permissions')
        ->doesntExpectOutputToContain('Automated subset done.')
        ->assertExitCode(3);
});

it('rejects retired Git credential storage in a populated beta database', function (): void {
    Schema::create('git_credentials', function (Blueprint $table): void {
        $table->id();
        $table->text('secret');
    });
    Schema::table('sources', function (Blueprint $table): void {
        $table->uuid('git_credential_id')->nullable();
        $table->text('webhook_secret')->nullable();
    });
    $legacySecret = Crypt::encryptString('fixture-token');
    DB::table('git_credentials')->insert(['secret' => $legacySecret]);
    $source = Source::factory()->github()->create();
    DB::table('sources')->where('id', $source->id)->update(['webhook_secret' => $legacySecret]);

    $this->artisan('instituta:check')
        ->expectsOutputToContain('[git_credentials] is still present.')
        ->expectsOutputToContain('[sources.git_credential_id] is still present.')
        ->expectsOutputToContain('[sources.webhook_secret] is still present.')
        ->expectsOutputToContain('beta schema drift: reset the database (docs/upgrade.md)')
        ->doesntExpectOutputToContain($legacySecret)
        ->assertFailed();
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

it('rejects a MariaDB JSON column replaced with unchecked longtext', function (): void {
    $connection = DB::connection();

    if (! $connection instanceof MySqlConnection || ! $connection->isMaria()) {
        $this->markTestSkipped('MariaDB represents JSON as longtext with a check constraint.');
    }

    Schema::dropColumns('proposals', ['frontmatter_changes']);
    Schema::table('proposals', function (Blueprint $table): void {
        $table->longText('frontmatter_changes')->nullable()->collation('utf8mb4_bin');
    });

    $this->artisan('instituta:check')
        ->expectsOutputToContain('Column [proposals.frontmatter_changes] has type [longtext], expected [json].')
        ->assertFailed();
});

it('warns that search and context are not supported on MariaDB only', function (): void {
    $connection = DB::connection();
    $warning = 'MariaDB is not supported for search and context until after 1.0';
    $command = $this->artisan('instituta:check');

    if ($connection instanceof MySqlConnection && $connection->isMaria()) {
        $command->expectsOutputToContain($warning);
    } else {
        $command->doesntExpectOutputToContain($warning);
    }

    $command->assertSuccessful();
});
