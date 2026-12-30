<?php

declare(strict_types=1);

use App\Actions\CancelReviewDecisionsAction;
use App\Actions\ClearAbandonedAuthenticatorEnrollmentAction;
use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\ForgetIdempotencyKeysAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\RefreshClientTypeGroupsAction;
use App\Actions\ReportGapAction;
use App\Actions\RevokeApiKeyAction;
use App\Actions\RollUpBrainUsageAction;
use App\Actions\RotateApiKeyAction;
use App\Actions\SaveRoleAction;
use App\Actions\SyncPermissionsAction;
use App\Actions\WithdrawUnsupportedGapDraftsAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\IdempotencyKeyData;
use App\Data\ReportGapData;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\OffboardingStatusEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SourceProviderEnum;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionSet;
use App\Models\Role;
use App\Models\Source;
use App\Models\SourcePolicyRequest;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\BrainRequestScopeService;
use App\Services\ClientErasureService;
use App\Services\ClientExportService;
use App\Services\IdempotencyKeyService;
use App\Services\Mcp\McpOAuthGrantService;
use App\Services\PrincipalLifecycleService;
use App\Services\SessionPerimeterService;
use App\Services\SettingsRepositoryService;
use App\Services\StepUp\StepUpActionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Fortify;
use Laravel\Mcp\Enums\ProtocolVersion;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passport\Client;
use Laravel\Passport\Database\Factories\ClientFactory;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\AccessAuthorityLockService;
use Qiick\McpOAuth\Actions\RevokeConnectedAppAction;
use Qiick\McpOAuth\Erasure\McpOAuthEraser;
use Qiick\McpOAuth\McpOAuthAdminRoutes;
use Qiick\McpOAuth\Services\ConnectedAppsService;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

/**
 * Two real sessions on MySQL (InnoDB, REPEATABLE READ) racing on the credential lock order
 * (CredentialLockService). The first session runs its action inside an open transaction, so it
 * holds every lock the action takes; the second session (a forked process with its own
 * connection) runs the other action and must wait on those locks. Once the second session is
 * seen waiting, the first commits. Each test asserts that the waiting action judged the
 * committed state, that it really waited, and that neither session hit a deadlock.
 *
 * Not in the default suites (SQLite serialises writers): run on MySQL with
 * `php artisan test tests/Concurrency`.
 */
const CONCURRENCY_HOLD_MICROSECONDS = 400_000;

const CONCURRENCY_TIMEOUT_SECONDS = 30;

beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'mysql' || ! function_exists('pcntl_fork') || ! function_exists('posix_kill')) {
        $this->markTestSkipped('Needs MySQL and the pcntl and posix extensions.');
    }
});

/**
 * A person with an owned agent; the agent holds an active key. All committed.
 *
 * @return array{person: Principal, agent: Principal, organisation: Organisation, key: ApiKey}
 */
function concurrencyAgentWithKey(): array
{
    $organisation = Organisation::factory()->create();
    $person = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $agent = Principal::factory()->agent()->create(['organisation_id' => $organisation->id, 'owner_principal_id' => $person->id]);

    foreach ([$person, $agent] as $principal) {
        createBrainGrant([
            'principal_id' => $principal->id,
            'scope_type' => ScopeTypeEnum::Organisation,
            'scope_id' => $organisation->id,
            'role' => RoleEnum::Owner,
            'max_visibility' => VisibilityEnum::Restricted,
        ]);
    }

    return ['person' => $person, 'agent' => $agent, 'organisation' => $organisation, 'key' => issueConcurrencyKey($agent, $organisation)];
}

function issueConcurrencyKey(Principal $agent, Organisation $organisation): ApiKey
{
    return app(CreateApiKeyAction::class)->execute(
        principal: $agent,
        name: 'concurrency',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    )['key'];
}

/**
 * Runs $holder in this session inside an open transaction, then $waiter in a second session;
 * once the second session waits on a lock, runs $continuation in this session (the holder's
 * later steps, which a lock order inversion would deadlock), commits, and returns what $waiter
 * reported.
 *
 * @return array{outcome: string, elapsed_us: int}
 */
function raceSessions(Closure $holder, Closure $waiter, ?Closure $continuation = null): array
{
    $resultFile = tempnam(sys_get_temp_dir(), 'credential-race-');
    DB::beginTransaction();
    $holder();
    $pid = pcntl_fork();

    if ($pid === 0) {
        // Its own connection: the inherited one stays referenced, so it is never closed under the parent.
        $inherited = DB::connection()->getPdo();
        DB::purge();
        $started = hrtime(true);

        try {
            $outcome = 'ok:'.(string) $waiter();
        } catch (Throwable $exception) {
            $outcome = $exception::class.': '.$exception->getMessage();
        }

        file_put_contents($resultFile, json_encode(['outcome' => $outcome, 'elapsed_us' => intdiv(hrtime(true) - $started, 1000)]));
        // No shutdown handlers or destructors of the inherited test process.
        posix_kill(getmypid(), SIGKILL);
    }

    $ownId = (int) DB::selectOne('select connection_id() as id')->id;
    $deadline = time() + CONCURRENCY_TIMEOUT_SECONDS;

    // The waiter is blocked once its connection sits in a locking read or a write that this session's locks cover.
    while (! collect(DB::select('show full processlist'))->contains(fn (object $thread): bool => (int) $thread->Id !== $ownId
        && preg_match('/^update |for update$|lock in share mode$/', strtolower(trim((string) $thread->Info))) === 1)) {
        if (time() > $deadline) {
            posix_kill($pid, SIGKILL);
            DB::rollBack();
            throw new RuntimeException('The second session never waited on a lock.');
        }

        usleep(10_000);
    }

    usleep(CONCURRENCY_HOLD_MICROSECONDS);

    try {
        $continuation?->__invoke();
    } catch (Throwable $exception) {
        DB::rollBack();
        pcntl_waitpid($pid, $status);
        unlink($resultFile);

        throw $exception;
    }

    DB::commit();
    pcntl_waitpid($pid, $status);
    /** @var array{outcome: string, elapsed_us: int} $result */
    $result = json_decode((string) file_get_contents($resultFile), true);
    unlink($resultFile);

    return $result;
}

