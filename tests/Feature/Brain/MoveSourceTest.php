<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\MaterialiseProposalAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\RewriteSourceScopeAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\PermissionEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Exceptions\SourceScopeRewriteException;
use App\Jobs\RewriteSourceScopeJob;
use App\Jobs\SyncSourceJob;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemAlias;
use App\Models\ItemChange;
use App\Models\ItemLink;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\StructuredRow;
use App\Models\StructuredTable;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\BrainRequestScopeService;
use App\Services\ClientOffboardingInventoryService;
use App\Services\IndexedContractService;
use App\Services\SourceSyncService;
use App\Services\SourceWritePressureService;
use App\Services\VaultSnapshotService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $company = Company::factory()->client()->for($this->organisation)->create();
    $this->product = Product::factory()->for($company)->create();
    $this->destination = Company::factory()->client()->for($this->organisation)->create();
    $this->source = Source::factory()->shared()->create([
        'organisation_id' => $this->organisation->id,
        'scope_type' => ScopeTypeEnum::Product,
        'company_id' => $company->id,
        'product_id' => $this->product->id,
    ]);
    $this->payload = [
        'scope_type' => 'company', 'scope_id' => $this->destination->id,
        'from_scope_id' => $this->product->id, 'confirmed' => true, 'password' => 'password',
    ];
});

it('moves all scoped index rows and historical snapshots, and audits the actor and both scopes', function (): void {
    $source = $this->source;
    $before = ['organisation_id' => $source->organisation_id, 'company_id' => $source->company_id, 'product_id' => $source->product_id];
    $after = ['organisation_id' => $source->organisation_id, 'company_id' => $this->destination->id, 'product_id' => null];
    $item = Item::factory()->create([...$before, 'source_id' => $source->id]);
    $other = Item::factory()->create();
    $section = ItemSection::factory()->create(['item_id' => $item->id]);
    $outgoing = ItemLink::factory()->create(['from_item_id' => $item->id, 'to_item_id' => $other->id]);
    $incoming = ItemLink::factory()->create(['from_item_id' => $other->id, 'to_item_id' => $item->id]);
    $table = StructuredTable::factory()->create(['item_id' => $item->id]);
    $row = StructuredRow::factory()->create(['structured_table_id' => $table->id, 'item_id' => $item->id]);
    $vault = VaultVersion::factory()->create(['organisation_id' => $source->organisation_id]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$item->id]);

    $removedId = Item::factory()->create([...$before, 'source_id' => $source->id]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$removedId->id]);
    $alias = ItemAlias::query()->create([
        ...$before, 'item_id' => $removedId->id, 'source_id' => $source->id,
        'path' => 'old.md', 'area' => 'rules', 'visibility' => 'internal', 'vault_version_id' => $vault->id,
    ]);
    $change = ItemChange::query()->create([
        ...$before, 'item_id' => $removedId->id, 'source_id' => $source->id, 'kind' => 'removed',
        'path' => $removedId->path, 'stable_key' => $removedId->stable_key, 'title' => 'Removed',
        'area' => 'rules', 'visibility' => 'internal', 'status' => 'active', 'changed_at' => now(),
    ]);
    $removedId->delete();

    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner);
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page->where('sources.0.move_from_scope_id', $this->product->id));
    $this->patch(route('sources.move', $source), $this->payload)
        ->assertRedirect(route('repositories.index'))->assertSessionHasNoErrors();

    foreach ([$source, $item, $section, $outgoing, $table, $row, $alias, $change] as $record) {
        $this->assertDatabaseHas($record->getTable(), ['id' => $record->id, ...$after]);
    }
    expect($source->refresh()->scope_type)->toBe(ScopeTypeEnum::Company)
        ->and($source->is_shared)->toBeFalse()
        ->and($incoming->refresh()->organisation_id)->toBe($other->organisation_id);
    $revisions = ItemRevision::query()->where('source_id', $source->id)->get();
    expect($revisions)->toHaveCount(2);
    foreach ($revisions as $revision) {
        $this->assertDatabaseHas('item_revisions', ['id' => $revision->id, ...$after]);
        expect($revision->metadata['item'])->toMatchArray($after);
    }
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->assertDatabaseHas('item_sections_fts', ['section_id' => $section->id, ...$after]);
    }
    $audit = Activity::query()->where('event', 'source.moved')->sole();
    expect($audit->subject_id)->toBe($source->id)
        ->and((int) $audit->causer_id)->toBe($this->owner->id)
        ->and($audit->properties['from'])->toMatchArray([...$before, 'scope_type' => 'product', 'is_shared' => true])
        ->and($audit->properties['to'])->toMatchArray([...$after, 'scope_type' => 'company', 'is_shared' => false]);
});

