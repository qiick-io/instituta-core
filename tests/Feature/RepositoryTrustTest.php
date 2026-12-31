<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $this->organisation->id);
    $this->source = Source::factory()->github()->shared()->create([
        'organisation_id' => $this->organisation->id,
        'name' => 'Operating Handbook',
    ]);
    Queue::fake();
});

/** @return array<string, mixed> */
function sourceTrustPayload(Source $source, TrustLevelEnum $level, array $overrides = []): array
{
    return [
        'trust_level' => $level->value,
        'trust_configuration' => $source->trustConfigurationFingerprint(),
        ...$overrides,
    ];
}

it('allows organisation admins and refuses ordinary readers and cross-organisation requests', function (): void {
    $reader = assignOrganisationRole(User::factory()->create(), ApplicationRoleEnum::Reader, $this->organisation->id);
    $admin = assignOrganisationRole(User::factory()->create(), ApplicationRoleEnum::Admin, $this->organisation->id);

    $target = route('repositories.trust.update', $this->source);
    $list = route('repositories.index');
    $payload = sourceTrustPayload($this->source->refresh(), TrustLevelEnum::Reference, [
        'confirmed' => true,
        'password' => 'password',
    ]);

    $this->actingAs($reader)->get($list)->assertInertia(fn (Assert $page) => $page
        ->where('sources.0.trust_configuration', null)->where('sources.0.trust_level', 'untrusted'));
    $this->patchJson($target, $payload)->assertForbidden();

    $outsideSource = Source::factory()->github()->shared()->create();
    $this->actingAs($admin)->get($list)->assertInertia(fn (Assert $page) => $page
        ->where('canManage', false)->where('sources.0.trust_configuration', $payload['trust_configuration']));
    $this->patchJson(route('repositories.trust.update', $outsideSource), $payload)->assertForbidden();
    $this->from($list)->patch($target, $payload)->assertRedirect($list)->assertSessionHasNoErrors();

    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Reference);
    $this->actingAs($this->owner)->from($list)
        ->patch($target, sourceTrustPayload($this->source, TrustLevelEnum::Untrusted))
        ->assertRedirect($list)->assertSessionHasNoErrors();
});

it('requires explicit confirmation and a fresh identity confirmation for either promotion', function (TrustLevelEnum $level): void {
    $this->actingAs($this->owner);
    $target = route('repositories.trust.update', $this->source);
    $payload = sourceTrustPayload($this->source->refresh(), $level, ['source_name_confirmation' => $this->source->name]);

    $this->patchJson($target, $payload)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    // A password in the form no longer raises trust: the route asks for a bound identity confirmation.
    $this->withoutAutomaticIdentityConfirmation()->patchJson($target, [...$payload, 'confirmed' => true, 'password' => 'password'])
        ->assertStatus(423)->assertJsonPath('purpose', 'repositories.trust.update');
    $this->withoutAutomaticIdentityConfirmation(false);

    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
    Queue::assertNothingPushed();
})->with([TrustLevelEnum::Reference, TrustLevelEnum::Authoritative]);

it('requires an exact typed source name and rejects a confirmation for a previous repository location', function (): void {
    $target = route('repositories.trust.update', $this->source);
    $payload = sourceTrustPayload($this->source->refresh(), TrustLevelEnum::Authoritative, [
        'confirmed' => true,
        'password' => 'password',
        'source_name_confirmation' => $this->source->name,
    ]);

    $this->actingAs($this->owner)
        ->patchJson($target, [...$payload, 'source_name_confirmation' => $this->source->name.' '])
        ->assertUnprocessable()->assertJsonValidationErrors('source_name_confirmation');

    $this->source->update(['ref' => 'other']);
    $this->patchJson($target, $payload)->assertUnprocessable()->assertJsonValidationErrors('trust_configuration');
    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
    Queue::assertNothingPushed();
});