it('refuses an issuance that waited on a deactivation of the owner', function (): void {
    $fixture = concurrencyAgentWithKey();

    $result = raceSessions(
        fn () => app(PrincipalLifecycleService::class)->deactivate($fixture['person']),
        fn () => issueConcurrencyKey($fixture['agent'], $fixture['organisation'])->id,
    );

    expect($result['outcome'])->toBe(InvalidArgumentException::class.': API key perimeter is not covered by a grant.')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(ApiKey::query()->where('owner_principal_id', $fixture['agent']->id)->count())->toBe(1)
        ->and(ApiKey::query()->where('owner_principal_id', $fixture['agent']->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('revokes a key whose issuance a deactivation of the owner waited on', function (): void {
    $fixture = concurrencyAgentWithKey();
    $issued = null;

    $result = raceSessions(
        function () use ($fixture, &$issued): void {
            $issued = issueConcurrencyKey($fixture['agent'], $fixture['organisation']);
        },
        fn () => app(PrincipalLifecycleService::class)->deactivate($fixture['person'])->id,
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($issued)->toBeInstanceOf(ApiKey::class)
        ->and(ApiKey::query()->whereKey($issued?->id)->value('revoked_at'))->not->toBeNull()
        ->and(ApiKey::query()->where('owner_principal_id', $fixture['agent']->id)->whereNull('revoked_at')->count())->toBe(0);
});

it('refuses a rotation that waited on a deactivation of the owner', function (): void {
    $fixture = concurrencyAgentWithKey();
    $hash = $fixture['key']->key_hash;

    $result = raceSessions(
        fn () => app(PrincipalLifecycleService::class)->deactivate($fixture['person']),
        fn () => app(RotateApiKeyAction::class)->execute($fixture['key'])['key']->id,
    );

    $key = ApiKey::query()->findOrFail($fixture['key']->id);

    expect($result['outcome'])->toBe(InvalidArgumentException::class.': A revoked API key cannot be rotated.')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($key->revoked_at)->not->toBeNull()
        ->and($key->key_hash)->toBe($hash)
        ->and($key->last_rotated_at)->toBeNull();
});

it('revokes a key whose rotation a deactivation of the owner waited on', function (): void {
    $fixture = concurrencyAgentWithKey();

    $result = raceSessions(
        fn () => app(RotateApiKeyAction::class)->execute($fixture['key']),
        fn () => app(PrincipalLifecycleService::class)->deactivate($fixture['person'])->id,
    );

    $key = ApiKey::query()->findOrFail($fixture['key']->id);

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($key->last_rotated_at)->not->toBeNull()
        ->and($key->revoked_at)->not->toBeNull();
});

/**
 * A client company with one source, exported and ready to erase, and an organisation owner's
 * sources:write key, the MCP source tools' actor. All committed.
 *
 * @return array{source: Source, request: OffboardingRequest, plain: string}
 */
function concurrencyClientWithSource(): array
{
    config(['instituta.mcp.enabled' => true]);
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    assignOrganisationRole($owner, ApplicationRoleEnum::Admin, $organisation->id);
    $client = Company::factory()->client()->create(['organisation_id' => $organisation->id]);
    $source = Source::factory()->github()->create(['organisation_id' => $organisation->id, 'company_id' => $client->id, 'scope_type' => ScopeTypeEnum::Company]);
    $issued = app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'source agent',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value],
        expiresAt: now()->addDay(),
        createdBy: $owner,
    );
    $destination = storage_path('framework/testing/exports/concurrency');
    File::deleteDirectory($destination);
    test()->actingAs($owner);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);

    return ['source' => $source, 'request' => app(ClientExportService::class)->export($client, $perimeter, $destination)['request'], 'plain' => $issued['plain']];
}

/**
 * instituta_source_update over MCP with a trust raise: it locks and authorises the source, then
 * inserts the policy request that references the key and the organisation.
 */
function requestSourceTrustRaise(string $plain, string $sourceId): string
{
    $response = test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'instituta_source_update', 'arguments' => ['source_id' => $sourceId, 'trust_level' => TrustLevelEnum::Reference->value]],
    ], [
        'Authorization' => 'Bearer '.$plain,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ]);

    return $response->json('result.isError') === true ? 'error: '.$response->json('result.content.0.text') : 'requested';
}

it('lets a source policy write that waited on a client offboarding find the source gone', function (): void {
    $fixture = concurrencyClientWithSource();

    $result = raceSessions(
        fn () => app(ClientErasureService::class)->erase($fixture['request']),
        fn () => requestSourceTrustRaise($fixture['plain'], $fixture['source']->id),
    );

    expect($result['outcome'])->toStartWith('ok:error: [not_found] No source with this source_id')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(Source::query()->whereKey($fixture['source']->id)->exists())->toBeFalse()
        ->and(SourcePolicyRequest::query()->count())->toBe(0);
});

