<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\UpdateSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\SourceFormData;
use App\Enums\RoleEnum as ApplicationRoleEnum;
use App\Enums\SourceProviderEnum;
use App\Enums\SyncStatusEnum;
use App\Jobs\SyncSourceJob;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\BrainRequestScopeService;
use App\Services\ClientErasureService;
use App\Services\ClientExportService;
use App\Services\GlobalSearchService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use App\Services\VaultSnapshotService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Enums\ProtocolVersion;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    Queue::fake();
    Storage::fake('local');
    config(['instituta.mcp.enabled' => true, 'instituta.files_disk' => 'local']);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, ApplicationRoleEnum::Admin, $this->organisation->id);
    $this->brainPath = storage_path('framework/testing/personal-data-'.Str::uuid7());
    File::ensureDirectoryExists($this->brainPath);
    File::put($this->brainPath.'/operations.md', "# Operations\n\nOrdinary handbook text.");
    File::put($this->brainPath.'/directory.md', "---\nvisibility: public\n---\n# Staff directory\n\nContact coordinator@fixture.localhost.");
    File::put($this->brainPath.'/mixed.md', "# Mixed\n\nContact coordinator@fixture.localhost.\n\nDB_PASSWORD=synthetic-local-password");
    File::put($this->brainPath.'/private-key.md', "# Private key\n\n-----BEGIN OPENSSH PRIVATE KEY-----\nFixture.");
    File::put($this->brainPath.'/token.md', "# Token\n\n".'ghp_'.str_repeat('aB2', 12));
    File::put($this->brainPath.'/credentials.md', '# Credentials'."\n\nhttps://operator:synthetic-password@example.org/repository");
    $this->source = app(SourceRegistryService::class)->add(
        $this->organisation, 'Operating Handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, isShared: true,
    );
    $this->settingRoute = route('repositories.personal-data.update', $this->source);
});

afterEach(function (): void {
    File::deleteDirectory($this->brainPath);
});

/** @return array<string, bool|string> */
function personalDataSetting(Source $source, bool $isEnabling = true): array
{
    return [
        'allows_personal_data' => $isEnabling,
        'personal_data_configuration' => $source->refresh()->personalDataConfigurationFingerprint(),
        ...($isEnabling ? ['confirmed' => true, 'password' => 'password'] : []),
    ];
}

/** @param array<string, string> $headers
 * @param  array<string, mixed>  $parameters
 */
function personalDataMcpCall(TestCase $test, array $headers, string $method, array $parameters): TestResponse
{
    return $test->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => $parameters,
    ], [
        ...$headers,
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ]);
}

it('ingests approved personal data as restricted content while skipping secrets and unapproved sources', function (): void {
    $sync = app(SourceSyncService::class);
    $before = $sync->sync($this->source);
    expect(Item::query()->where('source_id', $this->source->id)->pluck('path')->all())->toBe(['operations.md'])
        ->and(collect($before['skipped'])->pluck('reason', 'path')->all())->toMatchArray([
            'directory.md' => 'secret_pii:email_address',
            'mixed.md' => 'secret_pii:env_assignment',
        ]);

    $this->actingAs($this->owner)->patch($this->settingRoute, personalDataSetting($this->source))
        ->assertRedirect()->assertSessionHasNoErrors();

    $after = $sync->sync($this->source, isForced: false);
    $directory = Item::query()->where('path', 'directory.md')->sole();
    expect(Item::query()->orderBy('path')->pluck('path')->all())->toBe(['directory.md', 'operations.md'])
        ->and($directory->visibility)->toBe(VisibilityEnum::Restricted)
        ->and($directory->personal_data_consent_id)->toBe($this->source->refresh()->personal_data_consent_id)
        ->and(collect($after['skipped'])->pluck('reason', 'path')->all())->toMatchArray([
            'mixed.md' => 'secret_pii:env_assignment',
            'private-key.md' => 'secret_pii:private_key',
            'token.md' => 'secret_pii:api_token',
            'credentials.md' => 'secret_pii:password_in_url',
        ]);

    $this->get(route('explorer.show', $directory->id))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('item.has_personal_data', true)
        ->where('item.visibility', 'restricted'));

    $other = app(SourceRegistryService::class)->add(
        $this->organisation, 'Unapproved Handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, isShared: true,
    );
    $sync->sync($other);
    expect(Item::query()->where('source_id', $other->id)->pluck('path')->all())->toBe(['operations.md']);

    $reader = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($reader, $this->organisation, RoleEnum::Member, VisibilityEnum::Internal);
    $this->actingAs($reader)->get(route('explorer.show', $directory->id))->assertNotFound();
});

