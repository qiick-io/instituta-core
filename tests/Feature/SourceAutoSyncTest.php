<?php

declare(strict_types=1);

use App\Actions\QueueSourceSyncAction;
use App\Brain\Enums\TrustLevelEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\EmbedItemSectionJob;
use App\Jobs\RewriteSourceScopeJob;
use App\Jobs\SyncSourceJob;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\PersonalDataExportService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncScheduleService;
use App\Services\SourceSyncService;
use App\Services\SourceWebhookService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\SeenWebhookIdStoreContract;
use Qiick\Outbound\Testing\FakeSeenWebhookIdStore;
use Qiick\Outbound\Webhooks\StandardWebhookSigner;
use Qiick\Outbound\Webhooks\StandardWebhookVerifier;
use Qiick\Outbound\Webhooks\WebhookException;
use Qiick\Outbound\Webhooks\WebhookIdClaim;
use Qiick\Outbound\Webhooks\WebhookSecret;

/**
 * The index stays fresh without a person running `instituta:sync` (#199).
 */
function fakeLocalCommit(string $commit): void
{
    Process::fake(function (PendingProcess $process) use ($commit) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return str_contains($command, 'rev-parse') ? Process::result(output: $commit."\n") : Process::result();
    });
}

it('recovers a stale move before scheduling another sync of the same source', function (): void {
    Queue::fake();
    $source = Source::factory()->github()->create(['sync_interval_minutes' => 15]);
    $rewriteId = Str::uuid7()->toString();
    $source->forceFill([
        'scope_rewrite_id' => $rewriteId,
        'updated_at' => now()->subHour(),
    ])->save();

    $this->artisan('instituta:sync-due')->assertSuccessful();

    Queue::assertPushed(RewriteSourceScopeJob::class, fn (RewriteSourceScopeJob $job): bool => $job->sourceId === $source->id && $job->rewriteId === $rewriteId);
    Queue::assertNotPushed(SyncSourceJob::class);
});

it('keeps the uniqueness lease beyond the stale threshold and excludes terminal moves from recovery', function (): void {
    Queue::fake();
    $source = Source::factory()->github()->create(['sync_interval_minutes' => 15]);
    $rewriteId = Str::uuid7()->toString();
    $source->forceFill(['scope_rewrite_id' => $rewriteId])->save();
    $move = new RewriteSourceScopeJob($source->id, $rewriteId);
    $unique = new UniqueLock(Cache::store());
    expect($unique->acquire($move))->toBeTrue();

    $this->travel(RewriteSourceScopeJob::STALE_AFTER_SECONDS + 1)->seconds();
    $this->artisan('instituta:sync-due')->assertSuccessful();
    Queue::assertNothingPushed();

    $unique->release($move);
    $source->forceFill(['scope_rewrite_failed_reason' => 'move_invalid_revision'])->save();
    $this->travel(RewriteSourceScopeJob::STALE_AFTER_SECONDS + 1)->seconds();
    $this->artisan('instituta:sync-due')->assertSuccessful();
    Queue::assertNothingPushed();
});

/**
 * A local source on a temporary copy of the native fixture that looks like a git checkout.
 */