it('lets a client offboarding that waited on a source policy write erase the source', function (): void {
    $fixture = concurrencyClientWithSource();
    $request = $fixture['request'];
    $requested = null;

    $result = raceSessions(
        function () use ($fixture, &$requested): void {
            $requested = requestSourceTrustRaise($fixture['plain'], $fixture['source']->id);
        },
        function () use ($request): string {
            app(ClientErasureService::class)->erase($request);

            return $request->id;
        },
    );

    expect($requested)->toBe('requested')
        ->and($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(Source::query()->whereKey($fixture['source']->id)->exists())->toBeFalse()
        ->and(OffboardingRequest::query()->whereKey($request->id)->firstOrFail()->status)->toBe(OffboardingStatusEnum::Erased);
});

/** @return array{request: OffboardingRequest, product: Product} */
function concurrencyClientWithUncountedCalls(): array
{
    $fixture = concurrencyClientWithSource();
    $source = $fixture['source'];
    $product = Product::factory()->create(['company_id' => $source->company_id]);
    foreach ([['target_product_id' => $product->id], ['company_id' => $source->company_id], ['product_id' => $product->id]] as $scope) {
        ContractCall::factory()->create([
            'principal_id' => null, 'organisation_id' => $source->organisation_id, 'scope_id' => $source->organisation_id,
            'tool_or_endpoint' => 'instituta_context', 'client_type' => 'claude', 'sections' => [], ...$scope,
        ]);
    }

    return ['request' => $fixture['request'], 'product' => $product];
}

it('leaves no usage totals of a client when the rollup waited on its offboarding', function (): void {
    $fixture = concurrencyClientWithUncountedCalls();

    $result = raceSessions(
        fn () => app(ClientErasureService::class)->erase($fixture['request']),
        fn () => app(RollUpBrainUsageAction::class)->execute(),
    );

    // Only the organisation-wide call remains, and it no longer names the client's product.
    expect($result['outcome'])->toBe('ok:1')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(DB::table('brain_call_days')->get(['company_id', 'product_id', 'calls'])->map(fn (object $row): array => (array) $row)->all())
        ->toBe([['company_id' => null, 'product_id' => null, 'calls' => 1]]);
});

it('leaves no usage totals of a client when its offboarding waited on the rollup', function (): void {
    $fixture = concurrencyClientWithUncountedCalls();

    $result = raceSessions(
        fn () => app(RollUpBrainUsageAction::class)->execute(),
        function () use ($fixture): string {
            app(ClientErasureService::class)->erase($fixture['request']);

            return $fixture['product']->id;
        },
    );

    expect($result['outcome'])->toBe('ok:'.$fixture['product']->id)
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(DB::table('brain_call_days')->count())->toBe(0);
});

/** Three people used one label for the client only, so its erasure takes the approval away. */
function concurrencyApprovedClientType(): OffboardingRequest
{
    $fixture = concurrencyClientWithSource();
    $source = $fixture['source'];
    $product = Product::factory()->create(['company_id' => $source->company_id]);
    foreach (range(1, 3) as $person) {
        ContractCall::factory()->create([
            'principal_id' => Principal::factory()->create(['organisation_id' => $source->organisation_id, 'user_id' => User::factory()])->id,
            'organisation_id' => $source->organisation_id, 'scope_id' => $source->organisation_id, 'target_product_id' => $product->id,
            'tool_or_endpoint' => 'instituta_context', 'client_type' => 'claude', 'sections' => [],
        ]);
    }
    app(RollUpBrainUsageAction::class)->execute();

    return $fixture['request'];
}

it('restores no client label approval when the refresh waited on an offboarding', function (): void {
    $request = concurrencyApprovedClientType();
    app(RefreshClientTypeGroupsAction::class)->execute();
    expect(DB::table('brain_client_type_groups')->pluck('display', 'client_type')->all())->toBe(['claude' => 'own']);
    DB::table('brain_client_type_groups')->delete();

    $result = raceSessions(
        fn () => app(ClientErasureService::class)->erase($request),
        function (): string {
            app(RefreshClientTypeGroupsAction::class)->execute();

            return 'refreshed';
        },
    );

    expect($result['outcome'])->toBe('ok:refreshed')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(DB::table('brain_client_type_groups')->count())->toBe(0);
});

it('removes a client label approval when the offboarding waited on the refresh', function (): void {
    $request = concurrencyApprovedClientType();

    $result = raceSessions(
        fn () => app(RefreshClientTypeGroupsAction::class)->execute(),
        function () use ($request): string {
            app(ClientErasureService::class)->erase($request);

            return 'erased';
        },
    );

    expect($result['outcome'])->toBe('ok:erased')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(DB::table('brain_client_type_groups')->count())->toBe(0);
});

/**
 * A person with an OAuth connection: a Passport client, the credential that is its product grant
 * (an API key row with the client id) and an access token of that person for the client. All committed.
 *
 * @return array{user: User, client: Client, credential: ApiKey, token_id: string}
 */
function concurrencyOAuthConnection(): array
{
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    /** @var Client $client */
    $client = ClientFactory::new()->asPublic()->create();
    $credential = issueConcurrencyKey($principal, $organisation);
    $credential->forceFill(['oauth_client_id' => $client->getKey(), 'created_by' => $user->id])->save();
    $tokenId = bin2hex(random_bytes(40));
    DB::table('oauth_access_tokens')->insert([
        'id' => $tokenId, 'user_id' => $user->getKey(), 'client_id' => $client->getKey(), 'scopes' => '["mcp:use"]',
        'revoked' => false, 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return ['user' => $user, 'client' => $client, 'credential' => $credential, 'token_id' => $tokenId];
}

/** Mount the package's client administration routes on an authenticated test boundary. */
function concurrencyClientBlock(Client $client): Closure
{
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $clientId = (string) $client->getKey();
    DB::table('oauth_client_metadata')->insert([
        'id' => Str::uuid()->toString(),
        'client_id' => $clientId,
        'registration_source' => 'dcr',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Route::middleware(['web', 'auth'])->group(
        static fn () => McpOAuthAdminRoutes::register('can:'.PermissionEnum::CanManageSettings->value),
    );
    Route::getRoutes()->refreshNameLookups();

    return static function () use ($admin, $clientId): string {
        test()->actingAs($admin)->postJson(route('mcp-oauth.admin.block', $clientId))->assertNoContent();

        return $clientId;
    };
}

/**
 * Whether the connection is closed for good: the client blocked, the credential revoked, the
 * person gone and their access token no longer usable.
 *
 * @param  array{user: User, client: Client, credential: ApiKey, token_id: string}  $connection
 */
function isOAuthConnectionClosed(array $connection): bool
{
    return (bool) DB::table('oauth_clients')->where('id', $connection['client']->getKey())->value('revoked')
        && ApiKey::query()->whereKey($connection['credential']->id)->value('revoked_at') !== null
        && ! User::query()->whereKey($connection['user']->id)->exists()
        && ! DB::table('oauth_access_tokens')->where('id', $connection['token_id'])->where('revoked', false)->exists();
}

it('lets a client block that waited on an account erasure finish without a deadlock', function (): void {
    $connection = concurrencyOAuthConnection();
    $blockClient = concurrencyClientBlock($connection['client']);
    $user = $connection['user'];
    $principalIds = $user->principals()->pluck('id')->all();

    // The erasure's first two steps (DeleteUserAction): it locks the person's keys, the block starts
    // and waits, then the erasure writes the OAuth rows. Were the block to write a Passport row
    // before the product grant, the erasure would wait on it in turn and InnoDB would abort one.
    $result = raceSessions(
        fn () => app(ForgetIdempotencyKeysAction::class)->forPrincipals($principalIds),
        $blockClient,
        fn () => app(McpOAuthEraser::class)->erase((string) $user->getKey(), $user->public_id, McpOAuthEraser::ANONYMISE),
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(DB::table('oauth_clients')->where('id', $connection['client']->getKey())->value('revoked'))->toBeTruthy()
        ->and(ApiKey::query()->whereKey($connection['credential']->id)->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('oauth_access_tokens')->where('id', $connection['token_id'])->where('revoked', false)->exists())->toBeFalse();
});

it('lets an account erasure that waited on a client block finish without a deadlock', function (): void {
    $connection = concurrencyOAuthConnection();

    $result = raceSessions(
        concurrencyClientBlock($connection['client']),
        function () use ($connection): string {
            app(DeleteUserAction::class)->execute($connection['user']);

            return (string) $connection['user']->id;
        },
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(isOAuthConnectionClosed($connection))->toBeTrue();
});

it('lets a Connected apps revoke of a client without metadata that waited on an account erasure finish without a deadlock', function (): void {
    $connection = concurrencyOAuthConnection();
    $user = $connection['user'];
    $principalIds = $user->principals()->pluck('id')->all();
    $grant = app(McpOAuthGrantService::class)->find($connection['credential']->id);
    expect($grant)->not->toBeNull()
        ->and(DB::table('oauth_client_metadata')->where('client_id', $connection['client']->getKey())->exists())->toBeFalse();

    // As the block race: the erasure locks the person's keys, the revoke starts and waits, then the
    // erasure deletes the Passport rows, reading oauth_clients with shared locks. The revoke must
    // not hold that client row while it waits on the product grant.
    $result = raceSessions(
        fn () => app(ForgetIdempotencyKeysAction::class)->forPrincipals($principalIds),
        function () use ($grant, $user): string {
            // A deadlock victim would still complete forward; only the reported failure shows it.
            Exceptions::fake();
            app(RevokeConnectedAppAction::class)->execute($grant, $user);

            return implode(' ', [$grant->id, ...array_map(static fn (Throwable $exception): string => $exception::class, Exceptions::reported())]);
        },
        fn () => app(McpOAuthEraser::class)->erase((string) $user->getKey(), $user->public_id, McpOAuthEraser::ANONYMISE),
    );

    expect($result['outcome'])->toBe('ok:'.$grant?->id)
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(ApiKey::query()->whereKey($connection['credential']->id)->value('revoked_at'))->not->toBeNull()
        ->and(DB::table('oauth_access_tokens')->where('id', $connection['token_id'])->exists())->toBeFalse()
        // The erasure deleted the revoke's operation, and the revoke, finding the grant revoked by it, recorded nothing.
        ->and(app(ConnectedAppsService::class)->pendingRevocationsOf([$grant->id]))->toBe([]);
});

it('makes a role change wait for the role assignment that is being confirmed', function (): void {
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $role = Role::query()->where('name', ApplicationRoleEnum::Reader->value)->whereNull('organisation_id')->firstOrFail();
    $bound = null;

    $result = raceSessions(
        // The proof of an assignment is consumed in the transaction that writes it: the binding holds the role.
        function () use (&$bound): void {
            $bound = app(StepUpActionService::class)->accessBinding([], roleNames: [ApplicationRoleEnum::Reader->value]);
        },
        fn () => app(SaveRoleAction::class)->execute($role, $role->name, [PermissionEnum::CanManageGitCredentials->value])->id,
        // Until the assignment commits, the names still resolve to the definitions it was confirmed for.
        function () use (&$bound): void {
            expect(app(StepUpActionService::class)->accessBinding([], roleNames: [ApplicationRoleEnum::Reader->value]))->toBe($bound);
        },
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(app(StepUpActionService::class)->accessBinding([], roleNames: [ApplicationRoleEnum::Reader->value]))->not->toBe($bound);
});

it('makes the built-in role reset wait for the role assignment that is being confirmed, without a deadlock', function (): void {
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $names = [ApplicationRoleEnum::Admin->value, ApplicationRoleEnum::Reader->value];
    $bound = app(StepUpActionService::class)->accessBinding([], roleNames: $names);

    $result = raceSessions(
        // The assignment has locked its roles and has not read their permission rows yet.
        fn () => Role::lockDefinitions($names),
        // The writer behind Settings → Permissions: the sync command, then the seeder.
        function (): string {
            app(SyncPermissionsAction::class)->execute(shouldGenerateTypeScript: false);

            return 'synced';
        },
        // A reset that took permission rows before the roles would hold what this read needs: a deadlock.
        function () use ($bound, $names): void {
            expect(app(StepUpActionService::class)->accessBinding([], roleNames: $names))->toBe($bound);
        },
    );

    expect($result['outcome'])->toBe('ok:synced')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS);
});

it('verifies an authenticator code against the committed account, not against an earlier read of its transaction', function (): void {
    $user = User::factory()->create();
    app(EnableTwoFactorAuthentication::class)($user);
    $code = (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret));

    DB::beginTransaction();
    // The proof's factor check is a plain read: on REPEATABLE READ it fixes what later plain reads see.
    $loaded = User::query()->findOrFail($user->id);
    $pid = pcntl_fork();

    if ($pid === 0) {
        // Another request clears the enrollment and commits. Its own connection, as in raceSessions().
        $inherited = DB::connection()->getPdo();
        DB::purge();
        DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null]);
        posix_kill(getmypid(), SIGKILL);
    }

    pcntl_waitpid($pid, $status);

    try {
        expect(fn () => app(ConfirmTwoFactorAuthentication::class)($loaded, $code))->toThrow(ValidationException::class);
    } finally {
        DB::rollBack();
    }

    expect($user->fresh()->two_factor_confirmed_at)->toBeNull();
});

it('keeps the recovery codes of a passkey that is being registered while an abandoned setup is cleaned up', function (): void {
    $user = User::factory()->create();
    app(EnableTwoFactorAuthentication::class)($user);
    $user->refresh();
    $secret = (string) $user->getRawOriginal('two_factor_secret');

    $result = raceSessions(
        // The registration finds the code batch of the pending setup and keeps it for the new passkey.
        function () use ($user): void {
            $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
            PasskeyRegistered::dispatch($user, $passkey);
        },
        // Opening Security meanwhile: the cleanup waits, and then sees the passkey that needs the codes.
        function () use ($user, $secret): string {
            app(ClearAbandonedAuthenticatorEnrollmentAction::class)->execute($user, $secret);

            return 'cleaned';
        },
    );

    expect($result['outcome'])->toBe('ok:cleaned')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($user->fresh()->two_factor_secret)->toBeNull()
        ->and($user->fresh()->recoveryCodes())->not->toBe([]);
});

it('serialises the confirmations of two group changes on the lock every group writer takes first', function (): void {
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    $ids = [];
    foreach (['First', 'Second'] as $name) {
        $ids[] = DB::table('user_groups')->insertGetId([
            'public_id' => (string) Str::uuid(), 'organisation_id' => $organisation->id, 'name' => $name, 'is_instance' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $roles = Role::query()->orderBy('id')->pluck('id')->all();

    // Two edits of different groups, each giving its group the role the other one names: with the
    // groups and roles locked piecemeal they could hold them crosswise.
    $result = raceSessions(
        fn () => app(StepUpActionService::class)->accessBinding([$ids[0]], [$roles[0]]),
        fn (): int => DB::transaction(fn (): int => count(app(StepUpActionService::class)->accessBinding([$ids[1]], [$roles[1]]))),
        fn () => app(StepUpActionService::class)->accessBinding([$ids[0]], [$roles[1]]),
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS);
});

it('lets a role-only change and a group change that names the same role wait for each other without a deadlock', function (): void {
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $groupId = DB::table('user_groups')->insertGetId([
        'public_id' => (string) Str::uuid(), 'organisation_id' => Organisation::factory()->create()->id, 'name' => 'Content',
        'is_instance' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $roleId = Role::query()->where('name', ApplicationRoleEnum::Reader->value)->value('id');

    $result = raceSessions(
        // A person's roles, or a new group with roles: the confirmation names roles only.
        fn () => app(StepUpActionService::class)->accessBinding([], [$roleId]),
        // An existing group is given the same role.
        fn (): int => DB::transaction(fn (): int => count(app(StepUpActionService::class)->accessBinding([$groupId], [$roleId]))),
        // The role-only write then takes the writers' lock. Had its confirmation locked the role first,
        // the group change would now hold that lock and wait for the role: a deadlock.
        fn () => AccessAuthorityLockService::acquire(DB::connection()),
    );

    expect($result['outcome'])->toStartWith('ok:')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS);
});

/** An open gap, a source that answers it, and a call that saves a draft at the given path. @return array{Organisation, Item, Closure(string): string} */
function concurrencyGapDraft(): array
{
    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($organisation, $owner);
    $native->forceFill(['trust_level' => TrustLevelEnum::Reference, 'maximum_trust_level' => TrustLevelEnum::Reference])->save();
    $item = Item::factory()->for($native)->create(['organisation_id' => $organisation->id, 'trust_level' => TrustLevelEnum::Reference]);
    $section = ItemSection::factory()->for($item)->create(['markdown' => 'Refunds take 30 days.']);
    $gapReport = GapReport::query()->create([
        'organisation_id' => $organisation->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id,
        'kind' => 'missing', 'status' => 'open', 'summary' => 'Refund period', 'reported_by_principal_id' => $principal->id,
    ]);
    $plain = app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'gap agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'brain:write', 'brain-review:write'], createdBy: $owner,
    )['plain'];
    $draft = fn (string $path): string => (string) test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_gap_resolve',
        'arguments' => [
            'gap_ids' => [$gapReport->id], 'outcome' => 'draft',
            'change' => ['action' => 'create', 'title' => 'Refunds', 'path' => $path, 'body' => 'Refunds take 30 days.'],
            'citations' => [['item_id' => $item->id, 'anchor' => $section->anchor, 'section_hash' => ItemSection::hashOf($section->markdown), 'quote' => '30 days']],
        ],
    ]], ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])
        ->json('result.content.0.text');

    return [$organisation, $item, $draft];
}

it('saves one draft when two calls answer the same gap at once', function (): void {
    [$organisation, , $draft] = concurrencyGapDraft();
    $first = '';
    $result = raceSessions(function () use ($draft, &$first): void {
        $first = $draft('first.md');
    }, fn (): string => $draft('second.md'));

    expect($first)->toContain('gap_draft_requires_review')
        ->and($result['outcome'])->toStartWith('ok:[invalid_change]')
        ->and(Proposal::query()->where('organisation_id', $organisation->id)->count())->toBe(1);
});

it('decides a repository gap draft without a deadlock against a gap result', function (): void {
    Queue::fake();
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = Source::factory()->for($organisation)->create();
    $proposal = Proposal::factory()->create(['organisation_id' => $organisation->id, 'scope_id' => $organisation->id, 'source_id' => $source->id]);
    $this->actingAs($owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $organisation->id,
    ]);

    // A gap result takes the organisation, then reads the draft of the gap. The decision must wait before it holds the draft.
    $result = raceSessions(
        fn () => Organisation::query()->lockForUpdate()->findOrFail($organisation->id),
        fn (): string => (string) $this->patch(route('review.proposals.update', $proposal), ['status' => 'rejected'])->getStatusCode(),
        fn () => Proposal::query()->sharedLock()->findOrFail($proposal->id),
    );

    expect($result['outcome'])->toBe('ok:302')->and($proposal->fresh()?->status->value)->toBe('rejected');
});

it('withdraws a draft whose source is removed while it is being saved', function (): void {
    [$organisation, $item, $draft] = concurrencyGapDraft();
    $saved = '';

    // The citation holds the source row, so the removal waits and then finds the committed draft.
    $result = raceSessions(function () use ($draft, &$saved): void {
        $saved = $draft('first.md');
    }, function () use ($item): string {
        return (string) DB::transaction(function () use ($item): int {
            Item::query()->whereKey($item->id)->lockForUpdate()->get();
            WithdrawUnsupportedGapDraftsAction::afterRemoval();

            return Item::query()->whereKey($item->id)->delete();
        });
    });

    $proposal = Proposal::query()->where('organisation_id', $organisation->id)->sole();
    expect($saved)->toContain('gap_draft_requires_review')->and($result['outcome'])->toBe('ok:1')
        ->and($proposal->status->value)->toBe('rejected')->and($proposal->body)->toBeNull();
});

it('refuses a draft that waited on the removal of its source', function (): void {
    [$organisation, $item, $draft] = concurrencyGapDraft();

    $result = raceSessions(
        function () use ($organisation, $item): void {
            Organisation::query()->lockForUpdate()->findOrFail($organisation->id);
            Item::query()->whereKey($item->id)->delete();
        },
        fn (): string => $draft('first.md'),
    );

    expect($result['outcome'])->toStartWith('ok:[')->and(Proposal::query()->where('organisation_id', $organisation->id)->exists())->toBeFalse();
});

it('lets a revocation win over the replay hash upgrade, whichever starts first', function (bool $isUpgradeFirst): void {
    ['key' => $key, 'organisation' => $organisation] = concurrencyAgentWithKey();
    $source = Source::factory()->for($organisation)->create(['provider' => SourceProviderEnum::Native]);
    $proposal = Proposal::factory()->for($organisation)->for($source)->create(['scope_id' => $organisation->id, 'api_key_id' => $key->id,
        'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open]);
    $hash = fn (): ?string => DB::table('proposals')->where('id', $proposal->id)->value('replay_hash');
    $held = null;
    $upgrade = function () use ($hash, &$held): void {
        (require database_path('migrations/2026_12_22_210000_add_replay_hash_to_proposals.php'))->up();
        $held = $hash();
    };
    $revoke = function () use ($key): void {
        app(RevokeApiKeyAction::class)->execute($key);
    };

    $result = $isUpgradeFirst ? raceSessions($upgrade, $revoke) : raceSessions($revoke, $upgrade);

    // The upgrade did write a hash when it came first. The revocation waited for it, then cleared it.
    expect($result['outcome'])->toBe('ok:')->and($held !== null)->toBe($isUpgradeFirst)
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($hash())->toBeNull()->and($key->fresh()?->revoked_at)->not->toBeNull();
})->with(['upgrade first' => true, 'revocation first' => false]);

/** Two open proposals of one owner and a call that prepares a set for one of them with any of two keys. @return array{Organisation, User, list<Proposal>, Closure(int, Proposal): string} */
function concurrencyReview(): array
{
    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    $organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($organisation, $owner);
    $proposals = array_map(static fn (string $path): Proposal => Proposal::factory()->for($organisation)->for($native)->create([
        'scope_id' => $organisation->id, 'path' => $path, 'area' => 'inbox', 'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open,
        'body' => "# Note\n\nText.", 'proposed_by_principal_id' => $principal->id, 'client_kind' => 'web', 'frontmatter_changes' => null,
    ]), ['one.md', 'two.md']);
    $keys = array_map(static fn (): string => app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'review agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'brain-review:write'], createdBy: $owner,
    )['plain'], [0, 1]);
    $prepare = fn (int $key, Proposal $proposal): string => (string) test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_review_prepare', 'arguments' => ['decisions' => [['proposal_id' => $proposal->id, 'decision' => 'approve']]],
    ]], ['Authorization' => 'Bearer '.$keys[$key], 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])
        ->json('result.content.0.text');

    return [$organisation, $owner, $proposals, $prepare];
}

