<?php

declare(strict_types=1);

use App\Services\ActivitySealingService;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(WithConsoleEvents::class);

beforeEach(function (): void {
    useSharedLockStore();
    $this->organisationId = (string) Str::uuid7();
});

/** What the release before laravel-audit inserts: an organisation, but no chain. */
function previousReleaseWrites(string $organisationId, string $description): void
{
    DB::table('activity_log')->insert([
        'public_id' => (string) Str::uuid7(), 'log_name' => null, 'description' => $description, 'properties' => '{"email":"person@example.com"}',
        'organisation_id' => $organisationId, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
    ]);
}

it('starts sealing a day after the scheduler of this release first runs', function (): void {
    $sealing = app(ActivitySealingService::class);

    expect($sealing->isDue())->toBeFalse();
    $this->travel(23)->hours();
    expect($sealing->isDue())->toBeFalse();
    $this->travel(2)->hours();
    expect($sealing->isDue())->toBeTrue();
});

it('seals rows of the previous release in the chain of their organisation, during the switch and after a rollback', function (): void {
    activity('default')->log('new release');
    previousReleaseWrites($this->organisationId, 'during the switch');
    // A direct edit by the old account erasure is harmless before the first seal.
    DB::table('activity_log')->where('description', 'during the switch')->update(['properties' => '[]']);
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();

    previousReleaseWrites($this->organisationId, 'after a rollback');
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();

    $rows = DB::table('activity_log')->where('organisation_id', $this->organisationId)->orderBy('id')->get();
    expect($rows->pluck('chain_key')->all())->toBe([$this->organisationId, $this->organisationId])
        ->and($rows->pluck('chain_position')->map(intval(...))->all())->toBe([1, 2])
        ->and($rows->pluck('log_name')->all())->toBe(['default', 'default']);
});

it('reports an account erased by the previous release after sealing', function (): void {
    previousReleaseWrites($this->organisationId, 'sealed');
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();

    DB::table('activity_log')->where('description', 'sealed')->update(['properties' => '[]']);

    $this->artisan('audit:verify')->assertFailed();
});