function gitLikeLocalSource(Organisation $organisation): Source
{
    $path = storage_path('framework/testing/autosync-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $path);
    File::ensureDirectoryExists($path.'/.git');

    return app(SourceRegistryService::class)->add(
        organisation: $organisation,
        name: 'Auto sync fixture',
        provider: SourceProviderEnum::Local,
        localPath: $path,
        ref: null,
        path: null,
        isShared: true,
    );
}

afterEach(function (): void {
    foreach (File::glob(storage_path('framework/testing/autosync-*')) as $directory) {
        File::deleteDirectory($directory);
    }
});

it('gives remote sources the default sync interval and local ones none, unless told otherwise', function (): void {
    $organisation = Organisation::factory()->create();
    $registry = app(SourceRegistryService::class);

    $github = $registry->add($organisation, 'Remote', SourceProviderEnum::Github, remoteUrl: 'https://github.com/example/brain');
    $local = $registry->add($organisation, 'Folder', SourceProviderEnum::Local, localPath: base_path('tests/Unit/Brain/Fixtures/native'));
    $remoteOff = $registry->add($organisation, 'Remote off', SourceProviderEnum::Git, remoteUrl: 'https://github.com/example/brain.git', syncIntervalMinutes: 0);

    expect($github->sync_interval_minutes)->toBe(SourceRegistryService::DEFAULT_SYNC_INTERVAL_MINUTES)
        ->and($local->sync_interval_minutes)->toBeNull()
        ->and($remoteOff->sync_interval_minutes)->toBeNull();
});

it('finds the sources whose interval has passed and queues them unforced', function (): void {
    Queue::fake();
    $this->travelTo(now()->startOfMinute());

    $neverSynced = Source::factory()->create(['sync_interval_minutes' => 15, 'last_synced_at' => null]);
    $stale = Source::factory()->create(['sync_interval_minutes' => 15, 'last_synced_at' => now()->subMinutes(20), 'sync_status' => SyncStatusEnum::Failed]);
    Source::factory()->create(['sync_interval_minutes' => 15, 'last_synced_at' => now()->subMinutes(5)]);
    Source::factory()->create(['sync_interval_minutes' => 15, 'last_synced_at' => now()->subMinutes(20), 'sync_status' => SyncStatusEnum::Syncing]);
    Source::factory()->create(['sync_interval_minutes' => null, 'last_synced_at' => null]);

    expect(app(SourceSyncScheduleService::class)->dueSources(now())->pluck('id')->sort()->values()->all())
        ->toBe(collect([$neverSynced->id, $stale->id])->sort()->values()->all());

    $this->artisan('instituta:sync-due')->expectsOutputToContain('Queued 2 due source sync(s).')->assertSuccessful();

    Queue::assertPushed(SyncSourceJob::class, 2);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $stale->id && ! $job->isForced);
});

it('keeps a published source eligible for scheduled sync when the prior job still owns uniqueness', function (): void {
    config(['queue.default' => 'database']);
    $source = Source::factory()->create([
        'sync_status' => SyncStatusEnum::Ok,
        'sync_interval_minutes' => 15,
        'last_synced_at' => now()->subMinutes(20),
    ]);
    $priorJob = new SyncSourceJob($source->id);
    $locks = new UniqueLock(Cache::store());
    expect($locks->acquire($priorJob))->toBeTrue();

    $queueSync = app(QueueSourceSyncAction::class);
    $queueSync->execute($source);

    expect(DB::table('jobs')->count())->toBe(0)
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and(app(SourceSyncScheduleService::class)->dueSources(now())->modelKeys())->toBe([$source->id]);

    $locks->release($priorJob);
    $queueSync->execute($source);
    $queueSync->execute($source);

    expect(DB::table('jobs')->count())->toBe(1)
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Queued);
});

it('preserves the source status and lets a later request retry when the queue push fails', function (): void {
    Queue::fake()->beforePushing(fn () => throw new RuntimeException('Queue unavailable'));
    $source = Source::factory()->failed()->create();
    $queueSync = app(QueueSourceSyncAction::class);

    expect(fn () => $queueSync->execute($source))->toThrow(RuntimeException::class, 'Queue unavailable')
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Failed);

    Queue::fake();
    $queueSync->execute($source);

    Queue::assertPushed(SyncSourceJob::class, 1);
    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Queued);
});

it('keeps the result of a sync run by the synchronous queue', function (): void {
    $source = gitLikeLocalSource(Organisation::factory()->create());
    fakeLocalCommit(str_repeat('a', 40));

    app(QueueSourceSyncAction::class)->execute($source);

    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok);
});

it('requeues stalled manual syncs only when their unique lock is available', function (): void {
    Queue::fake();
    $this->travelTo(now()->startOfMinute());
    $stalledAt = now()->subHour();
    $queued = Source::factory()->create(['sync_status' => SyncStatusEnum::Queued, 'updated_at' => $stalledAt]);
    $restarting = Source::factory()->create(['sync_status' => SyncStatusEnum::Restarting, 'updated_at' => $stalledAt]);
    $locked = Source::factory()->create(['sync_status' => SyncStatusEnum::Queued, 'updated_at' => $stalledAt]);
    Source::factory()->create(['sync_status' => SyncStatusEnum::Queued]);
    Source::factory()->create(['sync_status' => SyncStatusEnum::Syncing, 'updated_at' => $stalledAt]);
    $priorJob = new SyncSourceJob($locked->id);
    $locks = new UniqueLock(Cache::store());
    expect($locks->acquire($priorJob))->toBeTrue();

    $this->artisan('instituta:sync-due')->assertSuccessful();

    Queue::assertPushed(SyncSourceJob::class, 2);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $queued->id && $job->isForced);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $restarting->id && $job->isForced);
    expect($queued->refresh()->updated_at->equalTo(now()))->toBeTrue()
        ->and($restarting->refresh()->sync_status)->toBe(SyncStatusEnum::Restarting)
        ->and($locked->refresh()->updated_at->equalTo($stalledAt))->toBeTrue();

    $locks->release($priorJob);
    $this->artisan('instituta:sync-due')->assertSuccessful();

    Queue::assertPushed(SyncSourceJob::class, 3);
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $locked->id && $job->isForced);
});

