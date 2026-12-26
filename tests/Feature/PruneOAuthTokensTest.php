<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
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

it('deletes a large backlog in batches', function (): void {
    foreach (range(1, 1100) as $number) {
        storeOAuthAccessToken("token-{$number}", 31);
    }
    DB::enableQueryLog();
    Event::fake([TransactionBeginning::class]);

    $this->artisan('instituta:prune-oauth-tokens')->assertSuccessful();

    // No surrounding transaction, so each batch commits on its own.
    Event::assertNotDispatched(TransactionBeginning::class);
    $deletes = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'delete from "oauth_access_tokens"'));
    expect(DB::table('oauth_access_tokens')->count())->toBe(0)
        ->and($deletes->map(fn (array $query): int => count($query['bindings']))->values()->all())->toBe([500, 500, 100]);
});

it('schedules the oauth token prune daily on one server', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn ($event): bool => str_contains((string) $event->command, 'instituta:prune-oauth-tokens'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *')
        ->and($events->first()->onOneServer)->toBeTrue()
        ->and($events->first()->withoutOverlapping)->toBeTrue();
});
