<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\ApiKeyIssuerService;
use App\Services\Authorization\BrainGrantService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\ApiKeys\FailedAttemptLimiterService;
use Spatie\Activitylog\Models\Activity;

/**
 * @return array{org: Organisation, principal: Principal, user: User}
 */
function baselineKeyContext(RoleEnum $role = RoleEnum::Owner): array
{
    $org = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => $role,
        'max_visibility' => VisibilityEnum::Restricted]);

    return compact('org', 'principal', 'user');
}

/**
 * @param  list<string>  $scopes
 * @return array{key: ApiKey, plain: string, org: Organisation, principal: Principal, user: User}
 */
function baselineIssueKey(array $scopes = [ApiKeyScopeEnum::BrainRead->value], RoleEnum $role = RoleEnum::Owner): array
{
    $context = baselineKeyContext($role);
    $issued = app(CreateApiKeyAction::class)->execute(
        principal: $context['principal'],
        name: 'baseline',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $context['org']->id,
        role: $role,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: $scopes,
        createdBy: $context['user']);

    return [...$context, ...$issued];
}

it('issues the fleet token format and stores SHA-256 of the full token', function (): void {
    $issued = baselineIssueKey();
    $plain = $issued['plain'];
    $key = $issued['key']->refresh();

    expect($plain)->toMatch(ApiKeyIssuerService::TOKEN_PATTERN)
        ->and($key->key_prefix)->toMatch('/^ins_test_[A-Za-z0-9]{8}$/D')
        ->and($key->key_hash)->toBe(hash('sha256', $plain))
        ->and($key->key_prefix)->not->toBe(substr($plain, -8))
        ->and($key->scopes)->toBe([ApiKeyScopeEnum::BrainRead->value])
        ->and($key->token_version)->toBe(1)
        ->and($key->hash_algorithm)->toBe('sha256')
        ->and($key->credential_kind)->toBe(CredentialKindEnum::ApiKey->value);
});

it('rejects a malformed CLI principal ID before looking it up', function (): void {
    $this->expectsDatabaseQueryCount(0);

    $this->artisan('instituta:key:create', ['principal' => 'invalid-id'])
        ->expectsOutput('Principal not found.')
        ->assertFailed();
});

it('defaults CLI keys within the configured maximum and rejects later expiry', function (int $maximum, int $defaultDays): void {
    $this->freezeSecond();
    config(['instituta.mcp.api_key_max_lifetime_days' => $maximum]);
    $context = baselineKeyContext();
    $arguments = [
        'principal' => $context['principal']->id,
        '--scope-id' => $context['org']->id,
        '--name' => 'CLI key'];

    $this->artisan('instituta:key:create', $arguments)->assertSuccessful();
    expect(ApiKey::query()->sole()->expires_at?->toIso8601String())
        ->toBe(now()->addDays($defaultDays)->toIso8601String());

    $this->artisan('instituta:key:create', [
        ...$arguments,
        '--expires-at' => now()->addDays($maximum + 1)->toIso8601String()])->expectsOutput('API key expiry must be in the future and within '.$maximum.' days.')->assertFailed();
    expect(ApiKey::query()->count())->toBe(1);
})->with([[365, 90], [30, 30]]);

it('allows instance principals without giving them a brain perimeter', function (): void {
    $principal = Principal::factory()->service()->create([
        'organisation_id' => null,
        'owner_principal_id' => null]);

    expect($principal->refresh()->organisation_id)->toBeNull()
        ->and(app(BrainGrantService::class)->availableFor($principal))->toBeEmpty();
});

it('passes both live package checks against the fresh product schema', function (): void {
    $this->artisan('access:check')->assertSuccessful();
    $this->artisan('api-keys:check')->assertSuccessful();
});

it('refuses a token with a trailing newline at the validation boundary', function (): void {
    $issued = baselineIssueKey();
    $issuer = app(ApiKeyIssuerService::class);
    $withNewline = $issued['plain']."\n";

    expect(preg_match(ApiKeyIssuerService::TOKEN_PATTERN, $withNewline))->toBe(0)
        ->and($issuer->publicPartFromToken($withNewline))->toBeNull()
        ->and($issuer->findByPlainSecret($withNewline))->toBeNull();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$withNewline])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'unauthenticated');
});

