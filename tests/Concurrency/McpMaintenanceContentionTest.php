<?php

declare(strict_types=1);

use App\Actions\ForgetAdminChangeDetailsAction;
use App\Actions\TouchApiKeyUsageAction;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\AdminChangeKindEnum;
use App\Enums\ReviewDecisionEnum;
use App\Enums\ReviewDecisionPurposeEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Exercises concurrent InnoDB sessions.');
    }

    config(['database.connections.maintenance_lock_holder' => DB::connection()->getConfig()]);
    $this->lockHolder = DB::connection('maintenance_lock_holder');
    $this->originalLockWait = (int) DB::scalar('select @@session.innodb_lock_wait_timeout');
    DB::statement('set session innodb_lock_wait_timeout = 1');
});

afterEach(function (): void {
    if (($this->lockHolder ?? null) instanceof Connection) {
        $this->lockHolder->rollBack();
        DB::purge('maintenance_lock_holder');
        DB::statement('set session innodb_lock_wait_timeout = '.$this->originalLockWait);
    }
});

it('forgets expired change details while another expired entry is locked and picks it up on the next sweep', function (): void {
    $key = ApiKey::factory()->create(['organisation_id' => Organisation::factory()->create()->id]);
    $set = ReviewDecisionSet::query()->forceCreate([
        'organisation_id' => $key->organisation_id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $key->organisation_id,
        'api_key_id' => $key->id,
        'user_id' => User::factory()->create()->id,
        'state' => ReviewDecisionSetStateEnum::Waiting,
        'purpose' => ReviewDecisionPurposeEnum::Admin,
        'entries_count' => 2,
        'expires_at' => now()->subMinute(),
    ]);
    $entries = [];
    foreach (['locked@example.test', 'available@example.test'] as $position => $email) {
        $entries[] = ReviewDecisionEntry::query()->forceCreate([
            'organisation_id' => $set->organisation_id,
            'review_decision_set_id' => $set->id,
            'decision' => ReviewDecisionEnum::Approve,
            'kind' => AdminChangeKindEnum::InviteUser,
            'digest' => str_repeat('a', 64),
            'position' => $position,
            'payload' => ['email' => $email],
        ]);
    }
    [$lockedEntry, $availableEntry] = $entries;

    $this->lockHolder->beginTransaction();
    $this->lockHolder->table('review_decision_entries')->where('id', $lockedEntry->id)->lockForUpdate()->first();

    $forgetDetails = app(ForgetAdminChangeDetailsAction::class);
    expect($forgetDetails->execute())->toBe(1)
        ->and($availableEntry->fresh()->payload)->toBeNull()
        ->and($lockedEntry->fresh()->payload)->not->toBeNull();

    $this->lockHolder->rollBack();
    expect($forgetDetails->execute())->toBe(1)
        ->and($lockedEntry->fresh()->payload)->toBeNull()
        ->and($forgetDetails->execute())->toBe(0);
});

it('skips a contended usage stamp and records it on the next use', function (): void {
    Exceptions::fake();
    $key = ApiKey::factory()->create();
    $this->lockHolder->beginTransaction();
    $this->lockHolder->table('api_keys')->where('id', $key->id)->lockForUpdate()->first();

    $touchUsage = app(TouchApiKeyUsageAction::class);
    $touchUsage->execute($key);

    expect($key->fresh()->last_used_at)->toBeNull();
    Exceptions::assertNothingReported();

    $this->lockHolder->rollBack();
    $touchUsage->execute($key);

    expect($key->fresh()->last_used_at)->not->toBeNull();
});
