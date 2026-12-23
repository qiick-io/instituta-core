<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\ApiKeyIssuerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;

const REFUSED_API_KEY = ['message' => 'The API key is not valid.', 'error' => 'unauthenticated'];

/**
 * @return array{key: ApiKey, plain: string}
 */
function allowlistKey(): array
{
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    return app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'allowlist',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Member,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value],
    );
}

function storeRawAllowlist(ApiKey $key, ?string $stored): void
{
    DB::table('api_keys')->where('id', $key->id)->update(['ip_allowlist' => $stored]);
}

/** The JSON column type of MySQL and PostgreSQL refuses this text; SQLite stores it. */
function skipUnlessTextJsonColumn(): void
{
    if (DB::getDriverName() !== 'sqlite') {
        test()->markTestSkipped('This database refuses invalid JSON.');
    }
}

it('refuses a key whose stored allowlist does not decode to a list', function (string $stored): void {
    if (! json_validate($stored)) {
        skipUnlessTextJsonColumn();
    }

    Exceptions::fake();
    $issued = allowlistKey();
    storeRawAllowlist($issued['key'], $stored);

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertUnauthorized()
        ->assertExactJson(REFUSED_API_KEY);
    Exceptions::assertReported(UnexpectedValueException::class);

    putenv('INSTITUTA_API_KEY='.$issued['plain']);
    try {
        expect(app(ApiKeyIssuerService::class)->verifiedConsoleCredential())->toBeNull();
    } finally {
        putenv('INSTITUTA_API_KEY');
    }
})->with(['truncated' => '["203.0.113.5"', 'empty text' => '', 'json null' => 'null', 'object' => '{}', 'string' => '"203.0.113.5"']);

it('accepts a key stored without an allowlist', function (?string $stored): void {
    $issued = allowlistKey();
    storeRawAllowlist($issued['key'], $stored);

    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])->assertOk();

    putenv('INSTITUTA_API_KEY='.$issued['plain']);
    try {
        expect(app(ApiKeyIssuerService::class)->verifiedConsoleCredential()?->id)->toBe($issued['key']->id);
    } finally {
        putenv('INSTITUTA_API_KEY');
    }
})->with(['sql null' => null, 'empty list' => '[]']);

it('matches a stored allowlist against the client address', function (string $clientIp, array $allowlist, bool $isAllowed): void {
    $issued = allowlistKey();
    storeRawAllowlist($issued['key'], json_encode($allowlist, JSON_THROW_ON_ERROR));

    $this->withServerVariables(['REMOTE_ADDR' => $clientIp])
        ->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])
        ->assertStatus($isAllowed ? 200 : 401);
})->with([
    'mapped entry, ipv4 client' => ['203.0.113.5', ['::ffff:203.0.113.5'], true],
    'mapped entry in hex, ipv4 client' => ['203.0.113.5', ['::ffff:cb00:7105'], true],
    'mapped /120, ipv4 client inside' => ['203.0.113.77', ['::ffff:203.0.113.0/120'], true],
    'mapped /120, ipv4 client outside' => ['198.51.100.7', ['::ffff:203.0.113.0/120'], false],
    'mapped entry, other ipv4 client' => ['203.0.113.6', ['::ffff:203.0.113.5'], false],
    'mapped client, ipv4 entry' => ['::ffff:203.0.113.5', ['203.0.113.5'], true],
    // The whole mapped block must not become IPv4 /0, also next to a matching entry.
    'mapped /96, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/96'], false],
    'mapped /96 with an address, ipv4 client' => ['203.0.113.5', ['::ffff:203.0.113.5/96'], false],
    'mapped /96, mapped client' => ['::ffff:203.0.113.5', ['::ffff:0:0/96'], false],
    'mapped /96 beside a match' => ['203.0.113.5', ['203.0.113.5', '::ffff:0:0/96'], false],
    'mapped /97, ipv4 client in that half' => ['10.0.0.1', ['::ffff:0:0/97'], true],
    'native ipv6 /96' => ['2001:db8::1', ['2001:db8::/96'], true],
    'mapped /80, ipv4 client' => ['203.0.113.5', ['::ffff:0:0/80'], false],
    'ipv4-compatible entry, ipv4 client' => ['203.0.113.5', ['::203.0.113.5'], false],
    'plain ipv4 cidr' => ['203.0.113.5', ['203.0.113.0/24'], true],
    'plain ipv6 miss' => ['2001:db9::1', ['2001:db8::/32'], false],
]);

it('gives the same refusal for another organisation, a wrong secret and a blocked address', function (): void {
    $issued = allowlistKey();
    $headers = ['Authorization' => 'Bearer '.$issued['plain']];
    $wrongSecret = ['Authorization' => 'Bearer '.$issued['key']->key_prefix.str_repeat('x', 32)];
    $otherOrganisation = ['X-Instituta-Organisation' => (string) Str::uuid()];

    $this->getJson('/api/v1/scopes', $headers + ['X-Instituta-Organisation' => (string) $issued['key']->organisation_id])->assertOk();

    $this->getJson('/api/v1/scopes', $headers + $otherOrganisation)->assertUnauthorized()->assertExactJson(REFUSED_API_KEY);
    $this->getJson('/api/v1/scopes', $wrongSecret + $otherOrganisation)->assertUnauthorized()->assertExactJson(REFUSED_API_KEY);
    $this->getJson('/api/v1/scopes', $wrongSecret)->assertUnauthorized()->assertExactJson(REFUSED_API_KEY);

    storeRawAllowlist($issued['key'], '["203.0.113.5"]');
    $this->getJson('/api/v1/scopes', $headers)->assertUnauthorized()->assertExactJson(REFUSED_API_KEY);
});