it('stops after the fetch when an unforced sync finds the same commit', function (): void {
    $source = gitLikeLocalSource(Organisation::factory()->create());
    $sync = app(SourceSyncService::class);

    fakeLocalCommit(str_repeat('a', 40));
    expect($sync->sync($source->fresh())['items_upserted'])->toBeGreaterThan(0);

    Item::query()->where('source_id', $source->id)->update(['title' => 'Untouched by a skipped sync']);
    $usageBefore = DB::table('quota_usages')->sum('used');

    $skipped = $sync->sync($source->fresh(), isForced: false);

    expect($skipped['skipped_unchanged'] ?? false)->toBeTrue()
        ->and($source->fresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and(Item::query()->where('source_id', $source->id)->where('title', 'Untouched by a skipped sync')->exists())->toBeTrue()
        ->and(DB::table('quota_usages')->sum('used'))->toBe($usageBefore);

    fakeLocalCommit(str_repeat('b', 40));
    $resynced = $sync->sync($source->fresh(), isForced: false);

    expect($resynced['skipped_unchanged'] ?? false)->toBeFalse()
        ->and($source->fresh()->last_synced_commit)->toBe(str_repeat('b', 40))
        ->and(Item::query()->where('source_id', $source->id)->where('title', 'Untouched by a skipped sync')->exists())->toBeFalse();
});

it('rechecks legacy trust reports on the next sync even when the commit is unchanged', function (): void {
    $source = gitLikeLocalSource(Organisation::factory()->create());
    $commit = str_repeat('a', 40);
    fakeLocalCommit($commit);
    $source->update([
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
        'last_synced_commit' => $commit,
        'sync_status' => SyncStatusEnum::Ok,
        'last_sync_report' => [Source::DECLARED_TRUST_REPORT_KEY => 'untrusted'],
    ]);
    $sync = app(SourceSyncService::class);

    expect($sync->sync($source, isForced: false)['items_upserted'])->toBeGreaterThan(0)
        ->and($source->refresh()->declaredTrustLevel())->toBeNull()
        ->and($source->trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($sync->sync($source, isForced: false)['skipped_unchanged'] ?? false)->toBeTrue();
});

it('queues an unforced sync for a correctly signed push webhook only', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $sign = fn (string $key): string => 'sha256='.hash_hmac('sha256', $payload, $key);
    $url = route('webhooks.sources', $source->id);

    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sign('wrong'), 'HTTP_X_GITHUB_DELIVERY' => 'delivery-bad-signature'], $payload)
        ->assertUnauthorized();
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_DELIVERY' => 'delivery-missing-signature'], $payload)
        ->assertUnauthorized();

    $pingPayload = json_encode(['zen' => 'pong'], JSON_THROW_ON_ERROR);
    $pingSign = fn (string $key): string => 'sha256='.hash_hmac('sha256', $pingPayload, $key);
    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $pingSign($secret), 'HTTP_X_GITHUB_EVENT' => 'ping', 'HTTP_X_GITHUB_DELIVERY' => 'delivery-ping'], $pingPayload)
        ->assertOk();
    Queue::assertNothingPushed();

    $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sign($secret), 'HTTP_X_GITHUB_EVENT' => 'push', 'HTTP_X_GITHUB_DELIVERY' => 'delivery-push'], $payload)
        ->assertAccepted();
    Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && ! $job->isForced);
})->group('connector-runtime-github');

it('answers 404 for an unknown source or one without a webhook secret', function (): void {
    $source = Source::factory()->create();

    $this->postJson(route('webhooks.sources', $source->id))->assertNotFound();
    $this->postJson(route('webhooks.sources', '01jzzzzzzzzzzzzzzzzzzzzzzz'))->assertNotFound();
});