it('never writes the plaintext into the activity log or model attributes', function (): void {
    $issued = baselineIssueKey();
    $plain = $issued['plain'];
    $key = $issued['key']->fresh();

    expect($key->getAttributes())->not->toHaveKey('plain')
        ->and(json_encode($key->getAttributes()))->not->toContain($plain);

    $activities = Activity::query()
        ->where('log_name', 'api-keys')
        ->where('subject_id', $key->id)
        ->get();

    expect($activities)->not->toBeEmpty();

    foreach ($activities as $activity) {
        expect(json_encode($activity->properties->toArray()))->not->toContain($plain)
            ->and((string) $activity->description)->not->toContain($plain);
    }
});

it('refuses expired, revoked and unknown keys with RFC 6750 invalid_token', function (): void {
    $expired = baselineIssueKey();
    $expired['key']->forceFill(['expires_at' => now()->subMinute()])->save();

    $revoked = baselineIssueKey();
    app(RevokeApiKeyAction::class)->execute($revoked['key']);

    foreach ([
        [$expired['plain'], 'expired'],
        [$revoked['plain'], 'revoked'],
        ['ins_test_deadbeef'.str_repeat('a', 32), 'unknown']] as [$token, $label]) {
        $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$token])
            ->assertUnauthorized()
            ->assertJsonPath('error', 'unauthenticated')
            ->assertHeader('WWW-Authenticate', 'Bearer error="invalid_token"');
    }
});

it('refuses an empty scope list and a missing brain:read with insufficient_scope', function (): void {
    $context = baselineKeyContext();

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $context['principal'],
        name: 'empty',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $context['org']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: []))->toThrow(InvalidArgumentException::class, 'API key scopes must not be empty.');

    $issued = baselineIssueKey([ApiKeyScopeEnum::BrainRead->value]);
    $issued['key']->forceFill(['scopes' => []])->save();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertForbidden()
        ->assertJsonPath('error', 'ability_missing')
        ->assertJsonPath('scope', 'brain:read')
        ->assertHeader('WWW-Authenticate', 'Bearer error="insufficient_scope"');
});

it('lets brain:write satisfy brain:read and refuses write when only read is held', function (): void {
    $writeKey = baselineIssueKey([ApiKeyScopeEnum::BrainWrite->value]);
    expect($writeKey['key']->scopes)->toBe([ApiKeyScopeEnum::BrainWrite->value])
        ->and($writeKey['key']->hasScope(ApiKeyScopeEnum::BrainRead))->toBeTrue()
        ->and($writeKey['key']->hasScope(ApiKeyScopeEnum::BrainWrite))->toBeTrue();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$writeKey['plain']])
        ->assertOk();

    $readKey = baselineIssueKey([ApiKeyScopeEnum::BrainRead->value]);
    expect($readKey['key']->hasScope(ApiKeyScopeEnum::BrainWrite))->toBeFalse();
});

it('keeps the previous secret working inside the grace window and not after', function (): void {
    $issued = baselineIssueKey();
    $oldPlain = $issued['plain'];

    $rotated = app(RotateApiKeyAction::class)->execute($issued['key'], $issued['user']);
    $newPlain = $rotated['plain'];

    expect($rotated['key']->previous_key_prefix)->toBe($issued['key']->key_prefix)
        ->and($rotated['key']->last_rotated_at)->not->toBeNull();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$oldPlain])->assertOk();
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$newPlain])->assertOk();

    $rotated['key']->forceFill(['previous_key_valid_until' => now()->subSecond()])->save();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$oldPlain])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'unauthenticated');
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$newPlain])->assertOk();
});

it('clears the grace window on revoke so the previous secret dies immediately', function (): void {
    $issued = baselineIssueKey();
    $rotated = app(RotateApiKeyAction::class)->execute($issued['key'], $issued['user']);
    $oldPlain = $issued['plain'];

    app(RevokeApiKeyAction::class)->execute($rotated['key'], $issued['user']);

    expect($rotated['key']->fresh()->previous_key_prefix)->toBeNull()
        ->and($rotated['key']->fresh()->previous_key_hash)->toBeNull()
        ->and($rotated['key']->fresh()->previous_key_valid_until)->toBeNull();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$oldPlain])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'unauthenticated');
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$rotated['plain']])
        ->assertUnauthorized()
        ->assertJsonPath('error', 'unauthenticated');
});