function concurrencyConfirm(User $owner): string
{
    $set = ReviewDecisionSet::query()->where('user_id', $owner->id)->latest('id')->firstOrFail();
    app('request')->attributes->remove('instituta.api_key');

    return (string) test()->actingAs($owner)->post(route('review.decisions.confirm', $set), ['entry_ids' => $set->entries()->pluck('id')->all()])->getStatusCode();
}

/** Run one worker delivery after both HTTP and database sessions have committed. */
function runConcurrencyReviewWorker(ReviewDecisionSet $set): void
{
    app()->instance('request', Request::create('/'));
    auth()->forgetGuards();
    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));
}

it('keeps the limit of waiting decision sets when two keys prepare at once', function (): void {
    [$organisation, , [$one, $two], $prepare] = concurrencyReview();
    $prepare(0, $one);
    $prepare(1, $one);

    $result = raceSessions(fn () => $prepare(0, $one), fn (): string => $prepare(1, $two));

    expect($result['outcome'])->toStartWith('ok:[rate_limited]')
        ->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->count())->toBe(3);
});

it('applies nothing when the preparing key is revoked while the confirmation waits', function (): void {
    [$organisation, $owner, [$one], $prepare] = concurrencyReview();
    $prepare(0, $one);
    $key = ApiKey::query()->findOrFail(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole()->api_key_id);

    $result = raceSessions(fn () => app(RevokeApiKeyAction::class)->execute($key), fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Open)
        ->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole()->state)->toBe(ReviewDecisionSetStateEnum::Waiting);
});

