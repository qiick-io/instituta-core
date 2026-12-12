<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RotateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\PrincipalLifecycleService;
use Illuminate\Support\Facades\DB;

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
 * commits once the second session waits on a lock, and returns what $waiter reported.
 *
 * @return array{outcome: string, elapsed_us: int}
 */
function raceSessions(Closure $holder, Closure $waiter): array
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
        && preg_match('/^update |for update$/', strtolower(trim((string) $thread->Info))) === 1)) {
        if (time() > $deadline) {
            posix_kill($pid, SIGKILL);
            DB::rollBack();
            throw new RuntimeException('The second session never waited on a lock.');
        }

        usleep(10_000);
    }

    usleep(CONCURRENCY_HOLD_MICROSECONDS);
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