it('rejects a replayed delivery id without queuing another sync', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $payload, $secret);
    $url = route('webhooks.sources', $source->id);
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-replay',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ];

    $this->call('POST', $url, [], [], [], $headers, $payload)->assertAccepted();
    $this->call('POST', $url, [], [], [], $headers, $payload)
        ->assertOk()
        ->assertJson(['status' => 'duplicate']);

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('treats the same delivery id with a different body as a duplicate', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $url = route('webhooks.sources', $source->id);

    $firstPayload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $firstPayload, $secret),
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-same-id',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $firstPayload)->assertAccepted();

    $secondPayload = json_encode(['ref' => 'refs/heads/release'], JSON_THROW_ON_ERROR);
    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $secondPayload, $secret),
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-same-id',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $secondPayload)->assertOk()->assertJson(['status' => 'duplicate']);

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('releases the body hash claim when the delivery-id claim fails', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $payload, $secret);
    $url = route('webhooks.sources', $source->id);
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-id-fails',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ];

    $store = new class implements SeenWebhookIdStoreContract
    {
        /** @var array<string, true> */
        public array $claims = [];

        private bool $deliveryClaimShouldFail = true;

        public function claim(WebhookIdClaim $claim, int $ttlSeconds): bool
        {
            $key = $claim->scope."\0".$claim->webhookId;
            if (isset($this->claims[$key])) {
                return false;
            }

            if (! str_ends_with($claim->scope, ':payload') && $this->deliveryClaimShouldFail) {
                $this->deliveryClaimShouldFail = false;

                throw new WebhookException('store down', 0, new RuntimeException('boom'));
            }

            $this->claims[$key] = true;

            return true;
        }

        public function release(WebhookIdClaim $claim): void
        {
            unset($this->claims[$claim->scope."\0".$claim->webhookId]);
        }
    };

    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(SourceWebhookService::class);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $this->call('POST', $url, [], [], [], $headers, $payload)->assertStatus(503);

    $this->call('POST', $url, [], [], [], $headers, $payload)->assertAccepted();
    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('treats an identical signed body with a new delivery id as a duplicate on the HMAC path', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $payload, $secret);
    $url = route('webhooks.sources', $source->id);

    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-body-1',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertAccepted();

    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-body-2',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('releases HMAC replay claims when dispatch fails after claiming', function (): void {
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signature = 'sha256='.hash_hmac('sha256', $payload, $secret);
    $url = route('webhooks.sources', $source->id);
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-dispatch-fails',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ];

    $store = new FakeSeenWebhookIdStore;

    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $dispatcher);

    $this->call('POST', $url, [], [], [], $headers, $payload)->assertStatus(503);

    app()->forgetInstance(Dispatcher::class);
    app()->singleton(Dispatcher::class, Illuminate\Bus\Dispatcher::class);
    Queue::fake();

    $this->call('POST', $url, [], [], [], $headers, $payload)->assertAccepted();
    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('does not burn a delivery id when the signature is invalid', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $url = route('webhooks.sources', $source->id);

    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'wrong-secret'),
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-burn-check',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertUnauthorized();

    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-burn-check',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('refuses a signed webhook without a delivery id', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertBadRequest();

    Queue::assertNothingPushed();
});

it('accepts a valid Gitea delivery id header', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        'HTTP_X_GITEA_DELIVERY' => 'gitea-delivery-1',
        'HTTP_X_GITEA_EVENT' => 'push',
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('accepts a valid Standard Webhook and rejects expired timestamps and replays', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $url = route('webhooks.sources', $source->id);

    $signed = $signer->sign('msg_valid_1', now()->getTimestamp(), $payload, [$webhookSecret]);
    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ], $payload)->assertAccepted();

    $expired = $signer->sign('msg_expired_1', now()->subMinutes(10)->getTimestamp(), $payload, [$webhookSecret]);
    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $expired->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $expired->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $expired->headers['webhook-signature'],
    ], $payload)->assertUnauthorized();

    $this->call('POST', $url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ], $payload)->assertOk()->assertJson(['status' => 'duplicate']);

    Queue::assertPushed(SyncSourceJob::class, 1);
})->group('connector-runtime-github');