it('keeps company sharing only when a permitted operator reconfirms it', function (): void {
    $this->source->update(['scope_type' => ScopeTypeEnum::Company, 'product_id' => null]);
    $url = route('sources.move', $this->source);
    $payload = [...$this->payload, 'from_scope_id' => $this->source->company_id, 'keep_sharing' => true];
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner)->patch($url, $payload)->assertForbidden();

    $this->owner->givePermissionTo(PermissionEnum::CanManageSourceDisclosure->value);
    $this->patch($url, $payload)->assertSessionHasNoErrors();
    expect($this->source->refresh()->is_shared)->toBeTrue()
        ->and(Activity::query()->where('event', 'source.moved')->sole()->properties['is_sharing_reconfirmed'])->toBeTrue();
});

it('keeps governing content in the old scope until the partial live and historical rewrite finishes', function (): void {
    Queue::fake();
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner);
    $source = $this->source;
    $items = Item::factory()->count(26)->create([
        'source_id' => $source->id, 'organisation_id' => $source->organisation_id,
        'company_id' => $source->company_id, 'product_id' => $source->product_id,
    ]);
    $item = $items->sortBy('id')->first();
    $source->update([
        'trust_level' => TrustLevelEnum::Authoritative,
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
    ]);
    $item->update(['type' => 'rule', 'resolution_key' => 'rules.move-canary', 'trust_level' => TrustLevelEnum::Authoritative]);
    $vault = VaultVersion::factory()->create(['organisation_id' => $source->organisation_id]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, $items->sortBy('id')->take(5)->modelKeys());
    $from = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Product, $this->product->id);
    $to = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Company, $this->destination->id);

    $this->patch(route('sources.move', $source), $this->payload)->assertSessionHasNoErrors();
    expect($source->refresh()->scope_rewrite_id)->not->toBeNull()
        ->and(Item::query()->withinPerimeter($from)->where('source_id', $source->id)->count())->toBe(26)
        ->and($source->scopeId())->toBe($this->product->id);
    $this->patch(route('sources.move', $source), $this->payload)->assertSessionHasErrors('scope_id');
    expect(fn () => app(ClientOffboardingInventoryService::class)->assertNoPendingSourceMoves($source->organisation_id))
        ->toThrow(InvalidArgumentException::class, 'A source is being moved');

    $sync = app(SourceSyncService::class);
    $promotion = (new SyncSourceJob($source->id, trustPromotionId: 'promotion'))->withFakeQueueInteractions();
    $promotion->handle($sync);
    $promotion->assertReleased(15);

    $move = Queue::pushed(RewriteSourceScopeJob::class)->sole()->withFakeQueueInteractions();
    $lease = $sync->lockFor($source->id);
    expect($lease->get())->toBeTrue();
    try {
        $move->handle($sync, app(RewriteSourceScopeAction::class));
        $move->assertReleased(60);
    } finally {
        $lease->release();
    }

    $move->withFakeQueueInteractions();
    $pressure = $this->mock(SourceWritePressureService::class);
    $pressure->shouldReceive('isUnderPressure')->andReturn(false, true);
    $move->handle($sync, app(RewriteSourceScopeAction::class));
    $move->assertReleased(60);

    expect(Item::query()->where('source_id', $source->id)->where('company_id', $this->destination->id)->count())->toBe(25)
        ->and(Item::query()->withinPerimeter($from)->where('source_id', $source->id)->count())->toBe(26)
        ->and(Item::query()->withinPerimeter($to)->where('source_id', $source->id)->count())->toBe(0)
        ->and(ItemRevision::query()->withinPerimeter($from)->where('item_id', $item->id)->exists())->toBeTrue()
        ->and(ItemRevision::query()->withinPerimeter($to)->where('item_id', $item->id)->exists())->toBeFalse();

    $entries = app(IndexedContractService::class)->resolveForView($from, $this->product->id);
    $governing = collect($entries)->firstWhere('resolution_key', 'rules.move-canary');
    expect($governing['trust'])->toBe('authoritative')
        ->and($governing['origin']['scope_id'])->toBe($this->product->id);

    $this->mock(SourceWritePressureService::class)->shouldReceive('isUnderPressure')->andReturn(false, false, true);
    $move->withFakeQueueInteractions()->handle($sync, app(RewriteSourceScopeAction::class));
    $move->assertReleased(60);
    $writtenRevision = ItemRevision::query()->where('source_id', $source->id)->where('company_id', $this->destination->id)->firstOrFail();
    $oldRevision = ItemRevision::query()->withinPerimeter($from)->findOrFail($writtenRevision->id);
    expect($oldRevision->getAttribute('product_id'))->toBe($this->product->id)
        ->and(app(VaultSnapshotService::class)->find($from, $vault, $writtenRevision->item_id)?->product_id)->toBe($this->product->id)
        ->and(ItemRevision::query()->withinPerimeter($to)->whereKey($writtenRevision->id)->exists())->toBeFalse();

    $this->instance(SourceWritePressureService::class, new SourceWritePressureService);
    $move->handle($sync, app(RewriteSourceScopeAction::class));
    $move->handle($sync, app(RewriteSourceScopeAction::class));

    expect($source->refresh()->scope_rewrite_id)->toBeNull()
        ->and(Item::query()->withinPerimeter($from)->where('source_id', $source->id)->count())->toBe(0)
        ->and(Item::query()->withinPerimeter($to)->where('source_id', $source->id)->count())->toBe(26)
        ->and(ItemRevision::query()->withinPerimeter($to)->where('item_id', $item->id)->exists())->toBeTrue()
        ->and(Activity::query()->where('event', 'source.moved')->where('subject_id', $source->id)->count())->toBe(1);
    $this->patch(route('sources.move', $source), [...$this->payload, 'from_scope_id' => $this->destination->id])->assertSessionHasNoErrors();
    Queue::assertPushed(RewriteSourceScopeJob::class, 1);
});