it('finishes a sync after an unrelated source edit without changing approval', function (): void {
    $this->actingAs($this->owner)->patch($this->settingRoute, personalDataSetting($this->source))
        ->assertRedirect()->assertSessionHasNoErrors();
    $source = $this->source->refresh();
    $approval = $source->personal_data_consent_id;
    $hasEdited = false;
    Event::listen(TransactionCommitted::class, function () use ($source, &$hasEdited): void {
        if ($hasEdited || ! $source->items()->exists()) {
            return;
        }

        $hasEdited = true;
        $this->travel(1)->seconds();
        app(UpdateSourceAction::class)->execute($source, new SourceFormData(
            name: $source->name,
            provider: $source->provider,
            remoteUrl: null,
            localPath: $source->local_path,
            ref: null,
            path: null,
            adapter: $source->adapter,
            defaultVisibility: $source->default_visibility,
            isShared: $source->is_shared,
            syncIntervalMinutes: 60,
        ), $this->owner);
    });

    $report = app(SourceSyncService::class)->sync($source);

    expect($hasEdited)->toBeTrue()
        ->and($report['items_upserted'])->toBe(2)
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and($source->sync_interval_minutes)->toBe(60)
        ->and($source->personal_data_consent_id)->toBe($approval)
        ->and($source->items()->where('path', 'directory.md')->sole()->personal_data_consent_id)->toBe($approval);
});

it('requeues a sync after consent is revoked and publishes only the newly allowed content', function (): void {
    $this->actingAs($this->owner)->patch($this->settingRoute, personalDataSetting($this->source))
        ->assertRedirect()->assertSessionHasNoErrors();
    $source = $this->source;
    $hasRevoked = false;
    Event::listen(TransactionCommitted::class, function () use ($source, &$hasRevoked): void {
        if ($hasRevoked || ! $source->items()->where('path', 'directory.md')->exists()) {
            return;
        }

        $hasRevoked = true;
        $this->patch($this->settingRoute, personalDataSetting($source, isEnabling: false))
            ->assertRedirect()->assertSessionHasNoErrors();
    });

    $sync = app(SourceSyncService::class);
    $job = (new SyncSourceJob($source->id))->withFakeQueueInteractions();
    $job->handle($sync);

    $job->assertReleased()->assertNotFailed();
    expect($hasRevoked)->toBeTrue()
        ->and($source->refresh()->sync_status)->toBe(SyncStatusEnum::Restarting)
        ->and($source->personal_data_consent_id)->toBeNull()
        ->and(VaultVersion::query()->whereNotNull('sequence')->exists())->toBeFalse();
    $this->get(route('repositories.index'))->assertInertia(fn (Assert $page) => $page
        ->where('sources.0.sync_status', 'restarting'));

    $job->handle($sync);

    expect($source->refresh()->sync_status)->toBe(SyncStatusEnum::Ok)
        ->and($source->items()->pluck('path')->all())->toBe(['operations.md'])
        ->and(VaultVersion::query()->whereNotNull('sequence')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'source.sync_failed')->exists())->toBeFalse();
});

it('requires the dedicated permission, explicit acknowledgement, and a fresh identity confirmation and audits both directions', function (): void {
    $payload = personalDataSetting($this->source);
    $target = $this->settingRoute;
    $reader = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($reader, $this->organisation, RoleEnum::Member);
    assignOrganisationRole($reader, ApplicationRoleEnum::Admin, $this->organisation->id);
    $this->actingAs($reader)->patchJson($target, $payload)->assertForbidden();

    $this->actingAs($this->owner)->patchJson(
        route('repositories.personal-data.update', Source::factory()->shared()->create()), $payload,
    )->assertForbidden();

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->patchJson($target, Arr::except($payload, ['confirmed', 'password']))
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    // Laravel's password timestamp or a password in the form no longer enables personal data.
    $this->withoutAutomaticIdentityConfirmation()->patchJson($target, $payload)
        ->assertStatus(423)->assertJsonPath('purpose', 'repositories.personal-data.update');
    $this->withoutAutomaticIdentityConfirmation(false);

    expect($this->source->refresh()->personal_data_consent_id)->toBeNull();
    $this->patchJson($target, $payload)->assertRedirect();
    $this->patchJson($target, $payload)->assertUnprocessable()->assertJsonValidationErrors('personal_data_configuration');
    $this->patchJson($target, personalDataSetting($this->source, false))->assertRedirect();

    $events = Activity::query()->where('event', 'source.personal_data_changed')->orderBy('id')->get();
    expect($events)->toHaveCount(2)
        ->and($events->pluck('causer_id')->all())->toBe([(string) $this->owner->id, (string) $this->owner->id])
        ->and($events->pluck('subject_id')->unique()->all())->toBe([$this->source->id])
        ->and($events->pluck('properties.from')->all())->toBe([false, true])
        ->and($events->pluck('properties.to')->all())->toBe([true, false])
        ->and($events->whereNotNull('created_at'))->toHaveCount(2);
});

