<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\RemoveSourceAction;
use App\Actions\ReportGapAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Data\IdempotencyKeyData;
use App\Data\ReportGapData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\BrainRequestScopeService;
use App\Services\ClientErasureService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\PrincipalLifecycleService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Symfony\Component\HttpFoundation\Response;

/**
 * Idempotency-Key on the retryable REST creates (#379): the key lives on the row the create inserts.
 */
const IDEMPOTENCY_TEST_KEY = '0b9c7d1e-4f3a-4c2b-9a8e-1f2d3c4b5a6e';

/**
 * @return array{organisation: Organisation, principal: Principal, key: ApiKey, headers: array<string, string>}
 */
function idempotencyWriteKey(?Organisation $organisation = null, ?Principal $principal = null): array
{
    $organisation ??= $principal?->organisation ?? Organisation::factory()->create();
    app(ProvisionNativeSourceAction::class)->execute($organisation);
    $principal ??= Principal::factory()->create(['organisation_id' => $organisation->id]);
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

    return ['organisation' => $organisation, 'principal' => $principal, 'key' => $created['key'], 'headers' => ['Authorization' => 'Bearer '.$created['plain']]];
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

/**
 * @param  array<string, string>  $headers
 * @param  list<array{item: string}>  $related
 */
function reportGapWithIdempotencyKey(array $headers, array $related = []): TestResponse
{
    return test()->postJson('/api/v1/gaps', [
        'kind' => 'missing',
        'summary' => 'No rule for PR size',
        'related' => $related,
    ], [...$headers, 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY]);
}

/**
 * The key's access ceiling now covers only the decisions area: rules items and proposals leave its perimeter.
 *
 * @param  array{organisation: Organisation, key: ApiKey, headers: array<string, string>}  $writer
 */
function narrowIdempotencyKeyToDecisions(array $writer): void
{
    $ceiling = Principal::query()->findOrFail($writer['key']->ceiling_principal_id);
    $organisationId = $writer['organisation']->id;
    $grant = app(BrainGrantService::class)->directScopeGrant($ceiling, ScopeTypeEnum::Organisation, $organisationId);
    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteBrainGrantAction::class)->execute(
        GrantSubjectEnum::Principal, $ceiling->id, $organisationId,
        new BrainGrantData($organisationId, ScopeTypeEnum::Organisation, RoleEnum::Owner, VisibilityEnum::Restricted, ['decisions'], [], null, $grant?->publicId),
        isProvisioning: true,
    ));
}