it('keeps a failed move resumable without raising database bindings in the worker exception', function (): void {
    $source = $this->source;
    $rewriteId = Str::uuid7()->toString();
    $source->forceFill(['scope_rewrite_id' => $rewriteId, 'scope_rewrite_company_id' => $this->destination->id])->save();
    $move = new RewriteSourceScopeJob($source->id, $rewriteId);
    $pressure = $this->mock(SourceWritePressureService::class);
    $pressure->shouldReceive('isUnderPressure')->once()->andThrow(new PDOException('SQL with private revision bindings'));
    $pressure->shouldReceive('isResourceLimit')->once()->andReturnFalse();

    expect(fn () => $move->handle(app(SourceSyncService::class), app(RewriteSourceScopeAction::class)))
        ->toThrow(RuntimeException::class, 'The database could not finish the source move.');
    expect($source->refresh()->scope_rewrite_id)->toBe($rewriteId)
        ->and($move->backoff())->toBe([60, 120, 240, 480]);
});

it('reports a terminal move failure and keeps the original scope visible for a confirmed retry', function (): void {
    Queue::fake();
    Log::spy();
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner);
    $source = $this->source;
    $item = Item::factory()->create($source->only(['organisation_id', 'company_id', 'product_id']) + ['source_id' => $source->id]);
    $vault = VaultVersion::factory()->create(['organisation_id' => $source->organisation_id]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$item->id]);
    $revision = ItemRevision::query()->where('item_id', $item->id)->sole();
    $metadata = $revision->metadata;
    $revision->update(['metadata' => []]);
    $this->patch(route('sources.move', $source), $this->payload)->assertSessionHasNoErrors();
    $source->forceFill(['updated_at' => now()->subHour()])->save();
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sources.0.sync_status', 'restarting')->where('sources.0.last_sync_report.reason', 'move_stalled'));
    $move = Queue::pushed(RewriteSourceScopeJob::class)->sole()->withFakeQueueInteractions();
    $move->handle(app(SourceSyncService::class), app(RewriteSourceScopeAction::class));
    $failure = new SourceScopeRewriteException('move_invalid_revision');
    $move->assertFailedWith($failure);
    $move->failed($failure);

    expect($source->refresh()->scopeId())->toBe($this->product->id)
        ->and($source->scope_rewrite_failed_reason)->toBe('move_invalid_revision');
    $this->get(route('explorer.show', $item))->assertOk();
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sources.0.sync_status', 'failed')->where('sources.0.last_sync_report.reason', 'move_invalid_revision'));
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Source move failed.'
        && $context['reason'] === 'move_invalid_revision');

    $revision->update(['metadata' => $metadata]);
    $this->patch(route('sources.move', $source), $this->payload)->assertSessionHasNoErrors();
    $retry = Queue::pushed(RewriteSourceScopeJob::class)->last();
    expect($retry->rewriteId)->not->toBe($move->rewriteId);
    $retry->handle(app(SourceSyncService::class), app(RewriteSourceScopeAction::class));
    expect($source->refresh()->scopeId())->toBe($this->destination->id);
});

