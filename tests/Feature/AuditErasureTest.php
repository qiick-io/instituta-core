<?php

declare(strict_types=1);

use App\Actions\DeleteUserAction;
use App\Actions\EraseActivityAction;
use App\Actions\EraseActivityBatchAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PurgeActivityAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\ErasureRequestStatusEnum;
use App\Jobs\EraseActivityJob;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\ErasureRequest;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\ActivityErasureBatchService;
use App\Services\ActivityEventLoggerService;
use App\Services\Dashboard\DashboardOverviewMetricsService;
use App\Services\PendingErasureMaskService;
use App\Services\PersonalDataExportService;
use App\Services\SettingsRepositoryService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/** An account with a key held by an agent it owns, and one audit row per way a row can be theirs. */
beforeEach(function (): void {
    $this->allowSyntheticActivityEvents('legacy prompt', 'durable', 'agent', 'other', 'held');
    useSharedLockStore();
    $this->organisation = Organisation::factory()->create();
    $this->person = User::factory()->create(['first_name' => 'Zelda', 'last_name' => 'Quill', 'email' => 'zelda.quill@example.com', 'username' => 'zeldaquill', 'last_login_ip' => '203.0.113.9']);
    $principal = Principal::factory()->create(['user_id' => $this->person->id, 'organisation_id' => $this->organisation->id, 'name' => 'Zelda Quill']);
    $agent = Principal::factory()->create(['user_id' => null, 'type' => 'agent', 'owner_principal_id' => $principal->id, 'organisation_id' => $this->organisation->id]);
    $this->agentKey = ApiKey::factory()->create(['owner_principal_id' => $agent->id, 'organisation_id' => $this->organisation->id, 'created_by' => $this->person->id]);
    $this->other = User::factory()->create();

    activity('ai')->causedBy($this->person)->event('legacy prompt')->withProperties(['organisation_id' => $this->organisation->id, 'prompt' => 'My salary is secret'])->log('legacy prompt');
    app(ActivityEventLoggerService::class)->logDurably('settings', 'durable', 'Changed by Zelda Quill', $this->person, ['organisation_id' => $this->organisation->id, 'name' => 'Zelda Quill', 'last_login_ip' => '203.0.113.9']);
    request()->attributes->set('instituta.api_key', $this->agentKey);
    activity('brain')->event('agent')->withProperties(['organisation_id' => $this->organisation->id, 'note' => 'for zelda.quill@example.com'])->log('agent');
    request()->attributes->remove('instituta.api_key');
    activity('default')->causedBy($this->other)->event('other')->withProperties(['name' => 'Someone Else'])->log('other');
    activity('default')->causedBy($this->person)->event('held')->withProperties(['email' => 'zelda.quill@example.com'])->log('held');
    DB::table('activity_log')->where('event', 'held')->update(['retain_until' => now('UTC')->addYear()]);
});