it('replays a retried proposal instead of opening a second one', function (): void {
    $writer = idempotencyWriteKey();

    $first = proposeWithIdempotencyKey($writer['headers'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    $retry = proposeWithIdempotencyKey($writer['headers'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect($retry->json('id'))->toBe($first->json('id'))
        ->and(Proposal::query()->count())->toBe(1);
});

it('accepts the key as an RFC 9651 String, the same key as its bare form', function (): void {
    $writer = idempotencyWriteKey();

    proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    proposeWithIdempotencyKey($writer['headers'], key: '"'.strtoupper(IDEMPOTENCY_TEST_KEY).'"')->assertHeader('Idempotent-Replayed', 'true');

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

it('compares the exact body bytes, so a re-encoded body is a different request', function (): void {
    $writer = idempotencyWriteKey();
    $send = fn (string $body): TestResponse => test()->call('POST', '/api/v1/gaps', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_AUTHORIZATION' => $writer['headers']['Authorization'],
        'HTTP_IDEMPOTENCY_KEY' => IDEMPOTENCY_TEST_KEY,
    ], content: $body);

    $send('{"kind":"missing","summary":"12345678901234567890123"}')->assertCreated();
    $send('{"summary":"12345678901234567890123","kind":"missing"}')
        ->assertUnprocessable()
        ->assertJsonPath('error', 'idempotency_payload_mismatch');

    expect(GapReport::query()->count())->toBe(1);
});

it('treats a field sent in the query string as part of the request', function (): void {
    $writer = idempotencyWriteKey();
    $body = ['kind' => 'missing', 'summary' => 'No rule for PR size'];
    $headers = [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY];

    test()->postJson('/api/v1/gaps', $body, $headers)->assertCreated();
    // Laravel fills a field the JSON body omits from the query string.
    test()->postJson('/api/v1/gaps?question=Changed+question', $body, $headers)
        ->assertUnprocessable()
        ->assertJsonPath('error', 'idempotency_payload_mismatch');

    expect(GapReport::query()->count())->toBe(1);
});

it('answers 409 with Retry-After while a request with the key is still running', function (): void {
    $writer = idempotencyWriteKey();
    $lock = Cache::lock('idempotency:'.$writer['key']->id.':'.IDEMPOTENCY_TEST_KEY, IdempotencyKeyService::LOCK_SECONDS);
    $lock->get();

    proposeWithIdempotencyKey($writer['headers'])
        ->assertConflict()
        ->assertJsonPath('error', 'idempotency_in_progress')
        ->assertHeader('Retry-After', (string) IdempotencyKeyService::LOCK_SECONDS);

    $lock->release();
    expect(Proposal::query()->count())->toBe(0);
});

it('never replays one API key\'s result to another key that sends the same key and request', function (): void {
    $first = idempotencyWriteKey();
    // Same organisation: only the API key separates the two rows.
    $second = idempotencyWriteKey($first['organisation']);

    $firstId = proposeWithIdempotencyKey($first['headers'])->assertCreated()->json('id');
    $other = proposeWithIdempotencyKey($second['headers'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');

    expect($other->json('id'))->not->toBe($firstId)
        ->and(Proposal::query()->count())->toBe(2);
});

it('refuses a malformed key before anything runs', function (): void {
    $writer = idempotencyWriteKey();

    proposeWithIdempotencyKey($writer['headers'], key: 'not-a-uuid')
        ->assertBadRequest()
        ->assertJsonPath('error', 'idempotency_key_invalid');

    expect(Proposal::query()->count())->toBe(0);
});

it('keeps no record of a refused request, so the key stays free', function (): void {
    $writer = idempotencyWriteKey();

    test()->postJson('/api/v1/proposals', ['action' => 'create'], [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY])
        ->assertUnprocessable();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
});

it('replays a create whose response failed after its commit, without creating it again', function (): void {
    $writer = idempotencyWriteKey();
    $hasFailed = false;
    Proposal::created(function () use (&$hasFailed): void {
        DB::afterCommit(function () use (&$hasFailed): void {
            if (! $hasFailed) {
                $hasFailed = true;

                throw new RuntimeException('Connection lost after the commit.');
            }
        });
    });

    proposeWithIdempotencyKey($writer['headers'])->assertServerError();
    $retry = proposeWithIdempotencyKey($writer['headers'])->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    expect(Proposal::query()->count())->toBe(1)
        ->and($retry->json('id'))->toBe(Proposal::query()->value('id'));
});

it('refuses to replay a proposal that has left the key\'s perimeter', function (): void {
    $writer = idempotencyWriteKey();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated();

    narrowIdempotencyKeyToDecisions($writer);

    proposeWithIdempotencyKey($writer['headers'])->assertNotFound()->assertJsonMissing(['title' => 'Idempotent rule']);
    expect(Proposal::query()->count())->toBe(1);
});

it('replays a gap report, and refuses the replay once a related item left the perimeter', function (): void {
    $writer = idempotencyWriteKey();
    $source = Source::factory()->create(['organisation_id' => $writer['organisation']->id]);
    $item = Item::factory()->create(['source_id' => $source->id, 'area' => 'rules', 'title' => 'PR size rule']);

    $firstId = reportGapWithIdempotencyKey($writer['headers'], [['item' => $item->id]])
        ->assertCreated()
        ->assertJsonPath('related.0.title', 'PR size rule')
        ->json('id');
    reportGapWithIdempotencyKey($writer['headers'], [['item' => $item->id]])
        ->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertJsonPath('id', $firstId);

    narrowIdempotencyKeyToDecisions($writer);

    reportGapWithIdempotencyKey($writer['headers'], [['item' => $item->id]])
        ->assertUnprocessable()
        ->assertJsonPath('error', 'not_found')
        ->assertDontSee('PR size rule');
    expect(GapReport::query()->count())->toBe(1);
});

it('refuses to replay an update once its backing item is gone, as a new update would be refused', function (): void {
    $writer = idempotencyWriteKey();
    $source = Source::factory()->create(['organisation_id' => $writer['organisation']->id]);
    $item = Item::factory()->create(['source_id' => $source->id, 'area' => 'rules', 'path' => 'rules/backed.md', 'stable_key' => 'rules/backed']);
    $send = fn (): TestResponse => test()->postJson('/api/v1/proposals', [
        'action' => 'update',
        'stable_key' => 'rules/backed',
        'title' => 'Backed rule',
        'path' => 'rules/backed.md',
        'area' => 'rules',
        'body' => '# Backed',
        'base_content_hash' => $item->content_hash,
    ], [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY]);

    $send()->assertCreated();
    $send()->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

    $item->delete();

    $send()->assertUnprocessable()->assertJsonPath('error', 'not_found')->assertDontSee('rules/backed.md');
    expect(Proposal::query()->count())->toBe(1);
});

it('clears the Idempotency-Key of a revoked or deleted API key', function (): void {
    $writer = idempotencyWriteKey();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    reportGapWithIdempotencyKey($writer['headers'])->assertCreated();

    app(RevokeApiKeyAction::class)->execute($writer['key']);

    expect(Proposal::query()->whereNotNull('idempotency_key')->count())->toBe(0)
        ->and(Proposal::query()->whereNotNull('idempotency_fingerprint')->count())->toBe(0)
        ->and(GapReport::query()->whereNotNull('idempotency_key')->count())->toBe(0);

    $other = idempotencyWriteKey();
    reportGapWithIdempotencyKey($other['headers'])->assertCreated();
    $other['key']->delete();

    expect(GapReport::query()->whereNotNull('idempotency_key')->count())->toBe(0);
});

it('clears the Idempotency-Keys of a deleted person\'s keys and of the agents they own', function (): void {
    $person = idempotencyWriteKey();
    $agent = Principal::factory()->agent()->create([
        'organisation_id' => $person['organisation']->id,
        'owner_principal_id' => $person['principal']->id,
    ]);
    $agentWriter = idempotencyWriteKey(principal: $agent);
    proposeWithIdempotencyKey($person['headers'])->assertCreated();
    reportGapWithIdempotencyKey($agentWriter['headers'])->assertCreated();

    app(DeleteUserAction::class)->execute($person['principal']->user);

    expect(Proposal::query()->whereNotNull('idempotency_key')->count())->toBe(0)
        ->and(GapReport::query()->whereNotNull('idempotency_key')->count())->toBe(0)
        ->and(GapReport::query()->whereNotNull('idempotency_fingerprint')->count())->toBe(0);
});

it('compares the raw query string, so a reordered query is a different request', function (): void {
    $writer = idempotencyWriteKey();
    $body = ['kind' => 'missing', 'summary' => 'No rule for PR size'];
    $headers = [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY];

    test()->postJson('/api/v1/gaps?question=Q&note=1', $body, $headers)->assertCreated();
    test()->postJson('/api/v1/gaps?note=1&question=Q', $body, $headers)
        ->assertUnprocessable()
        ->assertJsonPath('error', 'idempotency_payload_mismatch');
});

it('refuses to replay an update once its source is removed, even if another source has an item with that stable key', function (): void {
    $writer = idempotencyWriteKey();
    $source = Source::factory()->create(['organisation_id' => $writer['organisation']->id]);
    $item = Item::factory()->create(['source_id' => $source->id, 'area' => 'rules', 'path' => 'rules/backed.md', 'stable_key' => 'rules/backed']);
    $send = fn (): TestResponse => test()->postJson('/api/v1/proposals', [
        'action' => 'update',
        'stable_key' => 'rules/backed',
        'title' => 'Backed rule',
        'path' => 'rules/backed.md',
        'area' => 'rules',
        'body' => '# Backed',
        'base_content_hash' => $item->content_hash,
    ], [...$writer['headers'], 'Idempotency-Key' => IDEMPOTENCY_TEST_KEY]);
    $send()->assertCreated();

    $other = Source::factory()->create(['organisation_id' => $writer['organisation']->id]);
    Item::factory()->create(['source_id' => $other->id, 'area' => 'rules', 'path' => 'rules/backed.md', 'stable_key' => 'rules/backed']);
    app(RemoveSourceAction::class)->execute($source);

    $send()->assertUnprocessable()->assertJsonPath('error', 'not_found');
});

it('clears the Idempotency-Keys of agents owned at any depth when their owner is erased or deactivated', function (string $how): void {
    $person = idempotencyWriteKey();
    $agent = Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $person['principal']->id]);
    $subAgent = Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $agent->id]);
    reportGapWithIdempotencyKey(idempotencyWriteKey(principal: $subAgent)['headers'])->assertCreated();

    $how === 'erased'
        ? app(DeleteUserAction::class)->execute($person['principal']->user)
        : app(PrincipalLifecycleService::class)->deactivate($person['principal']);

    expect(GapReport::query()->whereNotNull('idempotency_key')->count())->toBe(0)
        ->and(GapReport::query()->whereNotNull('idempotency_fingerprint')->count())->toBe(0);
})->with(['erased', 'deactivated']);

it('finishes an interrupted cleanup when the revocation is retried', function (): void {
    $writer = idempotencyWriteKey();
    proposeWithIdempotencyKey($writer['headers'])->assertCreated();
    // The key was revoked, but the cleanup never ran.
    $writer['key']->forceFill(['revoked_at' => now()])->save();

    app(RevokeApiKeyAction::class)->execute($writer['key']);

    expect(Proposal::query()->whereNotNull('idempotency_key')->count())->toBe(0);
});

/**
 * A gap report from a request that passed authentication before the credential was shut down.
 *
 * @param  array{organisation: Organisation, principal: Principal, key: ApiKey, headers: array<string, string>}  $writer
 */
function reportGapAfterAuthentication(array $writer, Closure $shutDown): ?Response
{
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($writer['key']);
    $shutDown();

    try {
        app(ReportGapAction::class)->execute($perimeter, $writer['key'], new ReportGapData(GapReportKindEnum::Missing, 'No rule'), 'api', new IdempotencyKeyData(IDEMPOTENCY_TEST_KEY, str_repeat('a', 64)));
    } catch (HttpResponseException $exception) {
        return $exception->getResponse();
    }

    return null;
}

it('refuses a keyed create whose key was revoked after authentication, and writes nothing', function (): void {
    $writer = idempotencyWriteKey();

    $response = reportGapAfterAuthentication($writer, fn () => app(RevokeApiKeyAction::class)->execute($writer['key']));

    expect($response?->getStatusCode())->toBe(401)
        ->and(json_decode((string) $response?->getContent(), true)['error'] ?? null)->toBe('unauthenticated')
        ->and(GapReport::query()->count())->toBe(0);
});

it('refuses a keyed create once an owner up the key\'s principal chain is deactivated', function (): void {
    $person = idempotencyWriteKey();
    $agent = Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $person['principal']->id]);
    $writer = idempotencyWriteKey(principal: $agent);

    // Only the owner row changes: the key itself is still unrevoked.
    $response = reportGapAfterAuthentication($writer, fn () => $person['principal']->forceFill(['deactivated_at' => now()])->save());

    expect($response?->getStatusCode())->toBe(401)
        ->and(GapReport::query()->count())->toBe(0);
});

it('clears the binding of a keyed create that committed before the revocation took the key lock', function (): void {
    $writer = idempotencyWriteKey();
    // The revocation arrives while the create holds the key row lock; it runs once the create's row exists.
    GapReport::created(fn () => app(RevokeApiKeyAction::class)->execute($writer['key']));

    reportGapWithIdempotencyKey($writer['headers'])->assertCreated();

    expect(GapReport::query()->count())->toBe(1)
        ->and(GapReport::query()->whereNotNull('idempotency_key')->count())->toBe(0)
        ->and($writer['key']->refresh()->revoked_at)->not->toBeNull();
});

/**
 * The credential locks a callback takes, in order: 1 the super-admin mutex, 2 principal rows,
 * 3 API key rows (the shapes CredentialLockService and AccessAuthorityLockService issue).
 *
 * @return list<int>
 */
function credentialLockSequence(Closure $callback): array
{
    $sequence = [];
    DB::listen(function (QueryExecuted $query) use (&$sequence): void {
        $rank = match (true) {
            str_contains($query->sql, '"access_locks"') && str_starts_with($query->sql, 'select') => 1,
            preg_match('/^select "principals"\.\* from "principals" where "id" in \(.*\) order by "id" asc/', $query->sql) === 1 => 2,
            preg_match('/^select "api_keys"\.\* from "api_keys" where "id" in \(.*\) order by "id" asc/', $query->sql) === 1 => 3,
            default => null,
        };

        if ($rank !== null) {
            $sequence[] = $rank;
        }
    });

    try {
        $callback();
    } catch (Throwable) {
        // Only the locks taken matter here.
    }

    return $sequence;
}

it('takes the mutex, then principals, then keys, on every path that touches credentials', function (string $path): void {
    $person = idempotencyWriteKey();
    $agent = Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $person['principal']->id]);
    $agentWriter = idempotencyWriteKey(principal: $agent);

    $sequence = credentialLockSequence(match ($path) {
        'keyed gap report' => fn () => reportGapWithIdempotencyKey($agentWriter['headers'])->assertCreated(),
        'keyed proposal' => fn () => proposeWithIdempotencyKey($person['headers'])->assertCreated(),
        'deactivation' => fn () => app(PrincipalLifecycleService::class)->deactivate($person['principal']),
        'erasure' => fn () => app(DeleteUserAction::class)->execute($person['principal']->user),
        'client offboarding' => function () use ($person): void {
            $client = Company::factory()->client()->create(['organisation_id' => $person['organisation']->id]);
            $person['key']->forceFill(['scope_type' => ScopeTypeEnum::Company, 'scope_id' => $client->id])->save();
            app(ClientErasureService::class)->erase(OffboardingRequest::factory()->create([
                'company_id' => $client->id,
                'status' => OffboardingStatusEnum::Exported,
                'export_path' => storage_path('framework/testing/lock-order'),
            ]));
        },
    });

    // A later mutex query re-enters a lock already held; a principal lock after a key lock breaks the order.
    $firstKeyLock = array_search(3, $sequence, true);
    $principalLocks = array_keys($sequence, 2, true);

    expect($principalLocks)->not->toBeEmpty()
        ->and($firstKeyLock)->not->toBeFalse()
        ->and(max($principalLocks))->toBeLessThan($firstKeyLock);

    if ($path !== 'keyed gap report') {
        expect($sequence[0])->toBe(1);
    }
})->with(['keyed gap report', 'keyed proposal', 'deactivation', 'erasure', 'client offboarding']);