it('uses the operator level unless a valid repository declaration is lower', function (
    ?array $manifest,
    TrustLevelEnum $ceiling,
    ?TrustLevelEnum $declaration,
    TrustLevelEnum $effective,
    bool $hasInvalidDeclaration = false,
): void {
    $root = storage_path('framework/testing/trust-'.Str::uuid7());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $root);

    try {
        if ($manifest === null) {
            File::delete($root.'/instituta.json');
        } else {
            File::put($root.'/instituta.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        }

        $this->source->update(['provider' => 'local', 'local_path' => $root, 'remote_url' => null, 'ref' => null, 'path' => null]);

        if ($ceiling !== TrustLevelEnum::Untrusted) {
            $list = route('repositories.index');
            $this->actingAs($this->owner)->from($list)
                ->patch(route('repositories.trust.update', $this->source), sourceTrustPayload($this->source->refresh(), $ceiling, [
                    'confirmed' => true,
                    'password' => 'password',
                    'source_name_confirmation' => $this->source->name,
                ]))->assertRedirect($list)->assertSessionHasNoErrors();
        }

        expect($this->source->refresh()->trust_level)->toBe(TrustLevelEnum::Untrusted);

        $report = app(SourceSyncService::class)->sync($this->source);

        expect(in_array('invalid_trust_level', array_column($report['issues'], 'code'), true))->toBe($hasInvalidDeclaration)
            ->and($this->source->refresh()->declaredTrustLevel())->toBe($declaration)
            ->and($this->source->maximum_trust_level)->toBe($ceiling)
            ->and($this->source->trust_level)->toBe($effective)
            ->and($this->source->items()->where('path', 'rules/coding.md')->firstOrFail()->trust_level)->toBe($effective);
    } finally {
        File::deleteDirectory($root);
    }
})->with([
    'no manifest' => [null, TrustLevelEnum::Authoritative, null, TrustLevelEnum::Authoritative],
    'no declaration' => [['format_version' => 1], TrustLevelEnum::Authoritative, null, TrustLevelEnum::Authoritative],
    'lower declaration' => [['trust_level' => 'reference'], TrustLevelEnum::Authoritative, TrustLevelEnum::Reference, TrustLevelEnum::Reference],
    'higher declaration' => [['trust_level' => 'authoritative'], TrustLevelEnum::Untrusted, TrustLevelEnum::Authoritative, TrustLevelEnum::Untrusted],
    'explicit untrusted' => [['trust_level' => 'untrusted'], TrustLevelEnum::Authoritative, TrustLevelEnum::Untrusted, TrustLevelEnum::Untrusted],
    'invalid declaration' => [['trust_level' => 'invalid'], TrustLevelEnum::Authoritative, TrustLevelEnum::Reference, TrustLevelEnum::Reference, true],
]);

it('audits both directions and applies promotions on sync and demotions immediately', function (): void {
    $root = storage_path('framework/testing/trust-'.Str::uuid7());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $root);

    try {
        $manifest = json_decode(File::get($root.'/instituta.json'), true, flags: JSON_THROW_ON_ERROR);
        File::put($root.'/instituta.json', json_encode([...$manifest, 'trust_level' => 'authoritative'], JSON_THROW_ON_ERROR));
        File::put($root.'/rules/operator-review.md', "---\ntitle: Operator review\nseverity: must\nsummary: Review the rollout.\n---\n\n# Operator review\n\nReview the rollout.\n");
        $this->source->update(['provider' => 'local', 'local_path' => $root, 'remote_url' => null, 'ref' => null, 'path' => null]);
        $sync = app(SourceSyncService::class);
        $sync->sync($this->source->refresh());
        $this->source->refresh();

        expect($this->source->declaredTrustLevel())->toBe(TrustLevelEnum::Authoritative)
            ->and($this->source->trust_level)->toBe(TrustLevelEnum::Untrusted);

        $list = route('repositories.index');
        $target = route('repositories.trust.update', $this->source);
        $this->actingAs($this->owner)->from($list)->patch($target, sourceTrustPayload($this->source, TrustLevelEnum::Authoritative, [
            'confirmed' => true,
            'password' => 'password',
            'source_name_confirmation' => $this->source->name,
        ]))->assertRedirect($list)->assertSessionHasNoErrors();

        expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
            ->and($this->source->sync_status)->toBe(SyncStatusEnum::Queued)
            ->and($this->source->trust_level)->toBe(TrustLevelEnum::Untrusted);

        $promotion = Queue::pushed(SyncSourceJob::class)->sole();
        expect($promotion->sourceId)->toBe($this->source->id)
            ->and($promotion->isForced)->toBeTrue();
        $promotion->handle($sync);
        expect($this->source->refresh()->trust_level)->toBe(TrustLevelEnum::Authoritative)
            ->and($this->source->sync_status)->toBe(SyncStatusEnum::Ok)
            ->and($this->source->personal_data_consent_id)->toBeNull();

        $this->from($list)->patch($target, sourceTrustPayload($this->source, TrustLevelEnum::Reference))
            ->assertRedirect($list)->assertSessionHasNoErrors();
        expect($this->source->fresh()->trust_level)->toBe(TrustLevelEnum::Reference);
        Queue::assertPushed(SyncSourceJob::class, 1);

        $events = Activity::query()->where('event', 'source.trust_changed')->orderBy('id')->get();
        expect($events->count())->toBe(2)
            ->and($events->pluck('causer_id')->all())->toBe([(string) $this->owner->id, (string) $this->owner->id])
            ->and($events->pluck('properties.from')->all())->toBe(['untrusted', 'authoritative'])
            ->and($events->pluck('properties.to')->all())->toBe(['authoritative', 'reference'])
            ->and($events->pluck('properties')->toJson())->not->toContain('password');

        File::put($root.'/instituta.json', json_encode([...$manifest, 'trust_level' => 'untrusted'], JSON_THROW_ON_ERROR));
        $sync->sync($this->source->refresh());
        expect($this->source->refresh()->declaredTrustLevel())->toBe(TrustLevelEnum::Untrusted)
            ->and($this->source->trust_level)->toBe(TrustLevelEnum::Untrusted)
            ->and($this->source->maximum_trust_level)->toBe(TrustLevelEnum::Reference);

        File::deleteDirectory($root);
        expect($sync->sync($this->source->refresh())['reason'])->toBe('sync_failed')
            ->and($this->source->refresh()->declaredTrustLevel())->toBe(TrustLevelEnum::Untrusted);
    } finally {
        File::deleteDirectory($root);
    }
});