it('does not accept a captured Standard Webhook signature replayed through the GitHub HMAC path', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $body = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $webhookId = 'msg_capture_1';
    $timestamp = (string) now()->getTimestamp();
    $signedContent = $webhookId.'.'.$timestamp.'.'.$body;

    // Build the captured signature the way a real Standard Webhooks sender does: sign with the
    // documented derived whsec_ secret. Reverting B1 (using the raw source secret for Standard)
    // makes this replay accepted by the GitHub HMAC path, so this test goes red.
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $standardWebhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign($webhookId, (int) $timestamp, $body, [$standardWebhookSecret]);
    [, $capturedStandardSignature] = explode(',', $signed->headers['webhook-signature'], 2);
    $replayedGitHubSignature = 'sha256='.bin2hex(base64_decode((string) $capturedStandardSignature, true) ?: '');

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $replayedGitHubSignature,
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-captured-standard',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $signedContent)->assertUnauthorized();

    Queue::assertNothingPushed();
});

it('scopes webhook replay claims to the source', function (): void {
    Queue::fake();
    $firstSource = Source::factory()->create();
    $secondSource = Source::factory()->create();
    $firstSecret = app(SourceWebhookService::class)->rotateSecret($firstSource);
    $secondSecret = app(SourceWebhookService::class)->rotateSecret($secondSource);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $deliveryId = 'same-delivery-id';

    $this->call('POST', route('webhooks.sources', $firstSource->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $firstSecret),
        'HTTP_X_GITHUB_DELIVERY' => $deliveryId,
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertAccepted();

    $this->call('POST', route('webhooks.sources', $secondSource->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secondSecret),
        'HTTP_X_GITHUB_DELIVERY' => $deliveryId,
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 2);
});

it('prefers Standard Webhooks when both header sets are present', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign('msg_prefer_1', now()->getTimestamp(), $payload, [$webhookSecret]);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalid',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('does not burn a Standard Webhook id when the signature is invalid', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $validSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $invalidSecret = WebhookSecret::parse('whsec_'.base64_encode(hash_hmac('sha256', 'wrong', $secret, true)));
    $timestamp = now()->getTimestamp();

    $invalid = $signer->sign('msg_burn_1', $timestamp, $payload, [$invalidSecret]);
    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $invalid->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $invalid->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $invalid->headers['webhook-signature'],
    ], $payload)->assertUnauthorized();

    $valid = $signer->sign('msg_burn_1', $timestamp, $payload, [$validSecret]);
    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $valid->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $valid->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $valid->headers['webhook-signature'],
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('fails closed with 503 when the Standard Webhook replay store cannot claim an id', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign('msg_store_503', now()->getTimestamp(), $payload, [$webhookSecret]);

    $store = new FakeSeenWebhookIdStore;
    $store->failNextWrite();
    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ], $payload)->assertStatus(503);

    Queue::assertNothingPushed();
});

it('releases the Standard Webhook replay claim when dispatch fails', function (): void {
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign('msg_dispatch_fail', now()->getTimestamp(), $payload, [$webhookSecret]);
    $headers = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ];

    $store = new FakeSeenWebhookIdStore;

    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $dispatcher = Mockery::mock(Dispatcher::class);
    $dispatcher->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $dispatcher);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], $headers, $payload)->assertStatus(503);

    app()->forgetInstance(Dispatcher::class);
    app()->singleton(Dispatcher::class, Illuminate\Bus\Dispatcher::class);
    Queue::fake();

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], $headers, $payload)->assertAccepted();
    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('accepts Standard Webhooks signed with the derived source key', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign('msg_legacy_off', now()->getTimestamp(), $payload, [$webhookSecret]);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ], $payload)->assertAccepted();

    Queue::assertPushed(SyncSourceJob::class, 1);
});

it('claims Standard Webhook replay ids with the source scope, not default', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $signer = app(StandardWebhookSigner::class);
    $derivedKey = hash_hmac('sha256', $secret, 'instituta-standard-webhooks-v1', true);
    $webhookSecret = WebhookSecret::parse('whsec_'.base64_encode($derivedKey));
    $signed = $signer->sign('msg_scope_1', now()->getTimestamp(), $payload, [$webhookSecret]);
    $claims = [];

    $store = new class($claims) implements SeenWebhookIdStoreContract
    {
        /** @param array<int, array{scope: string, webhookId: string, ttl: int}> $claims */
        public function __construct(private array &$claims) {}

        public function claim(WebhookIdClaim $claim, int $ttlSeconds): bool
        {
            $this->claims[] = ['scope' => $claim->scope, 'webhookId' => $claim->webhookId, 'ttl' => $ttlSeconds];

            return true;
        }

        public function release(WebhookIdClaim $claim): void {}
    };

    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_WEBHOOK_ID' => $signed->headers['webhook-id'],
        'HTTP_WEBHOOK_TIMESTAMP' => $signed->headers['webhook-timestamp'],
        'HTTP_WEBHOOK_SIGNATURE' => $signed->headers['webhook-signature'],
    ], $payload)->assertAccepted();

    expect($claims)->toHaveCount(1)
        ->and($claims[0]['scope'])->toBe($source->id)
        ->and($claims[0]['scope'])->not->toBe('default')
        ->and($claims[0]['webhookId'])->toBe('msg_scope_1');
});

