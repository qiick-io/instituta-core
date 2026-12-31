<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\VaultSnapshotService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\WriteResourceGrantAction;

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This parity test exercises the MySQL revision plan.');
    }
});

it('matches the full evaluator for revision keys and bodies across credential scopes', function (): void {
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $otherCompany = Company::factory()->for($organisation)->create();
    $inheriting = Product::factory()->for($company)->inheriting()->create();
    $isolated = Product::factory()->for($company)->create(['inherits_from_parent' => false]);
    $otherProduct = Product::factory()->for($otherCompany)->create();
    $source = Source::factory()->for($organisation)->create();
    $movingSource = Source::factory()->for($organisation)->for($company)->for($inheriting)->create([
        'scope_type' => ScopeTypeEnum::Product,
    ]);
    $foreignSource = Source::factory()->create();
    $vault = VaultVersion::factory()->for($organisation)->create();

    $revisions = [];
    foreach ([
        'organisation' => [],
        'company' => ['company_id' => $company->id],
        'inheriting' => ['company_id' => $company->id, 'product_id' => $inheriting->id],
        'isolated' => ['company_id' => $company->id, 'product_id' => $isolated->id],
        // A physically rewritten row stays in the source's original scope until the move commits.
        'moving' => ['source_id' => $movingSource->id, 'company_id' => $company->id, 'product_id' => $isolated->id],
        'sibling' => ['company_id' => $otherCompany->id],
        'other-product' => ['company_id' => $otherCompany->id, 'product_id' => $otherProduct->id],
        'foreign' => ['source_id' => $foreignSource->id, 'organisation_id' => $foreignSource->organisation_id],
        'restricted' => ['visibility' => VisibilityEnum::Restricted],
        'historical' => [],
    ] as $layer => $coordinates) {
        $item = Item::factory()->for($source)->create($coordinates);
        $revisions[$layer] = ItemRevision::query()->create([
            ...$item->only(['organisation_id', 'company_id', 'product_id', 'source_id', 'path', 'stable_key', 'area', 'type', 'visibility']),
            'item_id' => $item->id,
            'revision_hash' => hash('sha256', $item->id),
            'metadata' => [],
            'created_at' => now(),
        ]);
        DB::table('vault_version_items')->insert([
            'vault_version_id' => $vault->id,
            'item_id' => $item->id,
            'item_revision_id' => $revisions[$layer]->id,
        ]);

        if ($layer === 'historical') {
            $item->update(['visibility' => VisibilityEnum::Restricted]);
        }
    }

    $actor = app(BrainPerimeterActorResolverService::class);
    $access = app(BrainPerimeterQueryService::class);

    foreach ([
        [ScopeTypeEnum::Organisation, $organisation->id, ['organisation', 'company', 'inheriting', 'isolated', 'moving', 'sibling', 'other-product', 'historical']],
        [ScopeTypeEnum::Company, $company->id, ['company', 'inheriting', 'isolated', 'moving']],
        [ScopeTypeEnum::Product, $inheriting->id, ['organisation', 'company', 'inheriting', 'moving', 'historical']],
        [ScopeTypeEnum::Product, $isolated->id, ['isolated']],
    ] as [$scopeType, $scopeId, $visibleLayers]) {
        $principal = Principal::factory()->for($organisation)->person()->create();
        $grant = createBrainGrant(['principal_id' => $principal->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId]);
        $key = app(CreateApiKeyAction::class)->execute(
            $principal, 'Revision reader', $scopeType, $scopeId, RoleEnum::Member, VisibilityEnum::Internal,
        )['key'];
        $perimeter = app(BrainRequestScopeService::class)->fromApiKey($key);
        $expected = collect($visibleLayers)->map(fn (string $layer): string => $revisions[$layer]->id)->sort()->values()->all();
        $visible = function () use ($access, $actor, $key, $perimeter, $vault): array {
            return $actor->forConsoleCredential($key, function () use ($access, $perimeter, $vault): array {
                $request = $access->request($perimeter, BrainResourceRegistryService::READ);
                $fullEvaluatorKeys = app(PerimeterEvaluatorService::class)->constraintFor($request)->query()
                    ->where('record_key', 'like', 'item_revisions:%')->orderBy('record_key')->pluck('record_key');
                $revisions = $access->restrict(ItemRevision::query(), $perimeter, shouldUseRecordLookup: true);
                $bodies = $revisions->whereRaw('1 = 0')->orWhereNotNull('id')->orderBy('id')->get()->modelKeys();
                $snapshots = app(VaultSnapshotService::class);
                $pinned = $snapshots->revisions($perimeter, $vault);
                if ($perimeter->scopeType === ScopeTypeEnum::Product) {
                    expect($pinned->toSql())->toContain('CASE WHEN `item_revisions`.`product_id` IS NULL');
                }
                $ids = $pinned->orderBy('id')->pluck('item_revisions.id')->all();
                $publishedIds = $snapshots->revisions($perimeter, $vault, isPublishedFallback: true)
                    ->orderBy('id')->pluck('item_revisions.id')->all();

                return [$fullEvaluatorKeys->map(fn (string $key): string => substr($key, strlen('item_revisions:')))->all(), $bodies, $ids, $publishedIds];
            });
        };

        $movingSource->forceFill(['scope_rewrite_id' => $movingSource->id])->save();
        try {
            $alsoCurrent = array_values(array_diff($expected, [$revisions['historical']->id]));
            expect($visible())->toBe([$expected, $expected, $alsoCurrent, $expected]);
        } finally {
            $movingSource->forceFill(['scope_rewrite_id' => null])->save();
        }

        app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
            ->revoke($grant->publicId, $organisation->id, 'revision-reader-revoked'));

        // The already resolved perimeter and key cannot retain a revoked principal grant.
        expect($visible())->toBe([[], [], [], []]);
    }
});