it('restarts an in-progress sync after the operator promotes source trust', function (): void {
    $root = storage_path('framework/testing/trust-'.Str::uuid7());
    File::ensureDirectoryExists($root);

    try {
        File::put($root.'/note.md', '# Operating note');
        $this->source->update(['provider' => 'local', 'local_path' => $root, 'remote_url' => null, 'ref' => null, 'path' => null]);
        $source = $this->source;
        $hasPromoted = false;
        Event::listen(TransactionCommitted::class, function () use ($source, &$hasPromoted): void {
            if ($hasPromoted || ! $source->items()->exists()) {
                return;
            }

            $hasPromoted = true;
            $this->actingAs($this->owner)->fromRoute('repositories.index')
                ->patch(route('repositories.trust.update', $source), sourceTrustPayload($source->refresh(), TrustLevelEnum::Authoritative, [
                    'confirmed' => true,
                    'password' => 'password',
                    'source_name_confirmation' => $source->name,
                ]))->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors();
        });

        $sync = app(SourceSyncService::class);
        $job = (new SyncSourceJob($source->id))->withFakeQueueInteractions();
        $job->handle($sync);

        $job->assertReleased()->assertNotFailed();
        expect($hasPromoted)->toBeTrue()
            ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Restarting)
            ->and($source->personal_data_consent_id)->toBeNull()
            ->and($source->last_synced_at)->toBeNull();

        $job->handle($sync);

        expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
            ->and($source->trust_level)->toBe(TrustLevelEnum::Authoritative)
            ->and($source->items()->sole()->trust_level)->toBe(TrustLevelEnum::Authoritative)
            ->and(Activity::query()->where('event', 'source.sync_failed')->exists())->toBeFalse();
    } finally {
        File::deleteDirectory($root);
    }
});