it('cannot enable approval by editing source fields and revokes approval when the location changes', function (): void {
    $source = Source::factory()->github()->shared()->create(['organisation_id' => $this->organisation->id]);
    $update = [
        'name' => $source->name,
        'provider' => $source->provider->value,
        'remote_url' => $source->remote_url,
        'ref' => 'main',
        'adapter' => $source->adapter->value,
        'default_visibility' => $source->default_visibility->value,
        'allows_personal_data' => true,
        'personal_data_consent_id' => Str::uuid7()->toString(),
    ];
    $this->actingAs($this->owner)->put(route('repositories.update', $source), $update)
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($source->refresh()->personal_data_consent_id)->toBeNull()
        ->and($source->is_shared)->toBeTrue();

    $this->patch(route('repositories.personal-data.update', $source), personalDataSetting($source))->assertRedirect();
    $this->put(route('repositories.update', $source), [...$update, 'ref' => 'another-branch'])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect($source->refresh()->personal_data_consent_id)->toBeNull()
        ->and(Activity::query()->where('event', 'source.personal_data_changed')->orderBy('id')->get()->pluck('properties.to')->all())
        ->toBe([true, false]);
});

it('takes effect immediately across live reads, search, revisions, and changes before a resync', function (): void {
    $this->actingAs($this->owner)->patch($this->settingRoute, personalDataSetting($this->source))->assertRedirect();
    $sync = app(SourceSyncService::class);
    $sync->sync($this->source);

    $directory = Item::query()->where('path', 'directory.md')->sole();
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Organisation, $this->organisation->id);
    $snapshots = app(VaultSnapshotService::class);
    $version = $snapshots->latest($perimeter);
    $target = route('explorer.show', $directory->id);
    expect($snapshots->find($perimeter, $version, $directory->id, false))->not->toBeNull()
        ->and(Item::query()->withinPerimeter($perimeter->forAgent())->whereKey($directory->id)->exists())->toBeFalse();

    $this->get($target)->assertOk();
    expect(app(GlobalSearchService::class)->search($this->owner, 'Staff directory', $perimeter))->not->toBe([]);
    $this->patch($this->settingRoute, personalDataSetting($this->source, false))->assertRedirect();
    $this->get($target)->assertNotFound();

    expect(Item::query()->whereKey($directory->id)->exists())->toBeTrue()
        ->and($this->source->refresh()->last_synced_commit)->toBeNull()
        ->and($snapshots->find($perimeter, $version, $directory->id, false))->toBeNull()
        ->and(ItemChange::query()->withinPerimeter($perimeter)->where('item_id', $directory->id)->exists())->toBeFalse()
        ->and(app(GlobalSearchService::class)->search($this->owner, 'Staff directory', $perimeter))->toBe([]);

    $sync->sync($this->source, isForced: false);
    expect(Item::query()->whereKey($directory->id)->exists())->toBeFalse()
        ->and(ItemRevision::query()->where('item_id', $directory->id)->exists())->toBeTrue();
    $this->patch($this->settingRoute, personalDataSetting($this->source))->assertRedirect();
    $this->get($target)->assertNotFound();
    $sync->sync($this->source, isForced: false);
    $this->get($target)->assertOk();
    expect($snapshots->find($perimeter, $version, $directory->id, false))->toBeNull();
});