it('caps pressure deferrals for an accepted move', function (): void {
    Log::spy();
    $source = $this->source;
    $rewriteId = Str::uuid7()->toString();
    $source->forceFill([
        'scope_rewrite_id' => $rewriteId, 'scope_rewrite_company_id' => $this->destination->id,
        'scope_rewrite_deferrals' => 11,
    ])->save();
    $capacityError = new PDOException('Fixture resource limit.', 1041);
    $pressure = $this->mock(SourceWritePressureService::class);
    $pressure->shouldReceive('isUnderPressure')->once()->andThrow($capacityError);
    $pressure->shouldReceive('isResourceLimit')->once()->with($capacityError)->andReturnTrue();
    $move = (new RewriteSourceScopeJob($source->id, $rewriteId))->withFakeQueueInteractions();
    $move->handle(app(SourceSyncService::class), app(RewriteSourceScopeAction::class));
    $move->assertFailedWith(new SourceScopeRewriteException('move_database_busy'));
    expect($source->refresh()->scope_rewrite_deferrals)->toBe(12);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Source move deferred.'
        && $context['reason'] === 'database_busy');
});

it('resets trust and requires fresh personal-data consent when a source changes company', function (): void {
    $consentId = Str::uuid7()->toString();
    $source = $this->source;
    $source->forceFill([
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
        'trust_level' => TrustLevelEnum::Authoritative,
        'last_sync_report' => [Source::DECLARED_TRUST_REPORT_KEY => 'authoritative'],
        'last_synced_commit' => str_repeat('a', 40),
        'personal_data_consent_id' => $consentId,
    ])->save();
    $item = Item::factory()->create([
        'source_id' => $source->id,
        'organisation_id' => $source->organisation_id,
        'company_id' => $source->company_id,
        'product_id' => $source->product_id,
        'visibility' => VisibilityEnum::Restricted,
        'personal_data_consent_id' => $consentId,
    ]);
    $settings = route('repositories.personal-data.update', $source);
    $confirmation = [
        'allows_personal_data' => true, 'confirmed' => true, 'password' => 'password',
        'personal_data_configuration' => $source->personalDataConfigurationFingerprint(),
    ];

    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner)->get(route('explorer.show', $item))->assertOk();
    $this->patch(route('sources.move', $source), $this->payload)->assertSessionHasNoErrors();

    expect($source->refresh()->maximum_trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($source->trust_level)->toBe(TrustLevelEnum::Untrusted)
        ->and($source->declaredTrustLevel())->toBeNull()
        ->and($source->personal_data_consent_id)->toBeNull()
        ->and($source->last_synced_commit)->toBeNull();
    $this->get(route('explorer.show', $item))->assertNotFound();
    $this->patchJson($settings, $confirmation)->assertUnprocessable()
        ->assertJsonValidationErrors('personal_data_configuration');

    $this->patch($settings, [
        ...$confirmation, 'personal_data_configuration' => $source->personalDataConfigurationFingerprint(),
    ])->assertSessionHasNoErrors();
    expect($source->refresh()->personal_data_consent_id)->not->toBeNull()->not->toBe($consentId);
    $this->get(route('explorer.show', $item))->assertNotFound();

    $trustAudit = Activity::query()->where('event', 'source.trust_changed')->sole();
    expect($trustAudit->properties->get('from'))->toBe('authoritative')
        ->and($trustAudit->properties->get('to'))->toBe('untrusted')
        ->and((int) $trustAudit->causer_id)->toBe($this->owner->id);
    $consentAudit = Activity::query()->where('event', 'source.personal_data_changed')->orderBy('id')->get();
    expect($consentAudit->pluck('properties.from')->all())->toBe([true, false])
        ->and($consentAudit->pluck('properties.to')->all())->toBe([false, true])
        ->and($consentAudit->pluck('causer_id')->all())->toBe([(string) $this->owner->id, (string) $this->owner->id]);
});