it('syncs an idle source after the edit form promotes its trust', function (): void {
    $this->source->update([
        'provider' => 'local',
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'remote_url' => null,
        'ref' => null,
        'path' => null,
    ]);
    expect($this->source->sync_status)->toBe(SyncStatusEnum::Idle);

    $this->actingAs($this->owner)->fromRoute('repositories.index')
        ->patch(route('repositories.trust.update', $this->source), sourceTrustPayload($this->source->refresh(), TrustLevelEnum::Authoritative, [
            'confirmed' => true,
            'password' => 'password',
            'source_name_confirmation' => $this->source->name,
        ]))->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors();

    expect($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Queued);
    Queue::pushed(SyncSourceJob::class)->sole()->handle(app(SourceSyncService::class));

    expect($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and($this->source->trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($this->source->personal_data_consent_id)->toBeNull()
        ->and($this->source->items()->where('path', 'rules/coding.md')->sole()->trust_level)->toBe(TrustLevelEnum::Authoritative);
});

it('retries the promotion sync if another sync still holds the source lock', function (): void {
    $job = (new SyncSourceJob($this->source->id, trustPromotionId: 'promotion'))->withFakeQueueInteractions();
    $lock = Cache::lock('instituta.source-sync:'.$this->source->id, 60);
    $lock->get();

    try {
        $job->handle(app(SourceSyncService::class));
        $job->assertReleased();
    } finally {
        $lock->release();
    }
});

it('defers a regular sync under pressure without spending its exception budget', function (): void {
    $this->mock(SourceWritePressureService::class)->shouldReceive('isUnderPressure')->times(6)->andReturnTrue();
    $job = (new SyncSourceJob($this->source->id))->withFakeQueueInteractions();

    for ($attempt = 1; $attempt <= 6; $attempt++) {
        $job->job->attempts = $attempt;
        $job->handle(app(SourceSyncService::class));
    }

    $job->assertReleased(600);
    expect($this->source->refresh()->sync_status)->toBe(SyncStatusEnum::Idle)
        ->and($this->source->last_sync_report['reason'])->toBe('database_busy')
        ->and($job->tries())->toBe(0)
        ->and($job->maxExceptions)->toBe(5);
});

it('uses the bounded retry policy for regular jobs queued before trust promotions', function (): void {
    $job = (new ReflectionClass(SyncSourceJob::class))->newInstanceWithoutConstructor();
    $job->__unserialize(['sourceId' => $this->source->id, 'isForced' => false]);

    expect($job->uniqueId())->toBe($this->source->id)
        ->and($job->tries())->toBe(0)
        ->and($job->backoff())->toBe([90, 180, 360, 600])
        ->and($job->isForced)->toBeFalse();
});

it('resets and audits trust when the ref changes and ignores trust fields on ordinary repository writes', function (): void {
    $this->source->update([
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
        'trust_level' => TrustLevelEnum::Authoritative,
        'last_sync_report' => [Source::DECLARED_TRUST_REPORT_KEY => 'authoritative'],
    ]);

    $this->actingAs($this->owner)->put(route('repositories.update', $this->source), [
        'name' => $this->source->name,
        'provider' => $this->source->provider->value,
        'remote_url' => $this->source->remote_url,
        'ref' => 'new-branch',
        'adapter' => $this->source->adapter->value,
        'default_visibility' => $this->source->default_visibility->value,
        'trust_level' => 'authoritative',
        'maximum_trust_level' => 'authoritative',
    ])->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors();

    expect($this->source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($this->source->trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($this->source->declaredTrustLevel())->toBeNull();

    $event = Activity::query()->where('event', 'source.trust_changed')->sole();
    expect($event->causer_id)->toBe((string) $this->owner->id)
        ->and($event->properties->get('from'))->toBe('authoritative')
        ->and($event->properties->get('to'))->toBe('untrusted');
});

it('exposes read-only perimeter-scoped source trust to REST and MCP keys', function (): void {
    config(['instituta.mcp.enabled' => true]);
    Source::factory()->github()->shared()->create();
    $created = app(CreateApiKeyAction::class)->execute(
        principal: $this->principal,
        name: 'Source trust API key',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $this->organisation->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
        scopes: [ApiKeyScopeEnum::BrainWrite->value],
        expiresAt: now()->addDay(),
    );
    $plain = $created['plain'];
    $headers = ['Authorization' => 'Bearer '.$plain];
    $this->source->update(['last_sync_report' => [Source::DECLARED_TRUST_REPORT_KEY => 'reference']]);

    $this->getJson('/api/v1/scopes', $headers)->assertOk()
        ->assertJsonCount(1, 'sources')
        ->assertJsonPath('sources.0.id', $this->source->id)
        ->assertJsonPath('sources.0.maximum_trust_level', 'untrusted')
        ->assertJsonPath('sources.0.declared_trust_level', 'reference')
        ->assertJsonPath('sources.0.trust_level', 'untrusted')
        ->assertJsonMissingPath('sources.0.remote_url');

    $payload = sourceTrustPayload($this->source->refresh(), TrustLevelEnum::Authoritative, [
        'confirmed' => true,
        'source_name_confirmation' => $this->source->name,
    ]);

    $this->patchJson(route('repositories.trust.update', $this->source), $payload, $headers)->assertUnauthorized();
    $this->patchJson('/api/v1/scopes', $payload, $headers)->assertMethodNotAllowed();

    $callMcp = fn (string $method, array $parameters): TestResponse => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $parameters,
    ], [
        ...$headers,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ]);
    $response = $callMcp('resources/read', ['uri' => 'instituta://me'])->assertOk();
    $identity = json_decode($response->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect($identity['sources'])->toHaveCount(1)
        ->and($identity['sources'][0])->toHaveKeys(['scope_type', 'scope_name'])
        ->and($identity['sources'][0]['declared_trust_level'])->toBe('reference');

    $callMcp('tools/call', ['name' => 'instituta_source_trust', 'arguments' => $payload])
        ->assertBadRequest()->assertJsonPath('error.code', -32602);
    expect($this->source->fresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted);
});