it('lets only one of a cancellation and a confirmation win', function (bool $isCancelledFirst): void {
    [$organisation, $owner, [$one], $prepare] = concurrencyReview();
    $prepare(0, $one);
    $set = ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole();
    $cancel = fn (): string => app(CancelReviewDecisionsAction::class)->execute($set, $owner)->state->value;

    $result = $isCancelledFirst
        ? raceSessions($cancel, fn (): string => concurrencyConfirm($owner))
        : raceSessions(fn () => concurrencyConfirm($owner), $cancel);

    expect($result['outcome'])->toBe($isCancelledFirst ? 'ok:302' : 'ok:queued')
        ->and($set->fresh()?->state)->toBe($isCancelledFirst ? ReviewDecisionSetStateEnum::Cancelled : ReviewDecisionSetStateEnum::Queued)
        ->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Open);

    runConcurrencyReviewWorker($set);

    expect($set->fresh()?->state)->toBe($isCancelledFirst ? ReviewDecisionSetStateEnum::Cancelled : ReviewDecisionSetStateEnum::Confirmed)
        ->and($one->fresh()?->status)->toBe($isCancelledFirst ? ProposalStatusEnum::Open : ProposalStatusEnum::Accepted);
})->with(['cancelled first' => true, 'confirmed first' => false]);