it('fails closed with 503 when the replay store cannot claim a delivery id', function (): void {
    Queue::fake();
    $source = Source::factory()->create();
    $secret = app(SourceWebhookService::class)->rotateSecret($source);
    $payload = json_encode(['ref' => 'refs/heads/main'], JSON_THROW_ON_ERROR);
    $store = new FakeSeenWebhookIdStore;
    $store->failNextWrite();
    app()->instance(SeenWebhookIdStoreContract::class, $store);
    app()->forgetInstance(StandardWebhookVerifier::class);

    $this->call('POST', route('webhooks.sources', $source->id), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, $secret),
        'HTTP_X_GITHUB_DELIVERY' => 'delivery-store-failure',
        'HTTP_X_GITHUB_EVENT' => 'push',
    ], $payload)->assertStatus(503);

    Queue::assertNothingPushed();
});

it('creates, stores encrypted and disables the webhook secret from the CLI', function (): void {
    $source = Source::factory()->create();

    $exitCode = Artisan::call('instituta:source:webhook', ['source' => $source->id]);
    $output = Artisan::output();

    $source = $source->fresh();
    $webhooks = app(SourceWebhookService::class);
    $stored = DB::table('connector_channels')->where('source_id', $source->id)->value('verification_config_ciphertext');
    $standardSecret = $webhooks->standardWebhookSecret($source)->serialized();
    preg_match('/GitHub\/Gitea secret: +(\w{48})/', $output, $matches);
    $secret = $matches[1] ?? '';

    expect($exitCode)->toBe(0)
        ->and($output)->toContain(route('webhooks.sources', $source->id))
        ->and($output)->toContain('Standard Webhooks secret: '.$standardSecret)
        ->and($secret)->toHaveLength(48)
        ->and($stored)->toBeString()->not->toContain($secret)
        ->and($webhooks->isSignatureValid($source, 'push', 'sha256='.hash_hmac('sha256', 'push', $secret)))->toBeTrue()
        ->and($standardSecret)->toStartWith('whsec_');

    $this->artisan('instituta:source:webhook', ['source' => $source->id, '--disable' => true])->assertSuccessful();
    expect($webhooks->hasSecret($source))->toBeFalse();
});

it('marks a materialised proposal merged once a sync finds its change in the source', function (): void {
    $source = gitLikeLocalSource(Organisation::factory()->create());
    fakeLocalCommit(str_repeat('c', 40));
    app(SourceSyncService::class)->sync($source->fresh());

    $coding = Item::query()->where('source_id', $source->id)->where('path', 'rules/coding.md')->sole();
    $style = $coding->sections()->where('anchor', 'coding-rules/style')->sole();
    $newStyle = "## Style\n\nTabs, never spaces.";
    $author = User::factory()->create();
    $principal = Principal::factory()->person()->create(['user_id' => $author->id, 'organisation_id' => $source->organisation_id]);

    $makeProposal = fn (array $attributes): Proposal => Proposal::factory()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'action' => ProposalActionEnum::Update,
        'path' => 'rules/coding.md',
        'stable_key' => $coding->stable_key,
        'materialisation_status' => ProposalMaterialisationStatusEnum::LocalReview,
        ...$attributes,
    ]);
    $applied = $makeProposal(['section_anchor' => 'coding-rules/style', 'body' => $newStyle, 'proposed_by_principal_id' => $principal->id]);
    $notApplied = $makeProposal(['section_anchor' => 'coding-rules/style', 'body' => "## Style\n\nSomething else."]);

    $file = $source->local_path.'/rules/coding.md';
    File::put($file, str_replace((string) $style->markdown, $newStyle, File::get($file)));
    fakeLocalCommit(str_repeat('d', 40));
    app(SourceSyncService::class)->sync($source->fresh(), isForced: false);

    expect($applied->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Merged)
        ->and($applied->fresh()->merged_at)->not->toBeNull()
        ->and($applied->fresh()->item_revision_id)->toBeUuid()
        ->and($notApplied->fresh()->item_revision_id)->toBeNull()
        ->and($notApplied->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview);

    $export = app(PersonalDataExportService::class)->export($author, 'cli');
    $contributions = $export['packages']['instituta']['item_revisions']['rows'];
    expect($contributions)->toHaveCount(1)
        ->and($contributions[0])->toMatchArray(['id' => $applied->fresh()->item_revision_id, 'proposal_id' => $applied->id, 'body' => $newStyle]);
});