it('validates a keyed create only against the rows its locking reads return', function (): void {
    $writer = idempotencyWriteKey();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    DB::transaction(fn () => app(IdempotencyKeyService::class)->bindable($writer['key'], new IdempotencyKeyData(IDEMPOTENCY_TEST_KEY, str_repeat('a', 64))));

    $isLock = fn (string $sql): bool => preg_match('/^select "(principals|api_keys)"\.\* from "(principals|api_keys)" where "id" in \(.*\) order by "id" asc/', $sql) === 1;
    $firstLock = collect($queries)->search($isLock);
    // After the first lock, no plain read of a key or principal: on InnoDB it would see the older snapshot.
    $plainReadsAfter = collect($queries)->slice((int) $firstLock)
        ->filter(fn (string $sql): bool => preg_match('/from "(principals|api_keys)"/', $sql) === 1 && ! $isLock($sql));

    expect($firstLock)->not->toBeFalse()
        ->and($plainReadsAfter->all())->toBe([]);
});

it('takes the super-admin mutex before it enumerates the credentials to shut down', function (string $path): void {
    $person = idempotencyWriteKey();
    Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $person['principal']->id]);
    $client = Company::factory()->client()->create(['organisation_id' => $person['organisation']->id]);
    $person['key']->forceFill(['scope_type' => ScopeTypeEnum::Company, 'scope_id' => $client->id])->save();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    try {
        $path === 'deactivation'
            ? app(PrincipalLifecycleService::class)->deactivate($person['principal'])
            : app(ClientErasureService::class)->erase(OffboardingRequest::factory()->create([
                'company_id' => $client->id,
                'status' => OffboardingStatusEnum::Exported,
                'export_path' => storage_path('framework/testing/mutex-first'),
            ]));
    } catch (Throwable) {
        // Only the order of the first queries matters here.
    }

    $firstMutex = collect($queries)->search(fn (string $sql): bool => str_contains($sql, '"access_locks"'));
    $firstEnumeration = collect($queries)->search(fn (string $sql): bool => preg_match('/from "(principals|api_keys)" where .*"(owner_principal_id|scope_type|organisation_id)"/', $sql) === 1);

    expect($firstMutex)->not->toBeFalse()
        ->and($firstEnumeration)->not->toBeFalse()
        ->and($firstMutex)->toBeLessThan($firstEnumeration);
})->with(['deactivation', 'client offboarding']);