it('queues confirmation after the preceding authority transaction commits', function (): void {
    [$organisation, $owner, [$one], $prepare] = concurrencyReview();
    $prepare(0, $one);
    $set = ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole();

    $result = raceSessions(fn () => AccessAuthorityLockService::acquire(DB::connection()), fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and($set->fresh()?->state)->toBe(ReviewDecisionSetStateEnum::Queued)->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Open);

    runConcurrencyReviewWorker($set);

    expect($set->fresh()?->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Accepted);
});

it('applies a decision once when it is made on its own page while the set waits', function (): void {
    [$organisation, $owner, [$one], $prepare] = concurrencyReview();
    $prepare(0, $one);
    $set = ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole();

    $result = raceSessions(function () use ($organisation, $one): void {
        AccessAuthorityLockService::acquire(DB::connection());
        Organisation::query()->lockForUpdate()->findOrFail($organisation->id);
        $one->forceFill(['status' => ProposalStatusEnum::Rejected, 'body' => null])->save();
    }, fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($set->fresh()?->state)->toBe(ReviewDecisionSetStateEnum::Queued);

    runConcurrencyReviewWorker($set);

    expect($set->fresh()?->state)->toBe(ReviewDecisionSetStateEnum::Stale)->and($one->fresh()?->status)->toBe(ProposalStatusEnum::Rejected);
});

/**
 * An administrator, a member, a custom role and a call that prepares an admin change (#812).
 *
 * @return array{organisation: Organisation, owner: User, member: User, role: Role, prepare: Closure(string, array<string, mixed>): string}
 */
function concurrencyAdminChange(): array
{
    config(['instituta.mcp.enabled' => true]);
    Notification::fake();
    test()->seed([PermissionSeeder::class, RoleSeeder::class]);
    $organisation = Organisation::factory()->create();
    [$owner, $member] = User::factory()->count(2)->create()->all();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($member, $organisation, RoleEnum::Member);
    assignOrganisationRole($owner, 'admin', $organisation->id);
    assignOrganisationRole($member, 'reader', $organisation->id);
    $role = new Role;
    $role->organisation_id = $organisation->id;
    app(SaveRoleAction::class)->execute($role, 'Editor '.$organisation->id, ['can-show-users']);
    $plain = app(CreateApiKeyAction::class)->execute(principal: $principal, name: 'Admin agent', scopeType: ScopeTypeEnum::Organisation, scopeId: $organisation->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal, scopes: ['brain:read', 'admin:write'], createdBy: $owner)['plain'];
    $prepare = fn (string $kind, array $entry): string => (string) test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
        'name' => 'instituta_admin_prepare', 'arguments' => ['kind' => $kind, 'entries' => [$entry]],
    ]], ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25'])
        ->json('result.structuredContent.decision_set_id');

    return ['organisation' => $organisation, 'owner' => $owner, 'member' => $member, 'role' => $role, 'prepare' => $prepare];
}