it('exposes source state through REST and MCP without accepting a change or returning protected content', function (): void {
    $payload = personalDataSetting($this->source);
    $this->actingAs($this->owner)->patch($this->settingRoute, $payload)->assertRedirect();
    app(SourceSyncService::class)->sync($this->source);
    $directory = Item::query()->where('path', 'directory.md')->sole();
    $this->app['auth']->guard('web')->logout();

    $key = app(CreateApiKeyAction::class)->execute(
        $this->principal, 'Test API key', ScopeTypeEnum::Organisation, $this->organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted,
    );
    $headers = ['Authorization' => 'Bearer '.$key['plain']];
    $this->getJson('/api/v1/scopes', $headers)->assertOk()
        ->assertJsonPath('sources.0.allows_personal_data', true)
        ->assertJsonMissingPath('sources.0.personal_data_configuration')
        ->assertJsonMissingPath('sources.0.personal_data_consent_id');
    $this->getJson('/api/v1/items/'.$directory->id, $headers)->assertNotFound();
    $this->patchJson($this->settingRoute, $payload, $headers)->assertUnauthorized();
    $this->patchJson('/api/v1/scopes', $payload, $headers)->assertMethodNotAllowed();

    $identity = personalDataMcpCall($this, $headers, 'resources/read', ['uri' => 'instituta://me'])->assertOk();
    expect(json_decode($identity->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR)['sources'][0]['allows_personal_data'])->toBeTrue();
    personalDataMcpCall($this, $headers, 'tools/call', ['name' => 'instituta_read', 'arguments' => ['id' => $directory->id]])
        ->assertOk()->assertDontSee('coordinator@fixture.localhost');
    personalDataMcpCall($this, $headers, 'tools/call', ['name' => 'instituta_source_personal_data', 'arguments' => $payload])
        ->assertBadRequest()->assertJsonPath('error.code', -32602);
});

it('exports and erases protected client revisions and cached assets after a disable and resync', function (): void {
    $company = Company::factory()->client()->create(['organisation_id' => $this->organisation->id]);
    $source = app(SourceRegistryService::class)->add(
        $this->organisation, 'Client handbook', SourceProviderEnum::Local,
        localPath: $this->brainPath, ref: null, scopeType: ScopeTypeEnum::Company, companyId: $company->id,
    );
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><text>coordinator@fixture.localhost</text></svg>';
    File::put($this->brainPath.'/contacts.svg', $svg);
    File::put($this->brainPath.'/secrets.svg', '<svg><!--'."\nDB_PASSWORD=synthetic-local-password\n".'--></svg>');
    $target = route('repositories.personal-data.update', $source);
    $this->actingAs($this->owner)->patch($target, personalDataSetting($source))->assertRedirect();

    $sync = app(SourceSyncService::class);
    $sync->sync($source);
    $asset = Item::query()->where('source_id', $source->id)->where('path', 'contacts.svg')->sole();
    $assetPath = route('brain.assets.show', $asset->id);
    $this->get($assetPath)->assertOk();
    $this->patch($target, personalDataSetting($source, false))->assertRedirect();
    $this->get($assetPath)->assertNotFound();
    $sync->sync($source);

    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Organisation, $this->organisation->id);
    $export = app(ClientExportService::class)->export($company, $perimeter, $this->brainPath.'/export', $this->owner);
    $index = json_decode(File::get($export['path'].'/index.json'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($index['items'], 'path'))->toBe(['operations.md'])
        ->and(array_column(array_column($index['personal_data_revisions'], 'item'), 'path'))->toContain('contacts.svg', 'directory.md')
        ->not->toContain('secrets.svg');
    $exportedAsset = array_key_first($index['protected_assets']);
    expect(File::get($export['path'].'/'.$exportedAsset))->toBe($svg);

    $download = app(ClientExportService::class)->zipExportDirectory($export['request'], $company->slug);
    $zip = new ZipArchive;
    expect($zip->open($download, ZipArchive::RDONLY))->toBeTrue()
        ->and($zip->getFromName($exportedAsset))->toBe($svg);
    $zip->close();
    File::delete($download, $export['path'].'/'.$exportedAsset);

    expect(fn () => app(ClientErasureService::class)->erase($export['request'], $this->owner))
        ->toThrow(InvalidArgumentException::class, 'A protected attachment is missing or changed in the export. Create a complete client export first.');
    File::put($export['path'].'/'.$exportedAsset, $svg);

    $cache = 'organisations/'.$this->organisation->id.'/brain-assets/protected/'.$source->id;
    expect(Storage::disk('local')->allFiles($cache))->toHaveCount(1);

    app(ClientErasureService::class)->erase($export['request'], $this->owner);
    expect(ItemRevision::query()->where('source_id', $source->id)->exists())->toBeFalse()
        ->and(ItemChange::query()->where('source_id', $source->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles($cache))->toBe([]);
});