/**
 * An agent owned by a person, with its own write key: the owner chain is [agent, person].
 *
 * @return array{person: array{organisation: Organisation, principal: Principal, key: ApiKey, headers: array<string, string>}, agent: array{organisation: Organisation, principal: Principal, key: ApiKey, headers: array<string, string>}}
 */
function ownedAgentWriter(): array
{
    $person = idempotencyWriteKey();
    $agent = Principal::factory()->agent()->create(['organisation_id' => $person['organisation']->id, 'owner_principal_id' => $person['principal']->id]);

    return ['person' => $person, 'agent' => idempotencyWriteKey(principal: $agent)];
}

/**
 * The ids each principal locking read (CredentialLockService::lock) asked for, in order.
 *
 * @return list<list<string>>
 */
function principalLockBindings(Closure $callback): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/^select "principals"\.\* from "principals" where "id" in \(.*\) order by "id" asc/', $query->sql) === 1) {
            $locks[] = array_values(array_map(strval(...), $query->bindings));
        }
    });

    $callback();

    return $locks;
}

it('rotates a key only after locking its owner chain, then the key', function (): void {
    $writers = ownedAgentWriter();

    $sequence = credentialLockSequence(fn () => app(RotateApiKeyAction::class)->execute($writers['agent']['key']));
    $chainLocks = principalLockBindings(fn () => app(RotateApiKeyAction::class)->execute($writers['agent']['key']->refresh()));

    expect($sequence)->toBe([2, 3])
        ->and($chainLocks[0])->toEqualCanonicalizing([$writers['agent']['principal']->id, $writers['person']['principal']->id]);
});

