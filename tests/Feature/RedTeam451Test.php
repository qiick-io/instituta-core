<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\File;

beforeEach(function (): void {
    $this->brainPath = storage_path('framework/testing/redteam-'.uniqid());
    File::copyDirectory(base_path('tests/Unit/Brain/Fixtures/native'), $this->brainPath);
    File::put($this->brainPath.'/rules/brand.md', "---\ntitle: Brand\narea: rules\n---\n\n# Brand\n\nThe brand.\n");

    $this->organisation = Organisation::factory()->create();
    $this->source = app(SourceRegistryService::class)->add($this->organisation, 'Fixture', SourceProviderEnum::Local, localPath: $this->brainPath, ref: null, isShared: true);
    app(SourceSyncService::class)->sync($this->source->fresh());

    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $created = app(CreateApiKeyAction::class)->execute(principal: $principal, name: 'reader', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id, role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Internal);
    $this->headers = ['Authorization' => 'Bearer '.$created['plain']];
});

afterEach(fn () => File::deleteDirectory($this->brainPath));

it('keeps syncing after a keyless file is moved and a new file takes its old path', function (): void {
    $rules = $this->brainPath.'/rules/';
    File::move($rules.'brand.md', $rules.'brand-old.md');
    app(SourceSyncService::class)->sync($this->source->fresh());
    expect(Item::query()->where('source_id', $this->source->id)->where('path', 'rules/brand-old.md')->value('stable_key'))->toBe('rules/brand');

    // A routine "rename and start a fresh file under the old name" in one later commit.
    File::put($rules.'brand.md', "---\ntitle: Brand v2\narea: rules\n---\n\n# Brand v2\n\nNew brand.\n");
    $report = app(SourceSyncService::class)->sync($this->source->fresh());

    expect($report['reason'] ?? null)->not->toBe('sync_failed')
        ->and(Item::query()->where('source_id', $this->source->id)->where('path', 'rules/brand.md')->exists())->toBeTrue();
});

it('resolves an old path shared by two former occupants to the latest one', function (): void {
    $rules = $this->brainPath.'/rules/';
    File::put($rules.'a.md', "---\nstable_key: first\n---\n\n# First\n\nOne.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());
    File::move($rules.'a.md', $rules.'b-first.md');
    app(SourceSyncService::class)->sync($this->source->fresh());

    File::put($rules.'a.md', "---\nstable_key: second\n---\n\n# Second\n\nTwo.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());
    File::move($rules.'a.md', $rules.'z-second.md');
    app(SourceSyncService::class)->sync($this->source->fresh());

    $second = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'second')->sole();
    $this->getJson('/api/v1/items/'.$second->id.'?reference=rules/a.md', $this->headers)
        ->assertOk()->assertJsonPath('stable_key', 'second');
});

it('does not confirm an old path the caller cannot read through its alias', function (): void {
    File::ensureDirectoryExists($this->brainPath.'/secret');
    File::put($this->brainPath.'/secret/layoffs-2027.md', "---\nstable_key: plan\narea: rules\n---\n\n# Plan\n\nPublic now.\n");
    app(SourceSyncService::class)->sync($this->source->fresh());
    File::move($this->brainPath.'/secret/layoffs-2027.md', $this->brainPath.'/rules/plan.md');
    app(SourceSyncService::class)->sync($this->source->fresh());

    $principal = Principal::factory()->create(['organisation_id' => $this->organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_id' => $this->organisation->id, 'path_prefixes' => ['rules']]);
    $key = app(CreateApiKeyAction::class)->execute(principal: $principal, name: 'rules only', scopeType: ScopeTypeEnum::Organisation, scopeId: $this->organisation->id, role: RoleEnum::Member, maxVisibility: VisibilityEnum::Internal);
    $headers = ['Authorization' => 'Bearer '.$key['plain']];
    $item = Item::query()->where('source_id', $this->source->id)->where('stable_key', 'plan')->sole();

    $this->getJson('/api/v1/items/'.$item->id, $headers)->assertOk();
    $this->getJson('/api/v1/changes?scope='.$this->organisation->id.'&since=instituta@v1', $headers)
        ->assertOk()->assertJsonPath('changes.0.previous_path', null);
    $this->getJson('/api/v1/items/'.$item->id.'?reference=secret/layoffs-2027.md', $headers)->assertNotFound();
});