it('preserves trust and consent when the destination stays inside the same company', function (): void {
    $consentId = Str::uuid7()->toString();
    $source = $this->source;
    $source->forceFill([
        'maximum_trust_level' => TrustLevelEnum::Authoritative,
        'trust_level' => TrustLevelEnum::Authoritative,
        'personal_data_consent_id' => $consentId,
    ])->save();
    assignOrganisationRole($this->owner, AppRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($this->owner)->patch(route('sources.move', $source), [
        ...$this->payload, 'scope_id' => $source->company_id,
    ])->assertSessionHasNoErrors();

    expect($source->refresh()->scope_type)->toBe(ScopeTypeEnum::Company)
        ->and($source->maximum_trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->trust_level)->toBe(TrustLevelEnum::Authoritative)
        ->and($source->personal_data_consent_id)->toBe($consentId);
    $this->assertDatabaseMissing('activity_log', ['event' => 'source.trust_changed']);
    $this->assertDatabaseMissing('activity_log', ['event' => 'source.personal_data_changed']);
});

it('enforces the dedicated permission, actor scope, and confirmation on the move route', function (): void {
    $url = route('sources.move', $this->source);
    $this->actingAs($this->owner)->patch($url, $this->payload)->assertForbidden();

    $this->actingAs(grantInstanceSuperAdmin($this->owner));
    $this->withoutAutomaticIdentityConfirmation()->patchJson($url, $this->payload)
        ->assertStatus(423)->assertJsonPath('purpose', 'sources.move');
    expect($this->source->refresh()->scope_type)->not->toBe(ScopeTypeEnum::Company);
    $this->withoutAutomaticIdentityConfirmation(false);
    $this->patch($url, [...$this->payload, 'confirmed' => false])->assertSessionHasErrors('confirmed');
    $this->patch($url, [...$this->payload, 'from_scope_id' => $this->destination->id])
        ->assertSessionHasErrors('scope_id');
    $this->patch($url, [...$this->payload, 'scope_id' => Company::factory()->client()->create()->id])
        ->assertForbidden();

    $this->assertDatabaseMissing('activity_log', ['event' => 'source.moved']);
    expect($this->source->refresh()->product_id)->toBe($this->product->id);
});

it('waits for the import lease before moving a source', function (): void {
    $this->actingAs(grantInstanceSuperAdmin($this->owner));
    $lock = app(SourceSyncService::class)->lockFor($this->source->id);
    expect($lock->get())->toBeTrue();

    try {
        $this->patch(route('sources.move', $this->source), $this->payload)->assertSessionHasErrors('scope_id');
        expect($this->source->refresh()->product_id)->toBe($this->product->id);
    } finally {
        $lock->release();
    }
});

it('refuses a bearer key at the human move route', function (): void {
    $owner = grantInstanceSuperAdmin($this->owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $this->principal, 'Source manager', ScopeTypeEnum::Organisation, $this->organisation->id, RoleEnum::Owner,
        VisibilityEnum::Restricted, scopes: [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::SourcesWrite->value], createdBy: $owner,
    );

    $this->withToken($issued['plain'])->patchJson(route('sources.move', $this->source), $this->payload)->assertUnauthorized();
    expect($this->source->refresh()->product_id)->toBe($this->product->id);
});

it('cannot materialise a proposal from the previous product after its source leaves that product', function (): void {
    $proposal = Proposal::factory()->accepted()->create([
        'organisation_id' => $this->organisation->id, 'company_id' => $this->source->company_id,
        'product_id' => $this->product->id, 'scope_id' => $this->product->id, 'scope_type' => ScopeTypeEnum::Product,
        'source_id' => $this->source->id, 'materialisation_status' => ProposalMaterialisationStatusEnum::Pending,
    ]);
    $this->actingAs(grantInstanceSuperAdmin($this->owner))->patch(route('sources.move', $this->source), $this->payload)
        ->assertSessionHasNoErrors();

    Process::fake();
    $materialised = app(MaterialiseProposalAction::class)->execute($proposal->refresh());

    expect($materialised->materialisation_status)->toBe(ProposalMaterialisationStatusEnum::Failed);
    Process::assertNothingRan();
});