it('refuses to rotate a key once an owner up its principal chain is deactivated', function (): void {
    $writers = ownedAgentWriter();
    $hash = $writers['agent']['key']->key_hash;
    // Only the owner row changes: the key itself is still unrevoked.
    Principal::query()->whereKey($writers['person']['principal']->id)->update(['deactivated_at' => now()]);

    expect(fn () => app(RotateApiKeyAction::class)->execute($writers['agent']['key']))
        ->toThrow(InvalidArgumentException::class, 'An API key whose principal is inactive cannot be rotated.')
        ->and($writers['agent']['key']->refresh()->key_hash)->toBe($hash);
});

it('refuses to rotate a key revoked after the caller loaded it, judging the locked row', function (): void {
    $writer = idempotencyWriteKey();
    $hash = $writer['key']->key_hash;
    // A revocation committed after the caller read the key: the passed model still looks active.
    ApiKey::query()->whereKey($writer['key']->id)->update(['revoked_at' => now()]);

    expect(fn () => app(RotateApiKeyAction::class)->execute($writer['key']))
        ->toThrow(InvalidArgumentException::class, 'A revoked API key cannot be rotated.')
        ->and(ApiKey::query()->findOrFail($writer['key']->id)->key_hash)->toBe($hash);
});

it('issues a key only after locking the whole owner chain, after the mutex', function (): void {
    $writers = ownedAgentWriter();
    $sequence = [];

    $chainLocks = principalLockBindings(function () use ($writers, &$sequence): void {
        $sequence = credentialLockSequence(fn () => idempotencyWriteKey(principal: $writers['agent']['principal']));
    });

    expect($sequence[0])->toBe(1)
        ->and($sequence)->toContain(2)
        ->and($chainLocks[0])->toEqualCanonicalizing([$writers['agent']['principal']->id, $writers['person']['principal']->id]);
});