it('erases a person from sealed activity, leaves legal holds alone and keeps the chains verifiable', function (): void {
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $row = static fn (string $event): object => DB::table('activity_log')->where('event', $event)->sole();
    $held = $row('held');
    $other = $row('other');
    expect($held->content_hash)->not->toBeNull()
        ->and($row('durable')->chain_key)->toBe($this->organisation->id)
        ->and($row('agent')->owner_principal_public_id)->not->toBeNull();

    app(DeleteUserAction::class)->execute($this->person);

    expect($row('held'))->toEqual($held)->and($row('other'))->toEqual($other);

    $erased = DB::table('activity_log')->whereNotIn('event', ['held', 'other'])->get();
    foreach (['zeldaquill', 'zelda.quill', 'My salary is secret', '203.0.113.9'] as $value) {
        expect($erased->toJson())->not->toContain($value);
    }
    expect($row('legacy prompt')->anonymised_at)->not->toBeNull()
        ->and($row('durable')->description)->toBe('Changed by Zelda Quill')
        ->and(json_decode($row('durable')->properties, true)['name'])->toBe('erased')
        ->and(json_decode($row('agent')->properties, true)['api_key_prefix'])->toBe('erased')
        ->and(DB::table('activity_log')->where('is_erasure_record', true)->count())->toBe(1);

    $this->artisan('audit:verify')->assertSuccessful();
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('finishes erasing known identifiers on held entries when the hold ends', function (): void {
    DB::table('activity_log')->where('event', 'held')->update(['description' => 'Approved by Zelda Quill']);
    DB::table('activity_log')->where('event', 'agent')->update(['retain_until' => now('UTC')->addMonth()]);
    $this->travel(10)->minutes();
    $this->artisan('audit:seal')->assertSuccessful();
    $row = static fn (string $event): object => DB::table('activity_log')->where('event', $event)->sole();
    $before = [$row('held'), $row('agent')];

    app(DeleteUserAction::class)->execute($this->person);
    app(EraseActivityAction::class)->resume();

    expect([$row('held'), $row('agent')])->toEqual($before)
        ->and((string) DB::table('erasure_requests')->sole()->subject)->not->toContain('Zelda')
        ->and(erasurePendingAt($this->person))->not->toBeNull();

    // Only the agent row is free: the other hold still needs the request.
    $this->travel(2)->months();
    app(EraseActivityAction::class)->resume();
    expect(json_encode($row('agent')))->not->toContain('zelda.quill')
        ->and($row('held'))->toEqual($before[0])
        ->and(ErasureRequest::query()->sole()->completed_at)->toBeNull();

    $this->travel(2)->years();
    app(EraseActivityAction::class)->resume();
    expect($row('held')->description)->toBe('Approved by Zelda Quill')
        ->and(json_decode($row('held')->properties, true)['email'])->toBe('erased')
        ->and(ErasureRequest::query()->sole()->only(['status', 'subject', 'resume_after']))->toBe(['status' => ErasureRequestStatusEnum::Completed, 'subject' => null, 'resume_after' => null])
        ->and(erasurePendingAt($this->person))->toBeNull();
    $this->artisan('audit:verify')->assertSuccessful();
});

it('keeps an entry of a deleted person masked when the purge has only removed its visitor details', function (): void {
    // The package defaults, also when a developer's own .env keeps the visitor details.
    config(['audit.retention' => []]);
    Queue::fake();
    useSharedLockStore();
    app(SettingsRepositoryService::class)->save(['activity_max_rows' => null]);
    $entry = DB::table('activity_log')->where('event', 'durable');
    (clone $entry)->update(['retain_until' => now('UTC')->addMonth(), 'created_at' => now('UTC')->subDays(800), 'properties' => json_encode(['ip' => '203.0.113.9'])]);
    app(DeleteUserAction::class)->execute($this->person);
    // Waits for the legal hold of another entry, after passing this one while it was held too.
    app(EraseActivityBatchAction::class)->execute(ErasureRequest::query()->sole()->id);
    (clone $entry)->update(['retain_until' => null]);

    app(PurgeActivityAction::class)->execute();

    $purged = (clone $entry)->sole();
    expect($purged->anonymised_at)->not->toBeNull()->and($purged->description)->toContain('Zelda');
    $shown = Activity::query()->where('event', 'durable')->get();
    app(PendingErasureMaskService::class)->mask($shown, []);
    expect($shown->sole()->description)->toBe('erased');
});

it('closes the request with a proof that names nobody when nothing is under legal hold', function (): void {
    DB::table('activity_log')->where('event', 'held')->update(['causer_id' => $this->other->id, 'causer_type' => User::class, 'properties' => '{}']);

    app(DeleteUserAction::class)->execute($this->person);

    $request = ErasureRequest::query()->sole();
    $completed = DB::table('activity_log')->where('event', EraseActivityBatchAction::COMPLETED_EVENT)->sole();
    expect($request->status)->toBe(ErasureRequestStatusEnum::Completed)->and($request->subject)->toBeNull()
        ->and(json_decode($completed->properties, true))->toMatchArray(['erasure_request_id' => $request->id, 'anonymised_entries' => $request->steps[ActivityErasureBatchService::STEP]['anonymised']])
        ->and($completed->causer_id)->toBeNull()->and($completed->subject_id)->toBeNull();
});

function erasurePendingAt(User $person): ?string
{
    return DB::table('users')->where('id', $person->id)->value('erasure_pending_at');
}

/** More entries than two batches hold. */
function longHistory(User $person): int
{
    $entry = (array) DB::table('activity_log')->where('event', 'durable')->sole();
    unset($entry['id'], $entry['chain_partition']);
    $entry['description'] = 'Changed by '.$person->email;
    $count = 2 * ActivityErasureBatchService::BATCH_SIZE + 5;
    foreach (array_chunk(range(1, $count), 100) as $numbers) {
        DB::table('activity_log')->insert(array_map(static fn (int $number): array => [...$entry, 'public_id' => (string) Str::uuid7(), 'event' => 'history'], $numbers));
    }

    return $count;
}

it('revokes access at once and leaves the activity to batches that resume after an interruption', function (): void {
    $this->allowSyntheticActivityEvents('history');
    Queue::fake();
    DB::table('activity_log')->update(['retain_until' => null]);
    longHistory($this->person);
    app(DeleteUserAction::class)->execute($this->person);

    $request = ErasureRequest::query()->sole();
    Queue::assertPushed(EraseActivityJob::class, fn (EraseActivityJob $job): bool => $job->erasureRequestId === $request->id);
    $named = fn (): int => DB::table('activity_log')->where('event', 'history')->where('description', 'like', '%zelda.quill@example.com%')->count();
    expect($this->agentKey->refresh()->revoked_at)->not->toBeNull()
        ->and($this->person->refresh()->email)->toEndWith('@example.invalid')
        ->and(erasurePendingAt($this->person))->not->toBeNull()
        ->and($named())->toBe(2 * ActivityErasureBatchService::BATCH_SIZE + 5);

    // One batch commits. The next one fails before it can save anything.
    $batch = app(EraseActivityBatchAction::class);
    expect($batch->execute($request->id))->toBeTrue();
    $left = $named();
    $this->artisan('audit:verify')->assertSuccessful();
    $isFailing = true;
    DB::listen(function (QueryExecuted $query) use (&$isFailing): void {
        if ($isFailing && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'erasure_requests')) {
            throw new RuntimeException('The worker was killed.');
        }
    });
    expect(fn () => $batch->execute($request->id))->toThrow(RuntimeException::class);
    $isFailing = false;
    (new EraseActivityJob($request->id))->failed(null);
    expect($named())->toBe($left)
        ->and($request->refresh()->only(['status', 'attempts', 'last_error_code']))->toBe(['status' => ErasureRequestStatusEnum::Failed, 'attempts' => 1, 'last_error_code' => 'job_failed']);

    // The schedule finds it an hour later, and running it again changes nothing more.
    $this->travel(61)->minutes();
    app(EraseActivityAction::class)->resume();
    Queue::assertPushed(EraseActivityJob::class, 2);
    (new EraseActivityJob($request->id))->handle($batch);
    $rows = DB::table('activity_log')->orderBy('id')->get()->all();
    (new EraseActivityJob($request->id))->handle($batch);
    app(EraseActivityAction::class)->resume();

    expect(DB::table('activity_log')->orderBy('id')->get()->all())->toEqual($rows)
        ->and($named())->toBe(0)->and($request->refresh()->status)->toBe(ErasureRequestStatusEnum::Completed)
        ->and(erasurePendingAt($this->person))->toBeNull();
    Queue::assertPushed(EraseActivityJob::class, 2);
    $this->artisan('audit:verify')->assertSuccessful();
});

it('reports a deadlock inside a batch without the names it was erasing', function (): void {
    Queue::fake();
    app(DeleteUserAction::class)->execute($this->person);
    DB::listen(function (QueryExecuted $query): void {
        if (preg_match('/^update .activity_log./', $query->sql) === 1) {
            throw new QueryException('sqlite', $query->sql, ['Zelda Quill'], new PDOException('Deadlock found when trying to get lock'));
        }
    });

    expect(fn () => app(EraseActivityBatchAction::class)->execute(ErasureRequest::query()->sole()->id))
        ->toThrow(RuntimeException::class, 'The activity erasure could not complete a database operation.');
});

it('never takes the lock of access changes while it erases activity', function (): void {
    Queue::fake();
    app(DeleteUserAction::class)->execute($this->person);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    (new EraseActivityJob(ErasureRequest::query()->sole()->id))->handle(app(EraseActivityBatchAction::class));

    expect(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'access_locks')))->toBe([]);
});

