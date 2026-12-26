<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function storeOAuthAccessToken(string $id, int $expiredDaysAgo, bool $isRevoked = false): void
{
    DB::table('oauth_access_tokens')->insert(['id' => $id, 'client_id' => (string) Str::uuid7(), 'revoked' => $isRevoked, 'expires_at' => now()->subDays($expiredDaysAgo)]);
}

function storeOAuthRefreshToken(string $id, string $accessTokenId, int $expiredDaysAgo, bool $isRevoked = false): void
{
    DB::table('oauth_refresh_tokens')->insert(['id' => $id, 'access_token_id' => $accessTokenId, 'revoked' => $isRevoked, 'expires_at' => now()->subDays($expiredDaysAgo)]);
}

/** 1,100 expired access tokens: two full batches and a rest. */
function storeOAuthBacklog(): void
{
    $clientId = (string) Str::uuid7();

    foreach (array_chunk(range(1, 1100), 100) as $numbers) {
        DB::table('oauth_access_tokens')->insert(array_map(fn (int $number): array => [
            'id' => "token-{$number}", 'client_id' => $clientId, 'revoked' => false, 'expires_at' => now()->subDays(31),
        ], $numbers));
    }
}

it('deletes oauth rows 30 days after they expire and keeps what reuse detection needs', function (): void {
    storeOAuthAccessToken('old', 61);
    storeOAuthRefreshToken('old-refresh', 'old', 31);
    storeOAuthAccessToken('recent', 29);
    // Rotated: the refresh token is revoked, but still valid by date.
    storeOAuthAccessToken('rotated', 40, isRevoked: true);
    storeOAuthRefreshToken('rotated-refresh', 'rotated', -5, isRevoked: true);
    foreach (['old-code' => 31, 'recent-code' => 29] as $id => $days) {
        DB::table('oauth_auth_codes')->insert(['id' => $id, 'user_id' => 1, 'client_id' => (string) Str::uuid7(), 'revoked' => false, 'expires_at' => now()->subDays($days)]);
    }

    $this->artisan('instituta:prune-oauth-tokens --dry-run')
        ->expectsOutput('Would prune 1 refresh tokens, 1 access tokens, 1 authorization codes.')->assertSuccessful();
    expect(DB::table('oauth_access_tokens')->count())->toBe(3);

    $this->artisan('instituta:prune-oauth-tokens')
        ->expectsOutput('Pruned 1 refresh tokens, 1 access tokens, 1 authorization codes.')->assertSuccessful();

    expect(DB::table('oauth_access_tokens')->orderBy('id')->pluck('id')->all())->toBe(['recent', 'rotated'])
        ->and(DB::table('oauth_refresh_tokens')->pluck('id')->all())->toBe(['rotated-refresh'])
        ->and(DB::table('oauth_auth_codes')->pluck('id')->all())->toBe(['recent-code']);
});

it('keeps the tokens issued with a longer lifetime after the lifetime is lowered', function (): void {
    // Issued 100 days ago with 365 days, rotated since. The setting is back to 30.
    config(['mcp-oauth.refresh_token_ttl_days' => '30']);
    storeOAuthAccessToken('long', 100, isRevoked: true);
    storeOAuthRefreshToken('long-refresh', 'long', -265, isRevoked: true);

    $this->artisan('instituta:prune-oauth-tokens')->assertSuccessful();

    $this->assertDatabaseHas('oauth_access_tokens', ['id' => 'long']);
    $this->assertDatabaseHas('oauth_refresh_tokens', ['id' => 'long-refresh']);
});

it('deletes a large backlog in short transactions', function (): void {
    storeOAuthBacklog();
    $transactionCount = 0;
    Event::listen(TransactionBeginning::class, function () use (&$transactionCount): void {
        $transactionCount++;
    });

    $this->artisan('instituta:prune-oauth-tokens')->assertSuccessful();

    // 500, 500 and 100 rows.
    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and($transactionCount)->toBe(3);
});

it('deletes by primary key and lets another connection store a token before the deletes commit', function (): void {
    storeOAuthBacklog();
    // MySQL picks a full scan for a long id list only with some table statistics. With this little
    // memory for the range plan it always does, so a delete by id list fails here every time.
    DB::statement('SET SESSION range_optimizer_max_mem_size = 10000');
    $deletes = [];
    DB::listen(function (QueryExecuted $query) use (&$deletes): void {
        if (str_starts_with($query->sql, 'delete from `oauth_access_tokens`')) {
            $deletes[] = $query;
        }
    });
    // The test's own transaction keeps every lock of the deletes until it ends.
    $this->artisan('instituta:prune-oauth-tokens')->assertSuccessful();

    $plan = DB::selectOne("explain {$deletes[0]->sql}", $deletes[0]->bindings);
    expect($plan->type)->toBe('range')->and($plan->key)->toBe('PRIMARY');

    config(['database.connections.second' => config('database.connections.'.DB::getDefaultConnection())]);
    $second = DB::connection('second');

    try {
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $second->beginTransaction();
        $isStored = $second->table('oauth_access_tokens')->insert(['id' => 'token-5000', 'client_id' => (string) Str::uuid7(), 'revoked' => false, 'expires_at' => now()->addHour()]);
        expect($isStored)->toBeTrue();
    } finally {
        $second->rollBack();
        DB::purge('second');
        DB::statement('SET SESSION range_optimizer_max_mem_size = DEFAULT');
    }
})->skip(fn (): bool => DB::getDriverName() !== 'mysql', 'Needs the row locks and the optimizer of MySQL.');

it('schedules the oauth token prune daily on one server', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'instituta:prune-oauth-tokens'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *')
        ->and($events->first()->onOneServer)->toBeTrue()
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});
