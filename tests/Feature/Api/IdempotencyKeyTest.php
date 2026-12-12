<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Services\PersonalDataExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Qiick\HttpBasics\Idempotency\IdempotencyRecord;

/**
 * Idempotency-Key on the retryable REST creates (#379), through qiick/laravel-http-basics.
 */
const IDEMPOTENCY_TEST_KEY = '0b9c7d1e-4f3a-4c2b-9a8e-1f2d3c4b5a6e';

/**
 * @return array{organisation: Organisation, principal: Principal, headers: array<string, string>}
 */
function idempotencyWriteKey(?Organisation $organisation = null): array
{
    $organisation ??= Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $created = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'idempotency',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    );

    return ['organisation' => $organisation, 'principal' => $principal, 'headers' => ['Authorization' => 'Bearer '.$created['plain']]];
}

/**
 * @param  array<string, string>  $headers
 */
function proposeWithIdempotencyKey(array $headers, string $title = 'Idempotent rule', string $key = IDEMPOTENCY_TEST_KEY): TestResponse
{
    return test()->postJson('/api/v1/proposals', [
        'action' => 'create',
        'stable_key' => 'rules/idempotent',
        'title' => $title,
        'path' => 'rules/idempotent.md',
        'area' => 'rules',
        'body' => '# Idempotent',
    ], [...$headers, 'Idempotency-Key' => $key]);
}

it('replays the stored response for the same key and request without creating a second proposal', function (): void {
    $writer = idempotencyWriteKey();

    $first = proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    $retry = proposeWithIdempotencyKey($writer['headers'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($retry->json('id'))->toBe($first->json('id'))
        ->and(Proposal::query()->count())->toBe(1);
});

it('accepts the key as an RFC 9651 String, the same key as its bare form', function (): void {
    $writer = idempotencyWriteKey();

    proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    proposeWithIdempotencyKey($writer['headers'], key: '"'.IDEMPOTENCY_TEST_KEY.'"')->assertHeader('Idempotent-Replayed', 'true');

    expect(Proposal::query()->count())->toBe(1);
});

it('refuses the same key with a different request with 422', function (): void {
    $writer = idempotencyWriteKey();

    proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    proposeWithIdempotencyKey($writer['headers'], 'Another title')
        ->assertUnprocessable()
        ->assertJsonPath('error', 'idempotency_payload_mismatch');

    expect(Proposal::query()->count())->toBe(1);
});

it('answers 409 with Retry-After while the first request with the key is still running', function (): void {
    $writer = idempotencyWriteKey();
    $retry = null;

    // The retry arrives while the first request is inside its handler.
    Proposal::created(function () use ($writer, &$retry): void {
        $retry ??= proposeWithIdempotencyKey($writer['headers']);
    });

    proposeWithIdempotencyKey($writer['headers'])->assertCreated();

    expect($retry)->not->toBeNull();
    $retry->assertConflict()
        ->assertJsonPath('error', 'idempotency_in_progress')
        ->assertHeader('Retry-After');
    expect(Proposal::query()->count())->toBe(1);
});

it('never replays one API key\'s response to another key that sends the same key and request', function (): void {
    $first = idempotencyWriteKey();
    // Same organisation: only the API key separates the two records.
    $second = idempotencyWriteKey($first['organisation']);

    $firstId = proposeWithIdempotencyKey($first['headers'])->assertCreated()->json('id');
    $other = proposeWithIdempotencyKey($second['headers'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect($other->json('id'))->not->toBe($firstId)
        ->and(Proposal::query()->count())->toBe(2);
});

it('refuses a malformed key before the handler runs', function (): void {
    $writer = idempotencyWriteKey();

    proposeWithIdempotencyKey($writer['headers'], key: 'not-a-uuid')
        ->assertBadRequest()
        ->assertJsonPath('error', 'idempotency_key_invalid');

    expect(Proposal::query()->count())->toBe(0);
});

it('replays a gap report instead of filing it twice', function (): void {
    $writer = idempotencyWriteKey();
    $send = fn (): TestResponse => test()->postJson('/api/v1/gaps', [
        'kind' => 'missing',
        'summary' => 'No rule for PR size',
    ], [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY]);

    $firstId = $send()->assertCreated()->json('id');

    expect($send()->assertCreated()->assertHeader('Idempotent-Replayed', 'true')->json('id'))->toBe($firstId)
        ->and(GapReport::query()->count())->toBe(1);
});

it('erases the records of a deleted user\'s API keys', function (): void {
    $writer = idempotencyWriteKey();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated();

    expect(DB::table(IdempotencyRecord::TABLE_NAME)->count())->toBe(1);

    app(DeleteUserAction::class)->execute($writer['principal']->user);

    // A detached tombstone without personal data may stay until expiry; nothing names the key.
    expect(DB::table(IdempotencyRecord::TABLE_NAME)->whereNotNull('credential_public_id')->count())->toBe(0);
});

it('exports the records of the person\'s API keys', function (): void {
    $writer = idempotencyWriteKey();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated();

    $stores = app(PersonalDataExportService::class)->export($writer['principal']->user, 'cli')['packages']['qiick/laravel-http-basics'];

    expect(collect($stores)->sum(fn (array $store): int => count($store['rows'])))->toBe(1);
});