it('applies no access change that means something else after the confirmation waited', function (string $case): void {
    ['organisation' => $organisation, 'owner' => $owner, 'member' => $member, 'role' => $role, 'prepare' => $prepare] = concurrencyAdminChange();
    $case === 'invitation' ? $prepare('invite_user', ['email' => 'nora@harbor.test', 'roles' => [$role->name]])
        : $prepare('change_user_roles', ['user_id' => $member->public_id, 'add_roles' => [$role->name]]);

    // The role gains a permission, or the person another role, while the confirmation already has its snapshot.
    $result = raceSessions(fn () => $case === 'other role'
        ? assignOrganisationRole($member, 'admin', $organisation->id) && AccessAuthorityLockService::acquire(DB::connection(), shouldAdvance: false)
        : app(SaveRoleAction::class)->execute($role, $role->name, ['can-show-users', 'can-edit-users']), fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')
        ->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole()->state)->toBe(ReviewDecisionSetStateEnum::Stale)
        ->and(OrganisationInvitation::query()->where('organisation_id', $organisation->id)->count())->toBe(0)
        ->and(DB::table('model_has_roles')->where('role_id', $role->id)->count())->toBe(0);
})->with(['invitation', 'role of a person', 'other role']);

it('invites once when the same set is confirmed twice at once', function (): void {
    ['organisation' => $organisation, 'owner' => $owner, 'role' => $role, 'prepare' => $prepare] = concurrencyAdminChange();
    $prepare('invite_user', ['email' => 'nora@harbor.test', 'roles' => [$role->name]]);

    $result = raceSessions(fn (): string => concurrencyConfirm($owner), fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')
        ->and(OrganisationInvitation::query()->where('organisation_id', $organisation->id)->count())->toBe(1)
        ->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed);
});