it('unions eligible shared revisions with direct product revisions while inheritance is enabled', function (): void {
    $organisation = Organisation::factory()->create();
    $publisher = Company::factory()->for($organisation)->create();
    $recipient = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($recipient)->inheriting()->create();
    app(ResetLegacySourceSharingAction::class)->execute();

    $shared = Source::factory()->shared()->for($organisation)->create([
        'company_id' => $publisher->id,
        'scope_type' => ScopeTypeEnum::Company,
    ]);
    $unshared = Source::factory()->for($organisation)->for($publisher)->create(['scope_type' => ScopeTypeEnum::Company]);
    $localSource = Source::factory()->for($organisation)->for($recipient)->for($product)->create(['scope_type' => ScopeTypeEnum::Product]);
    $visible = Item::factory()->for($shared)->for($publisher)->create();
    $restricted = Item::factory()->for($shared)->for($publisher)->restricted()->create();
    $hidden = Item::factory()->for($unshared)->for($publisher)->create();
    $local = Item::factory()->for($localSource)->for($recipient)->for($product)->create();
    $vault = VaultVersion::factory()->for($organisation)->create();
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$local->id, $visible->id, $restricted->id, $hidden->id]);

    $principal = Principal::factory()->for($organisation)->create();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id]);
    $key = app(CreateApiKeyAction::class)->execute(
        $principal, 'Shared revision reader', ScopeTypeEnum::Product, $product->id, RoleEnum::Member, VisibilityEnum::Internal,
    )['key'];
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($key);

    app(BrainPerimeterActorResolverService::class)->forConsoleCredential($key, function () use ($perimeter, $vault, $local, $visible, $product, $shared): void {
        $pinned = fn () => app(VaultSnapshotService::class)->revisions($perimeter, $vault);
        expect($pinned()->toSql())->toContain('CASE WHEN `item_revisions`.`product_id` IS NULL', '`shared_source_records`')
            ->and($pinned()->pluck('item_revisions.item_id')->all())->toEqualCanonicalizing([$local->id, $visible->id]);

        $product->update(['inherits_from_parent' => false]);
        expect($pinned()->pluck('item_revisions.item_id')->all())->toBe([$local->id]);

        $product->update(['inherits_from_parent' => true]);
        $shared->update(['is_shared' => false]);
        expect($pinned()->pluck('item_revisions.item_id')->all())->toBe([$local->id]);
    });
});