it('marks a frontmatter-only proposal merged once the source carries its metadata (#219)', function (): void {
    $source = gitLikeLocalSource(Organisation::factory()->create());
    fakeLocalCommit(str_repeat('e', 40));
    app(SourceSyncService::class)->sync($source->fresh());

    $proposal = Proposal::factory()->create([
        'organisation_id' => $source->organisation_id,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Accepted,
        'action' => ProposalActionEnum::Update,
        'path' => 'rules/coding.md',
        'stable_key' => 'rules/coding',
        'body' => null,
        'frontmatter_changes' => ['status' => 'deprecated'],
        'materialisation_status' => ProposalMaterialisationStatusEnum::LocalReview,
    ]);

    fakeLocalCommit(str_repeat('f', 40));
    app(SourceSyncService::class)->sync($source->fresh(), isForced: false);
    expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::LocalReview);

    $file = $source->local_path.'/rules/coding.md';
    File::put($file, str_replace("title: Coding rules\n", "title: Coding rules\nstatus: deprecated\n", File::get($file)));
    fakeLocalCommit(str_repeat('0', 40));
    app(SourceSyncService::class)->sync($source->fresh(), isForced: false);

    expect($proposal->fresh()->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Merged);
});

it('numbers vault versions by sequence even when syncs land in the same second', function (): void {
    $this->freezeTime();
    $source = gitLikeLocalSource(Organisation::factory()->create());

    foreach (['1', '2', '3'] as $digit) {
        fakeLocalCommit(str_repeat($digit, 40));
        app(SourceSyncService::class)->sync($source->fresh());
    }

    expect(VaultVersion::query()->where('organisation_id', $source->organisation_id)->pluck('label')->sort()->values()->all())
        ->toBe(['instituta@v1', 'instituta@v2', 'instituta@v3'])
        ->and($source->fresh()->sync_status)->toBe(SyncStatusEnum::Ok);
});

it('queues embeddings only for new and changed sections, and none while embeddings are off (#226)', function (): void {
    Queue::fake();
    $source = gitLikeLocalSource(Organisation::factory()->create());
    $sync = app(SourceSyncService::class);

    config(['ai.embeddings.enabled' => false]);
    fakeLocalCommit(str_repeat('a', 40));
    $sync->sync($source->fresh());
    Queue::assertNotPushed(EmbedItemSectionJob::class);

    config(['ai.embeddings.enabled' => true]);
    fakeLocalCommit(str_repeat('b', 40));
    $sync->sync($source->fresh());
    Queue::assertNotPushed(EmbedItemSectionJob::class);

    $file = $source->local_path.'/rules/coding.md';
    File::put($file, str_replace('Prefer boring code over clever code.', 'Prefer boring, obvious code.', File::get($file)));
    fakeLocalCommit(str_repeat('c', 40));
    $sync->sync($source->fresh());

    $style = ItemSection::query()->where('anchor', 'coding-rules/style')->sole();
    Queue::assertPushed(EmbedItemSectionJob::class, 1);
    Queue::assertPushed(EmbedItemSectionJob::class, fn (EmbedItemSectionJob $job): bool => $job->itemSectionId === $style->id);
});

it('queues an embedding for every section of a first sync with embeddings on (#226)', function (): void {
    Queue::fake();
    config(['ai.embeddings.enabled' => true]);
    $source = gitLikeLocalSource(Organisation::factory()->create());
    fakeLocalCommit(str_repeat('d', 40));

    app(SourceSyncService::class)->sync($source->fresh());

    Queue::assertPushed(EmbedItemSectionJob::class, ItemSection::query()->count());
});