it('stores one set when the same admin change is prepared twice at once', function (): void {
    ['organisation' => $organisation, 'role' => $role, 'prepare' => $prepare] = concurrencyAdminChange();
    $entry = ['email' => 'nora@harbor.test', 'roles' => [$role->name]];
    $first = null;

    $result = raceSessions(function () use ($prepare, $entry, &$first): void {
        $first = $prepare('invite_user', $entry);
    }, fn (): string => $prepare('invite_user', $entry));

    expect($result['outcome'])->toBe('ok:'.$first)->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->count())->toBe(1);
});

it('shortens no retention that changed while the confirmation waited', function (): void {
    ['organisation' => $organisation, 'owner' => $owner, 'prepare' => $prepare] = concurrencyAdminChange();
    DB::table('model_has_roles')->where('model_id', $owner->id)->delete();
    grantInstanceSuperAdmin($owner);
    app(SettingsRepositoryService::class)->save(['activity_retention_days' => 730, 'activity_keep_latest' => 5000, 'activity_max_rows' => null]);
    $prepare('shorten_retention', ['retention' => [['key' => 'activity_retention_days', 'value' => 400, 'expected_value' => 730]]]);

    $result = raceSessions(fn () => app(SettingsRepositoryService::class)->save(['activity_retention_days' => 1000]), fn (): string => concurrencyConfirm($owner));

    expect($result['outcome'])->toBe('ok:302')->and((new SettingsRepositoryService)->activityRetentionDays())->toBe(1000)
        ->and(ReviewDecisionSet::query()->where('organisation_id', $organisation->id)->sole()->state)->toBe(ReviewDecisionSetStateEnum::Stale);
});

it('lets a reviewer decision wait for a keyed gap report of the same person', function (string $decision): void {
    config(['instituta.mcp.enabled' => true]);
    $this->withoutVite();
    $organisation = Organisation::factory()->create();
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $organisation->id));
    $evidence = LessonEvidenceFixture::create($source);
    $issue = fn (Principal $holder): array => app(CreateApiKeyAction::class)->execute(
        principal: $holder, name: 'lesson agent', scopeType: ScopeTypeEnum::Product, scopeId: $product->id,
        role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal,
        scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value],
    );
    $issued = $issue($principal);
    // Someone else proposes, so an approval does not lock the reviewer through the proposing key.
    $colleague = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $proposalId = $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => 'A return reply was drafted using the product help article.', 'what_happened' => 'The draft omitted the eligibility condition.',
        'takeaway' => 'Check return eligibility before replying to a customer.', 'scope' => ['product_id' => $product->id],
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
    ]]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$issue($colleague)['plain']])->json('result.structuredContent.id');
    $this->flushHeaders()->actingAs($owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);
    $hash = $this->get(route('review.proposals.show', $proposalId))->viewData('page')['props']['lesson']['review_hash'];
    $decide = fn (string $status): string => (string) $this->patch(route('review.proposals.update', $proposalId), [
        'status' => $status, ...($status === 'accepted' ? ['is_lesson_removing_check' => false, 'lesson_review_hash' => $hash] : []),
    ])->assertSessionHasNoErrors()->status();
    if ($decision === 'ending') {
        $decide('accepted');
    }

    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $product->id);
    $retry = new IdempotencyKeyData(Str::uuid7()->toString(), hash('sha256', 'gap'));
    // The report holds the person first. A decision that took the organisation first would deadlock its insert.
    $result = raceSessions(
        fn () => app(IdempotencyKeyService::class)->bindable($issued['key'], $retry),
        fn (): string => $decision === 'ending'
            ? (string) $this->post(route('review.proposals.lesson.end', $proposalId), ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'])
                ->assertSessionHasNoErrors()->status()
            : $decide($decision),
        fn () => app(ReportGapAction::class)->execute($perimeter, $issued['key'], new ReportGapData(GapReportKindEnum::Missing, 'Document return eligibility.'), 'api', $retry),
    );

    expect($result['outcome'])->toBe('ok:302')->and($result['elapsed_us'])->toBeGreaterThanOrEqual(CONCURRENCY_HOLD_MICROSECONDS)
        ->and(GapReport::query()->where('idempotency_key', $retry->key)->count())->toBe(1)
        ->and(Proposal::query()->findOrFail($proposalId)->status->value)->toBe($decision === 'rejected' ? 'rejected' : 'accepted')
        ->and(DB::table('agent_lesson_endings')->count())->toBe($decision === 'ending' ? 1 : 0);
})->with(['ending', 'accepted', 'rejected']);