it('limits a delegated product key to its selected product and current owner grant', function (string $boundaryChange): void {
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create(['inherits_from_parent' => false]);
    $sibling = Product::factory()->for($company)->create();
    $source = Source::factory()->for($organisation)->for($company)->create(['scope_type' => ScopeTypeEnum::Company]);
    $localSource = Source::factory()->for($organisation)->for($company)->for($product)->create([
        'scope_type' => ScopeTypeEnum::Product,
        'default_visibility' => VisibilityEnum::Restricted,
    ]);
    $siblingSource = Source::factory()->for($organisation)->for($company)->for($sibling)->create(['scope_type' => ScopeTypeEnum::Product]);
    $local = Item::factory()->for($localSource)->for($company)->for($product)->restricted()->create();
    $other = Item::factory()->for($siblingSource)->for($company)->for($sibling)->create();
    $parent = Item::factory()->for($source)->for($company)->create();
    $vault = VaultVersion::factory()->for($organisation)->create();
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$local->id, $other->id, $parent->id]);

    $owner = Principal::factory()->for($organisation)->create();
    $agent = Principal::factory()->agent()->for($organisation)->create(['owner_principal_id' => $owner->id]);
    $companyGrant = ['scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company->id];
    $expiresAt = now()->addHour();
    createBrainGrant([...$companyGrant, 'principal_id' => $owner->id, 'expires_at' => $expiresAt], isOwner: true);
    createBrainGrant(['principal_id' => $agent->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id], isOwner: true);
    $key = app(CreateApiKeyAction::class)->execute(
        $agent, 'Delegated revision reader', ScopeTypeEnum::Product, $product->id, RoleEnum::Owner, VisibilityEnum::Restricted,
    )['key'];
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($key);

    app(BrainPerimeterActorResolverService::class)->forConsoleCredential($key, function () use ($perimeter, $vault, $local, $key, $expiresAt, $owner, $agent, $boundaryChange): void {
        $pinned = fn () => app(VaultSnapshotService::class)->revisions($perimeter, $vault);
        expect($pinned()->toSql())->toContain('CASE WHEN `item_revisions`.`product_id` IS NULL')
            ->and($pinned()->pluck('item_revisions.item_id')->all())->toBe([$local->id]);

        if ($boundaryChange === 'expiry') {
            $this->travelTo($expiresAt, function () use ($key, $pinned): void {
                expect($key->refresh()->expires_at->isFuture())->toBeTrue()
                    ->and($pinned()->pluck('item_revisions.item_id')->all())->toBe([]);
            });

            return;
        }

        $principal = $boundaryChange === 'owner' ? $owner : $agent;
        app(PrincipalDirectoryContract::class)->deactivate(AccessPrincipal::query()->findOrFail($principal->id), DeactivationReasonEnum::Admin);
        expect($pinned()->pluck('item_revisions.item_id')->all())->toBe([]);
    });
})->with([
    'company grant expires' => 'expiry',
    'owner principal is deactivated' => 'owner',
    'agent principal is deactivated' => 'agent',
]);

it('starts an unbounded snapshot read from the snapshot rather than every kept revision', function (): void {
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create();
    $items = Item::factory()->count(2)->for($source)->create();
    $vault = VaultVersion::factory()->for($organisation)->create();
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, $items->modelKeys());
    $pinnedIds = DB::table('vault_version_items')->where('vault_version_id', $vault->id)->orderBy('item_revision_id')->pluck('item_revision_id')->all();
    // A revision that an older sync kept and this snapshot no longer pins.
    $older = $items->first();
    ItemRevision::query()->create([
        ...$older->only(['organisation_id', 'company_id', 'product_id', 'source_id', 'path', 'stable_key', 'area', 'type', 'visibility']),
        'item_id' => $older->id,
        'revision_hash' => hash('sha256', 'older'),
        'metadata' => [],
        'created_at' => now()->subDay(),
    ]);

    $principal = Principal::factory()->for($organisation)->person()->create();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisation->id]);
    $key = app(CreateApiKeyAction::class)->execute(
        $principal, 'Snapshot reader', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Member, VisibilityEnum::Internal,
    )['key'];
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($key);

    app(BrainPerimeterActorResolverService::class)->forConsoleCredential($key, function () use ($perimeter, $vault, $pinnedIds, $older): void {
        $snapshots = app(VaultSnapshotService::class);

        expect($snapshots->revisions($perimeter, $vault)->select('item_revisions.id')->toSql())->toStartWith('select /*+ JOIN_PREFIX(vault_version_items@vault_pin) */ `item_revisions`.`id` from')
            ->and($snapshots->revisions($perimeter, $vault)->orderBy('id')->pluck('item_revisions.id')->all())->toBe($pinnedIds)
            // MySQL reports a hint it cannot resolve as a warning and then plans without it.
            ->and(collect(DB::select('SHOW WARNINGS'))->pluck('Message')->filter(fn (string $message): bool => str_contains($message, 'vault_pin'))->all())->toBe([])
            // A read of known items or revisions keeps the plan that starts from its own list.
            ->and($snapshots->revisions($perimeter, $vault)->whereIn('item_id', [$older->id])->toSql())->not->toContain('JOIN_PREFIX(vault_version_items')
            ->and($snapshots->revisions($perimeter, $vault, itemIds: [$older->id])->toSql())->not->toContain('vault_pin');
    });
});