it('refuses API-key auth for key management and does not establish a web session', function (): void {
    $issued = baselineIssueKey();

    $this->postJson('/settings/api-keys', [
        'name' => 'minted-by-key',
        'principal' => 'me',
        'role' => 'owner',
        'max_visibility' => 'restricted'], ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertUnauthorized();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertOk();

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses brain:write on a guest principal', function (): void {
    expect(fn () => baselineIssueKey([ApiKeyScopeEnum::BrainWrite->value], RoleEnum::Guest))
        ->toThrow(InvalidArgumentException::class);
});

it('enforces rate_limit_per_minute and records last_used_ip', function (): void {
    $this->freezeSecond();
    $issued = baselineIssueKey();
    $issued['key']->forceFill(['rate_limit_per_minute' => 1])->save();
    RateLimiter::clear('api-key:'.$issued['key']->id);

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertOk();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertStatus(429)
        ->assertExactJson(['message' => 'API key rate limit exceeded.', 'error' => 'rate_limited'])
        ->assertHeader('Retry-After', '60')
        ->assertHeader('RateLimit-Policy', '"api-key";q=1;w=60')
        ->assertHeader('RateLimit', '"api-key";a=0;w=60');

    expect($issued['key']->fresh()->last_used_ip)->not->toBeNull()
        ->and($issued['key']->fresh()->last_used_at)->not->toBeNull();
});

it('refuses an address outside the IP allowlist', function (): void {
    $issued = baselineIssueKey();
    $issued['key']->forceFill(['ip_allowlist' => ['203.0.113.10']])->save();

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertUnauthorized();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertOk();
});

it('refuses every secret of a key from outside its IP allowlist the same way, whatever became of it', function (): void {
    config(['api-keys.failed_attempts_per_minute' => 100]);
    $issued = baselineIssueKey();
    $firstPlain = $issued['plain'];
    $headers = static fn (string $plain): array => ['Authorization' => 'Bearer '.$plain];
    $rotated = app(RotateApiKeyAction::class)->execute($issued['key'], $issued['user']);
    $key = $rotated['key'];
    $key->forceFill(['ip_allowlist' => ['203.0.113.10']])->save();
    $wrongSecret = $key->key_prefix.str_repeat('x', 32);
    $outsideAnswers = [];
    $refuseOutside = function (string $plain) use ($headers, &$outsideAnswers): void {
        $outsideAnswers[] = $this->getJson('/api/v1/scopes', $headers($plain))->assertUnauthorized()->assertJsonPath('message', 'The API key is not valid.')->json();
    };

    // The previous secret in its grace, after it, once a second rotation replaced it and once a
    // revocation cleared it; a secret the key never had.
    $refuseOutside($firstPlain);
    $key->forceFill(['previous_key_valid_until' => now()->subSecond()])->save();
    $refuseOutside($firstPlain);
    $secondPlain = $rotated['plain'];
    $key = app(RotateApiKeyAction::class)->execute($key->refresh(), $issued['user'])['key'];
    $refuseOutside($firstPlain);
    $refuseOutside($wrongSecret);
    app(RevokeApiKeyAction::class)->execute($key->refresh(), $issued['user']);
    $refuseOutside($firstPlain);
    $refuseOutside($secondPlain);

    expect(array_unique(array_map('json_encode', $outsideAnswers)))->toHaveCount(1)
        // Every refusal counts as a failed attempt.
        ->and(RateLimiter::attempts((string) app(FailedAttemptLimiterService::class)->bucketKey('127.0.0.1')))->toBe(6);

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->getJson('/api/v1/scopes', $headers($firstPlain))
        ->assertUnauthorized();
});

it('looks keys up by key_prefix without scanning hashes', function (): void {
    $issuer = app(ApiKeyIssuerService::class);
    $secret = $issuer->makeSecret();
    $other = $issuer->makeSecret();

    expect($secret['key_prefix'])->not->toBe($other['key_prefix'])
        ->and($issuer->publicPartFromToken($secret['plain']))->toBe($secret['key_prefix'])
        ->and($issuer->publicPartFromToken('not-a-token'))->toBeNull();
});