it('stops without a retry when no key opens the snapshot, and says so without a name', function (): void {
    Queue::fake();
    app(DeleteUserAction::class)->execute($this->person);
    DB::table('erasure_requests')->update(['subject' => 'from another key']);
    $request = ErasureRequest::query()->sole();

    expect(app(EraseActivityBatchAction::class)->execute($request->id))->toBeFalse()
        ->and($request->refresh()->only(['status', 'last_error_code']))->toBe(['status' => ErasureRequestStatusEnum::Failed, 'last_error_code' => EraseActivityBatchAction::SNAPSHOT_UNREADABLE]);
    $this->travel(2)->hours();
    app(EraseActivityAction::class)->resume();
    Queue::assertPushed(EraseActivityJob::class, 1);
});

it('takes over an erasure that waited for a legal hold in the previous release', function (): void {
    $migration = require database_path('migrations/2026_12_23_140000_add_resumable_account_erasure.php');
    $migration->down();
    DB::table('held_activity_erasures')->insert(['id' => $id = (string) Str::uuid7(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(), 'subject' => Crypt::encryptString(json_encode([
        'user_id' => (string) $this->person->id, 'user_public_id' => $this->person->public_id, 'public_ids' => [], 'identifiers' => ['Zelda Quill'],
    ]))]);
    $migration->up();

    app(EraseActivityAction::class)->resume();

    $entry = DB::table('activity_log')->where('event', 'durable')->sole();
    expect($entry->description)->toBe('Changed by Zelda Quill')
        ->and(json_decode($entry->properties, true)['name'])->toBe('erased')
        ->and(ErasureRequest::query()->findOrFail($id)->resume_after)->not->toBeNull();
});

it('snapshots only verified contacts for the audit job', function (bool $hasVerifiedEmail): void {
    Queue::fake();
    if (! $hasVerifiedEmail) {
        $this->person->forceFill(['email_verified_at' => null])->saveQuietly();
    }

    app(DeleteUserAction::class)->execute($this->person);

    $subject = ErasureRequest::query()->sole()->readableSubject();
    expect($subject['contact_identifiers'])->toBe($hasVerifiedEmail ? ['zelda.quill@example.com', '203.0.113.9'] : ['203.0.113.9']);
})->with([true, false]);

it('uses audit relationships to select entries and removes only known identifiers from shared text', function (): void {
    $this->allowSyntheticActivityEvents('linked note', 'unlinked note');

    $text = 'Zelda Quill (zeldaquill) at ZELDA.QUILL@EXAMPLE.COM from 203.0.113.9 for '.$this->person->public_id;
    activity()->causedBy($this->person)->performedOn($this->other)->event('linked note')->log($text);
    activity()->causedBy($this->other)->event('unlinked note')->log($text);
    $unlinked = DB::table('activity_log')->where('event', 'unlinked note')->sole();

    app(DeleteUserAction::class)->execute($this->person);

    expect(DB::table('activity_log')->where('event', 'linked note')->sole()->description)->toBe('Zelda Quill (zeldaquill) at erased from erased for erased')
        ->and(DB::table('activity_log')->where('event', 'unlinked note')->sole())->toEqual($unlinked);
});

it('shows a deleted person as erased on every surface until the job has finished', function (bool $isReadable): void {
    $this->allowSyntheticActivityEvents('reviewed', 'nested', 'mine');
    Queue::fake();
    Log::spy();
    $viewer = User::factory()->create(['first_name' => 'Olive', 'last_name' => 'Owner']);
    app(GrantOrganisationAccessAction::class)->execute($viewer, $this->organisation, RoleEnum::Owner);
    activity('brain')->causedBy($this->person)->performedOn($viewer)->event('reviewed')->withProperties(['organisation_id' => $this->organisation->id, 'ip' => '203.0.113.9'])->log('Reviewed by zelda.quill@example.com');
    $nested = Principal::factory()->create(['user_id' => null, 'type' => 'agent', 'owner_principal_id' => $this->agentKey->owner_principal_id, 'organisation_id' => $this->organisation->id]);
    $this->nestedKey = ApiKey::factory()->create(['owner_principal_id' => $nested->id, 'organisation_id' => $this->organisation->id, 'created_by' => $this->person->id, 'name' => 'Laptop of Zelda']);
    activity('brain')->performedOn($this->nestedKey)->event('nested')->withProperties(['organisation_id' => $this->organisation->id])->log('Nested agent of zelda.quill@example.com');
    activity('brain')->causedBy($viewer)->event('mine')->withProperties(['organisation_id' => $this->organisation->id])->log('Written by Olive');
    DB::table('activity_log')->where('event', 'durable')->update([
        'retain_until' => now('UTC')->addMonth(), 'attribute_changes' => json_encode(['attributes' => ['email' => 'zelda.quill@example.com']]),
    ]);
    $this->actingAs($viewer)->withoutVite();
    $export = fn (string $format): string => $this->get(route('activity.export', ['format' => $format]))->assertOk()->streamedContent();
    $entries = ['legacy prompt', 'durable', 'reviewed', 'nested', 'mine'];
    $latest = function () use ($viewer, $entries): ?array {
        // The card shows the newest entries only, so leave out what the deletion and the exports logged.
        DB::table('activity_log')->whereNotIn('event', $entries)->delete();

        return app(DashboardOverviewMetricsService::class)->latestActivity($viewer);
    };
    $surfaces = fn (): array => [
        'dashboard' => json_encode($latest()),
        'page' => json_encode($this->get(route('activity.index'))->assertOk()->viewData('page')['props']['activityLogs']),
        'csv' => $export('csv'),
        'json' => $export('json'),
        'export of another person' => json_encode(app(PersonalDataExportService::class)->export($viewer, 'profile')),
    ];
    $matches = fn (): int => $this->get(route('activity.index', ['search' => 'Quill']))->viewData('page')['props']['activityLogs']['meta']['total'];
    $expectMasked = function () use ($surfaces, $matches): void {
        foreach ($surfaces() as $surface => $output) {
            $leaked = array_filter(['zelda', 'quill', '203.0.113.9', 'salary'], fn (string $value): bool => str_contains(strtolower($output), $value));
            expect([$surface => $leaked])->toBe([$surface => []])->and($output)->toContain('Written by Olive');
        }
        expect($matches())->toBe(0);
    };
    foreach ($surfaces() as $output) {
        expect(strtolower($output))->toContain('zelda');
    }
    expect($matches())->toBeGreaterThan(0);

    // Deleted, and no entry rewritten yet.
    app(DeleteUserAction::class)->execute($this->person);
    expect(DB::table('activity_log')->where('description', 'like', '%Zelda%')->exists())->toBeTrue();
    $expectMasked();

    if (! $isReadable) {
        // Nobody can tell whose entries these are, so whatever can be theirs stays hidden.
        DB::table('erasure_requests')->update(['subject' => 'from another key']);
        $expectMasked();
        app(EraseActivityBatchAction::class)->execute(ErasureRequest::query()->sole()->id);
        Log::shouldHaveReceived('critical')->once();
        expect(ErasureRequest::query()->sole()->last_error_code)->toBe(EraseActivityBatchAction::SNAPSHOT_UNREADABLE);
        $this->travel(2)->months();
        $expectMasked();

        return;
    }

    // The job has passed and waits for a legal hold: the held entry keeps its text, and what is scrubbed shows as stored.
    app(EraseActivityBatchAction::class)->execute(ErasureRequest::query()->sole()->id);
    expect(DB::table('activity_log')->where('event', 'durable')->sole()->description)->toBe('Changed by Zelda Quill');
    $expectMasked();
    expect($surfaces()['page'])->toContain('legacy prompt', 'Reviewed by erased');

    // The hold has ended, and the job has not run again.
    $this->travel(2)->months();
    $expectMasked();
    app(EraseActivityBatchAction::class)->execute(ErasureRequest::query()->sole()->id);
    $completed = $surfaces();
    foreach ($completed as $output) {
        expect($output)->not->toContain('zelda.quill@example.com', '203.0.113.9', 'My salary is secret', 'Laptop of Zelda');
    }
    expect($completed['page'])->toContain('Changed by Zelda Quill')->and($matches())->toBe(1);
})->with(['a readable snapshot' => true, 'an unreadable snapshot' => false]);
