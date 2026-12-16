<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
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
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\WriteResourceGrantAction;

it('matches the full evaluator for revision keys and bodies across credential scopes', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This parity test exercises the MySQL revision plan.');
    }

    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $otherCompany = Company::factory()->for($organisation)->create();
    $inheriting = Product::factory()->for($company)->inheriting()->create();
    $isolated = Product::factory()->for($company)->create(['inherits_from_parent' => false]);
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
        [ScopeTypeEnum::Organisation, $organisation->id, ['organisation', 'company', 'inheriting', 'isolated', 'moving', 'sibling', 'historical']],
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