it('refuses to issue a key once an owner up the principal chain is deactivated', function (): void {
    $writers = ownedAgentWriter();
    Principal::query()->whereKey($writers['person']['principal']->id)->update(['deactivated_at' => now()]);

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $writers['agent']['principal'],
        name: 'after owner deactivation',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $writers['agent']['organisation']->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    ))->toThrow(InvalidArgumentException::class, 'API key perimeter is not covered by a grant.')
        ->and(ApiKey::query()->where('owner_principal_id', $writers['agent']['principal']->id)->count())->toBe(1);
});

it('revokes OAuth grants under their key row locks and keeps an earlier revocation as it was', function (): void {
    $active = idempotencyWriteKey()['key'];
    $revoked = idempotencyWriteKey()['key'];
    $admin = User::factory()->create();
    $originalActor = User::factory()->create();
    $clientId = (string) Str::uuid();
    $active->forceFill(['oauth_client_id' => $clientId])->save();
    $revoked->forceFill([
        'oauth_client_id' => $clientId,
        'revoked_at' => now()->subDay(),
        'oauth_revocation_reason' => RevocationReasonEnum::User->value,
        'revoked_by' => $originalActor->id,
    ])->save();

    $sequence = credentialLockSequence(fn () => app(McpOAuthGrantService::class)->revokeAllForClient($clientId, (string) $admin->id, RevocationReasonEnum::Admin));

    expect($sequence)->toBe([3])
        ->and($active->refresh()->oauth_revocation_reason)->toBe(RevocationReasonEnum::Admin->value)
        ->and($active->revoked_by)->toBe($admin->id)
        ->and($active->revoked_at)->not->toBeNull()
        ->and($revoked->refresh()->oauth_revocation_reason)->toBe(RevocationReasonEnum::User->value)
        ->and($revoked->revoked_by)->toBe($originalActor->id);
});

it('reports whether its revoke moved an OAuth grant from active to revoked', function (): void {
    $grant = idempotencyWriteKey()['key'];
    $grant->forceFill(['oauth_client_id' => (string) Str::uuid()])->save();
    $grants = app(McpOAuthGrantService::class);

    expect($grants->revoke($grant->id, null, RevocationReasonEnum::User))->toBeTrue()
        // Already revoked, here or by another path: the package records no second revoke.
        ->and($grants->revoke($grant->id, null, RevocationReasonEnum::Client))->toBeFalse()
        ->and($grants->revoke((string) Str::uuid7(), null, RevocationReasonEnum::User))->toBeFalse()
        ->and($grant->refresh()->oauth_revocation_reason)->toBe(RevocationReasonEnum::User->value);
});

it('refuses a request whose key is active once an owner up its principal chain is deactivated', function (): void {
    $writers = ownedAgentWriter();
    test()->getJson('/api/v1/health/brain', $writers['agent']['headers'])->assertOk();
    // Only the owner row changes: the key and the agent principal are still active.
    Principal::query()->whereKey($writers['person']['principal']->id)->update(['deactivated_at' => now()]);

    test()->getJson('/api/v1/health/brain', $writers['agent']['headers'])
        ->assertUnauthorized()
        ->assertJsonPath('message', 'API key principal or ceiling is inactive.');
    test()->getJson('/api/v1/health/brain', $writers['person']['headers'])->assertUnauthorized();
});

it('checks the IP allowlist before it reveals whether an owner is inactive', function (): void {
    $writers = ownedAgentWriter();
    $writers['agent']['key']->forceFill(['ip_allowlist' => ['203.0.113.7']])->save();
    Principal::query()->whereKey($writers['person']['principal']->id)->update(['deactivated_at' => now()]);

    // From outside the allowlist the answer is the same generic 401 whether the owner is active or not.
    test()->getJson('/api/v1/health/brain', $writers['agent']['headers'])->assertUnauthorized()->assertJsonPath('message', 'The API key is not valid.');
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->getJson('/api/v1/health/brain', $writers['agent']['headers'])->assertUnauthorized()->assertJsonPath('message', 'API key principal or ceiling is inactive.');
});

it('answers the same 401 from outside the IP allowlist whatever state the key is in', function (string $state): void {
    $writer = idempotencyWriteKey();
    $writer['key']->forceFill(['ip_allowlist' => ['203.0.113.7']])->save();
    $headers = $writer['headers'];

    match ($state) {
        'active' => null,
        'revoked' => $writer['key']->forceFill(['revoked_at' => now()])->save(),
        'expired' => $writer['key']->forceFill(['expires_at' => now()->subMinute()])->save(),
        'principal deactivated' => Principal::query()->whereKey($writer['principal']->id)->update(['deactivated_at' => now()]),
        'other organisation' => $headers['X-Instituta-Organisation'] = (string) Str::uuid(),
    };

    test()->getJson('/api/v1/health/brain', $headers)
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'The API key is not valid.', 'error' => 'unauthenticated']);
})->with(['active', 'revoked', 'expired', 'principal deactivated', 'other organisation']);

it('walks the key\'s owner chain once per admission', function (): void {
    $writers = ownedAgentWriter();
    $ownerReads = 0;
    DB::listen(function (QueryExecuted $query) use (&$ownerReads, $writers): void {
        if (str_starts_with($query->sql, 'select * from "principals" where "principals"."id" = ?') && in_array($writers['person']['principal']->id, $query->bindings, true)) {
            $ownerReads++;
        }
    });

    test()->getJson('/api/v1/health/brain', $writers['agent']['headers'])->assertOk();

    expect($ownerReads)->toBe(1);
});
