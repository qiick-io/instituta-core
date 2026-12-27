<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Actions\ResetLegacySourceSharingAction;
use App\Actions\WriteBrainGrantAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Setting;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainSourcesService;
use App\Services\GapReportQueryService;
use App\Services\ReviewCountsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\DeactivationReasonEnum;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\Principal as AccessPrincipal;
use Qiick\Access\Resources\WriteResourceGrantAction;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\ApiKeys\Testing\CredentialCeilingConformanceService;
use Tests\Support\ActivityEventLabelsTestTrait;

pest()->use(ActivityEventLabelsTestTrait::class);

beforeEach(function (): void {
    $this->recordActivityEventsForLabelCheck();
});

afterEach(function (): void {
    $this->assertRecordedActivityEventLabels();
});

it('keeps complete grant predicates and the organisation boundary together', function (): void {
    $principal = Principal::factory()->person()->create();
    $foreignPrincipal = Principal::factory()->person()->create();
    $this->actingAs($principal->user);

    $grant = app(WriteBrainGrantAction::class);
    app(BrainGrantGovernanceService::class)->provision(function () use ($principal, $grant): void {
        foreach (['support' => 'handbook', 'policy' => 'public'] as $area => $path) {
            $grant->execute(GrantSubjectEnum::Principal, $principal->id, $principal->organisation_id,
                new BrainGrantData($principal->organisation_id, ScopeTypeEnum::Organisation, RoleEnum::Owner, VisibilityEnum::Internal, [$area], [$path]),
                isProvisioning: true);
        }
    });

    $create = static function (Principal $subject, string $area, string $path): Item {
        $source = Source::factory()->create(['organisation_id' => $subject->organisation_id]);

        return Item::factory()->create(['organisation_id' => $subject->organisation_id, 'company_id' => null, 'product_id' => null,
            'source_id' => $source->id, 'area' => $area, 'path' => $path, 'visibility' => VisibilityEnum::Internal]);
    };

    $support = $create($principal, 'support', 'handbook/start.md');
    $policy = $create($principal, 'policy', 'public/start.md');
    $scope = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $principal->organisation_id);
    expect($scope)->not->toBeNull();

    $list = static fn (): array => ['items' => Item::query()->withinPerimeter($scope)->orWhereNotNull('id')->orderBy('path')->pluck('id')->all()];
    expect($list())->toBe(['items' => [$support->id, $policy->id]]);
    app(PerimeterConformanceService::class)->assertHiddenRowsAreUnobservable(
        ['indexed-items'], ['indexed-items' => $list], ['indexed-items' => ['items' => [$support->id, $policy->id]]],
        function () use ($create, $principal, $foreignPrincipal): void {
            $create($principal, 'policy', 'handbook/mixed.md');
            $create($principal, 'support', 'handbook-other/prefix.md');
            $create($foreignPrincipal, 'support', 'handbook/foreign.md');
        },
    );
});

it('matches MySQL items and revisions on indexed keys inside the authorised boundary', function (): void {
    $principal = Principal::factory()->person()->create();
    $this->actingAs($principal->user);
    $organisationId = $principal->organisation_id;
    createBrainGrant(['principal_id' => $principal->id, 'areas' => ['support'], 'path_prefixes' => ['handbook']]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisationId);
    expect($perimeter)->not->toBeNull();

    $consentId = Str::uuid()->toString();
    $source = Source::factory()->create(['organisation_id' => $organisationId, 'personal_data_consent_id' => $consentId]);
    $foreignSource = Source::factory()->create();
    $visible = Item::factory()->for($source)->create(['area' => 'support', 'path' => 'handbook/visible.md']);
    $protected = Item::factory()->for($source)->create(['area' => 'support', 'path' => 'handbook/protected.md', 'personal_data_consent_id' => $consentId]);
    $wrongArea = Item::factory()->for($source)->create(['area' => 'policy', 'path' => 'handbook/wrong-area.md']);
    $wrongPath = Item::factory()->for($source)->create(['area' => 'support', 'path' => 'handbook-other/wrong-path.md']);
    $restricted = Item::factory()->for($source)->restricted()->create(['area' => 'support', 'path' => 'handbook/restricted.md']);
    $foreign = Item::factory()->for($foreignSource)->create(['area' => 'support', 'path' => 'handbook/visible.md']);

    foreach ([$visible, $protected, $wrongArea, $wrongPath, $restricted, $foreign] as $item) {
        $revision = ItemRevision::query()->create([
            ...$item->only(['organisation_id', 'source_id', 'path', 'stable_key', 'area', 'type', 'visibility', 'personal_data_consent_id']),
            'item_id' => $item->id,
            'revision_hash' => hash('sha256', $item->id),
            'metadata' => [],
            'created_at' => now(),
        ]);
        $revisions[$item->id] = $revision->id;
    }

    $source->forceFill(['personal_data_consent_id' => null])->save();

    foreach ([Item::class, ItemRevision::class] as $model) {
        $query = $model::query()->withinPerimeter($perimeter)->orWhereNotNull('id');
        $expectedId = $model === Item::class ? $visible->id : $revisions[$visible->id];
        expect((clone $query)->pluck('id')->all())->toBe([$expectedId]);

        if (DB::getDriverName() === 'mysql') {
            $table = $query->getModel()->getTable();
            expect($query->toSql())->toContain('`access_authorized`.`record_key` = `'.$table.'`.`perimeter_record_key`')
                ->toContain('`access_authorized`.`boundary_key` = `'.$table.'`.`organisation_id`')
                ->not->toContain('as `brain_records`');
            expect(Schema::hasIndex($table, ['perimeter_record_key'], 'unique'))->toBeTrue()
                ->and($query->firstOrFail()->getAttributes())->not->toHaveKey('perimeter_record_key');
        }
    }
});

it('rejects stale MySQL perimeter indexes, view projections and columns before upgrade', function (): void {
    $connection = DB::connection();

    if ($connection->getDriverName() !== 'mysql') {
        $this->markTestSkipped('MySQL uses generated perimeter keys in these views.');
    }

    $this->artisan('instituta:check')->assertSuccessful();

    Schema::table('items', fn ($table) => $table->dropUnique(['perimeter_record_key']));
    $this->artisan('instituta:check')
        ->expectsOutputToContain('Unique index on [items.perimeter_record_key] is missing.')
        ->assertFailed();
    Schema::table('items', fn ($table) => $table->unique('perimeter_record_key'));

    $grammar = $connection->getQueryGrammar();
    $definitions = array_column(Schema::getViews($connection->getDatabaseName()), 'definition', 'name');

    foreach (['items', 'item_revisions'] as $table) {
        $view = app(BrainResourceRegistryService::class)->candidateTable($table);
        $recordKey = $grammar->wrap($connection->getDatabaseName().".{$table}.perimeter_record_key");
        $legacyKey = "concat('{$table}:', ".$grammar->wrap($table.'.id').')';

        foreach ([$view, 'brain_perimeter_records'] as $viewName) {
            $legacyDefinition = str_replace($recordKey, $legacyKey, $definitions[$viewName]);
            DB::unprepared('CREATE OR REPLACE VIEW '.$grammar->wrapTable($viewName).' AS '.$legacyDefinition);
            $this->artisan('instituta:check')
                ->expectsOutputToContain("View [{$viewName}] must project [{$table}.perimeter_record_key] as [record_key].")
                ->assertFailed();
        }

        $definitions['brain_perimeter_records'] = $legacyDefinition;
        Schema::dropColumns($table, ['perimeter_record_key']);
        $this->artisan('instituta:check')
            ->expectsOutputToContain("Column [{$table}.perimeter_record_key] is missing.")
            ->expectsOutputToContain('beta schema drift: reset the database (docs/upgrade.md)')
            ->assertFailed();
    }
});

it('lists companies from their own candidates in every scope', function (ScopeTypeEnum $scope): void {
    $principal = Principal::factory()->person()->create();
    $this->actingAs($principal->user);
    $company = Company::factory()->create(['organisation_id' => $principal->organisation_id]);
    $sibling = Company::factory()->create(['organisation_id' => $principal->organisation_id]);
    $product = Product::factory()->for($company)->inheriting()->create();
    Product::factory()->for($sibling)->create();
    Product::factory()->create();
    $scopeId = match ($scope) {
        ScopeTypeEnum::Organisation => $principal->organisation_id,
        ScopeTypeEnum::Company => $company->id,
        ScopeTypeEnum::Product => $product->id,
    };
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => $scope, 'scope_id' => $scopeId]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, $scope, $scopeId);
    $companies = app(BrainPerimeterQueryService::class)->restrict(Company::query(), $perimeter);

    expect($companies->pluck('id')->all())->toEqualCanonicalizing(match ($scope) {
        ScopeTypeEnum::Organisation => [$company->id, $sibling->id],
        ScopeTypeEnum::Company => [$company->id],
        ScopeTypeEnum::Product => [],
    });

    if (DB::getDriverName() === 'mysql') {
        // Without them MySQL expands the product membership of every record in the brain.
        expect(str_contains($companies->toSql(), 'WITH brain_scoped_candidates AS'))->toBeTrue();
    }
})->with(ScopeTypeEnum::cases());

it('counts only authorized proposals and gap references in an inheriting product', function (): void {
    $principal = Principal::factory()->person()->create();
    $this->actingAs($principal->user);
    $organisationId = $principal->organisation_id;
    $company = Company::factory()->create(['organisation_id' => $organisationId]);
    $product = Product::factory()->for($company)->inheriting()->create();
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $consentId = Str::uuid()->toString();
    $source = Source::factory()->create([
        'organisation_id' => $organisationId,
        'personal_data_consent_id' => $consentId,
    ]);
    $readable = Item::factory()->for($source)->public()->create(['path' => 'notes/readable.md']);
    $formerlyRestricted = Item::factory()->for($source)->public()->create(['path' => 'notes/formerly-restricted.md']);

    foreach ([$readable, $formerlyRestricted] as $item) {
        $revision = ItemRevision::query()->create([
            ...$item->only(['organisation_id', 'source_id', 'path', 'stable_key', 'area', 'type']),
            'item_id' => $item->id,
            'visibility' => $item->is($readable) ? VisibilityEnum::Internal : VisibilityEnum::Restricted,
            'revision_hash' => hash('sha256', $item->id),
            'metadata' => [],
            'created_at' => now(),
            'personal_data_consent_id' => $consentId,
        ]);
        $proposals[$item->path] = Proposal::factory()->create([
            ...$item->only(['organisation_id', 'source_id', 'path', 'stable_key']),
            'scope_type' => ScopeTypeEnum::Product,
            'scope_id' => $product->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'proposed_by_principal_id' => $principal->id,
            'item_revision_id' => $revision->id,
        ]);
    }

    $hidden = Item::factory()->for($source)->restricted()->create();
    foreach ([$readable, $hidden] as $item) {
        GapReport::query()->create([
            'organisation_id' => $organisationId,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'scope_type' => ScopeTypeEnum::Product,
            'scope_id' => $product->id,
            'kind' => GapReportKindEnum::Missing,
            'status' => GapReportStatusEnum::Open,
            'summary' => 'Needs more detail',
            'related' => [['item' => $item->id]],
            'reported_by_principal_id' => $principal->id,
        ]);
    }

    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $product->id);
    expect($perimeter)->not->toBeNull();
    expect(app(ReviewCountsService::class)->counts($perimeter)['open_proposals'])->toBe(1);
    expect(app(GapReportQueryService::class)->openCount($perimeter))->toBe(1);
    // The proposal perimeter nests the revision perimeter; it must parse on SQLite before 3.46
    // and keep the restricted revision's proposal out. A member grant carries no export.
    $visibleProposals = fn (string $action): array => app(BrainPerimeterQueryService::class)
        ->restrict(Proposal::query(), $perimeter, $action)->pluck('id')->all();
    expect($visibleProposals(BrainResourceRegistryService::READ))->toBe([$proposals['notes/readable.md']->id])
        ->and($visibleProposals(BrainResourceRegistryService::EXPORT))->toBe([]);

    if (DB::getDriverName() === 'mysql') {
        // Each proposal proves its own key and base revision. A shared key set would hold every
        // authorized proposal and revision of the organisation in memory for one page.
        $sql = app(BrainPerimeterQueryService::class)->restrict(Proposal::query(), $perimeter)->toSql();
        expect($sql)->toContain('`review_candidate`.`record_id` = `proposals`.`id`', '`item_revisions`.`id` = `base_revision`.`id`')
            ->not->toContain('select distinct `record_key`');
    }

    $source->forceFill(['personal_data_consent_id' => null])->save();
    app()->forgetScopedInstances();

    expect(app(ReviewCountsService::class)->counts($perimeter)['open_proposals'])->toBe(0)
        ->and($visibleProposals(BrainResourceRegistryService::READ))->toBe([]);
});

it('runs the credential ceiling probe against an actual REST item', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $item = Item::factory()->create(['organisation_id' => $organisation->id, 'company_id' => null, 'product_id' => null,
        'source_id' => Source::factory()->create(['organisation_id' => $organisation->id])->id, 'visibility' => VisibilityEnum::Internal]);
    $issued = app(CreateApiKeyAction::class)->execute($principal, 'Conformance credential', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted);
    $credential = $issued['key']->refresh();
    $ceiling = Principal::query()->findOrFail($credential->ceiling_principal_id);
    $grant = app(BrainGrantService::class)->directScopeGrant($ceiling, ScopeTypeEnum::Organisation, $organisation->id);
    expect($grant?->publicId)->toBeUuid();
    $other = app(PrincipalDirectoryContract::class)->createService('ceiling', Organisation::factory()->create()->id, 'Independent ceiling');

    app(CredentialCeilingConformanceService::class)->assertConforms(
        DB::connection(), $credential->id, $other->id,
        fn (?string $boundary): int => $this->getJson('/api/v1/items/'.$item->id, [
            'Authorization' => 'Bearer '.$issued['plain'], 'X-Instituta-Organisation' => $boundary,
        ])->getStatusCode(),
        fn () => app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)->revoke($grant->publicId, $organisation->id, 'credential-revoked')),
        fn () => app(PrincipalDirectoryContract::class)->deactivate(AccessPrincipal::query()->findOrFail($principal->id), DeactivationReasonEnum::Admin),
        publicIdColumn: 'id',
    );
});

it('honours the explicit owner-equivalent ceiling and never treats an identifier as a credential', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $issuer = app(CreateApiKeyAction::class);
    $limited = $issuer->execute($principal, 'Rules credential', ScopeTypeEnum::Organisation, $organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted, areas: ['rules']);
    $followsOwner = $issuer->execute($principal, 'Owner-equivalent credential', ScopeTypeEnum::Organisation, $organisation->id,
        RoleEnum::Owner, VisibilityEnum::Restricted, isOwnerEquivalent: true);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $item = Item::factory()->create(['organisation_id' => $organisation->id, 'company_id' => null, 'product_id' => null,
        'source_id' => $source->id, 'area' => 'style', 'visibility' => VisibilityEnum::Internal]);

    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($followsOwner['key']);
    expect(Item::query()->withinPerimeter($perimeter)->whereKey($item->id)->exists())->toBeFalse();

    $this->getJson('/api/v1/items/'.$item->id, ['Authorization' => 'Bearer '.$limited['plain']])->assertNotFound();
    $this->getJson('/api/v1/items/'.$item->id, ['Authorization' => 'Bearer '.$followsOwner['plain']])->assertOk();
});

it('allows product inheritance for reads while keeping writes in the selected layer', function (): void {
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'inherits_from_parent' => true]);
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id,
        'role' => RoleEnum::Member, 'max_visibility' => VisibilityEnum::Internal]);
    $this->actingAs($principal->user);

    $parentSource = Source::factory()->create(['organisation_id' => $organisation->id]);
    $parent = Item::factory()->create(['source_id' => $parentSource->id, 'visibility' => VisibilityEnum::Internal]);
    $productSource = Source::factory()->create(['organisation_id' => $organisation->id, 'company_id' => $company->id, 'product_id' => $product->id]);
    $local = Item::factory()->create(['source_id' => $productSource->id, 'company_id' => $company->id, 'product_id' => $product->id,
        'visibility' => VisibilityEnum::Internal]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $product->id);

    expect(Item::query()->withinPerimeter($perimeter)->pluck('id')->all())->toEqualCanonicalizing([$parent->id, $local->id]);
    expect(app(BrainPerimeterQueryService::class)->restrict(Item::query(), $perimeter, BrainResourceRegistryService::WRITE)
        ->pluck('id')->all())->toBe([$local->id]);
});

it('requires current unrestricted authority to read aggregate source reports', function (): void {
    $principal = Principal::factory()->create();
    $organisationId = $principal->organisation_id;
    $ownerGrant = ['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $organisationId,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted];
    $unrestricted = createBrainGrant($ownerGrant);
    $issued = app(CreateApiKeyAction::class)->execute($principal, 'Source reporter', ScopeTypeEnum::Organisation, $organisationId,
        RoleEnum::Owner, VisibilityEnum::Restricted);
    Source::factory()->create(['organisation_id' => $organisationId, 'path' => 'allowed',
        'last_sync_report' => ['skipped' => [['path' => 'outside/internal-name.md', 'reason' => 'unsupported']]]]);

    $headers = ['Authorization' => 'Bearer '.$issued['plain']];
    $this->getJson('/api/v1/health/brain', $headers)->assertOk()->assertJsonPath('skipped_file_count', 1)->assertSee('internal-name.md');

    app(BrainGrantGovernanceService::class)->provision(fn () => app(WriteResourceGrantAction::class)
        ->revoke($unrestricted->publicId, $organisationId, 'narrow-source-access'));
    createBrainGrant([...$ownerGrant, 'path_prefixes' => ['allowed']]);

    $this->getJson('/api/v1/health/brain', $headers)->assertOk()->assertExactJson([
        'issues' => [], 'counts' => [], 'error_count' => 0, 'warning_count' => 0, 'skipped_file_count' => null,
    ]);
});

it('shares only permitted company content into other scopes of the same organisation', function (ScopeTypeEnum $scope): void {
    $organisation = Organisation::factory()->create();
    $origin = Company::factory()->for($organisation)->create();
    $recipient = Company::factory()->client()->for($organisation)->create();
    $product = Product::factory()->for($recipient)->create(['inherits_from_parent' => true]);
    $scopeId = $scope === ScopeTypeEnum::Company ? $recipient->id : $product->id;
    $principal = Principal::factory()->for($organisation)->create();
    createBrainGrant([
        'principal_id' => $principal->id, 'scope_type' => $scope, 'scope_id' => $scopeId,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal, 'path_prefixes' => ['handbook'],
    ]);
    $this->actingAs($principal->user);

    app(ResetLegacySourceSharingAction::class)->execute();
    $originColumns = ['organisation_id' => $organisation->id, 'company_id' => $origin->id, 'product_id' => null];
    $shared = Source::factory()->github()->shared()->create([...$originColumns, 'scope_type' => ScopeTypeEnum::Company]);
    $unshared = Source::factory()->github()->create([...$originColumns, 'scope_type' => ScopeTypeEnum::Company]);
    $foreignCompany = Company::factory()->create();
    $foreignShared = Source::factory()->github()->shared()->create([
        'organisation_id' => $foreignCompany->organisation_id, 'company_id' => $foreignCompany->id, 'scope_type' => ScopeTypeEnum::Company,
    ]);

    $visible = Item::factory()->create([...$originColumns, 'source_id' => $shared->id, 'path' => 'handbook/guide.md', 'visibility' => VisibilityEnum::Internal]);
    Item::factory()->create([...$originColumns, 'source_id' => $shared->id, 'path' => 'handbook/private.md', 'visibility' => VisibilityEnum::Restricted]);
    Item::factory()->create([...$originColumns, 'source_id' => $shared->id, 'path' => 'private/internal.md', 'visibility' => VisibilityEnum::Internal]);
    $hidden = Item::factory()->create([...$originColumns, 'source_id' => $unshared->id, 'path' => 'handbook/unshared.md', 'visibility' => VisibilityEnum::Internal]);
    Item::factory()->create(['source_id' => $foreignShared->id, 'company_id' => $foreignCompany->id, 'path' => 'handbook/foreign.md', 'visibility' => VisibilityEnum::Internal]);

    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, $scope, $scopeId);
    $queries = app(BrainPerimeterQueryService::class);
    expect(Item::query()->withinPerimeter($perimeter)->pluck('id')->all())->toBe([$visible->id])
        ->and($queries->restrict(Item::query(), $perimeter, BrainResourceRegistryService::WRITE)->exists())->toBeFalse()
        ->and($queries->restrict(Item::query(), $perimeter, BrainResourceRegistryService::EXPORT)->exists())->toBeFalse()
        ->and($queries->restrict(Source::query(), $perimeter)->exists())->toBeFalse();

    $sources = app(BrainSourcesService::class);
    expect($sources->canView($shared, $perimeter))->toBeTrue()
        ->and($sources->canView($unshared, $perimeter))->toBeFalse()
        ->and(array_column($sources->list($perimeter), 'id'))->toBe([$shared->id]);

    ItemSection::factory()->create(['item_id' => $visible->id, 'heading' => 'Shared handbook', 'body' => 'A shared onboarding checklist']);
    $vault = VaultVersion::factory()->for($organisation)->create(['sequence' => 1]);
    app(PublishVaultSnapshotAction::class)->writeRevisions($vault, [$visible->id, $hidden->id]);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'Shared reader', $scope, $scopeId, RoleEnum::Owner, VisibilityEnum::Internal, pathPrefixes: ['handbook'],
    );
    $headers = ['Authorization' => 'Bearer '.$issued['plain']];
    $this->getJson('/api/v1/items/'.$visible->id, $headers)->assertOk();
    $this->getJson('/api/v1/items/'.$visible->id.'?as_of='.$vault->label, $headers)->assertOk();
    $this->getJson('/api/v1/items/'.$hidden->id, $headers)->assertNotFound();
    $search = $this->getJson('/api/v1/search?'.http_build_query([
        'scope' => $scopeId, 'q' => 'checklist', 'mode' => 'keyword',
    ]), $headers);
    $search->assertOk()->assertJsonPath('results.0.id', $visible->id);

    if ($scope === ScopeTypeEnum::Product) {
        createBrainGrant(['principal_id' => $principal->id, 'role' => RoleEnum::Owner], isOwner: true);
        $ownerKey = app(CreateApiKeyAction::class)->execute(
            $principal, 'Organisation search', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted,
        );
        $productSearch = '/api/v1/search?'.http_build_query([
            'scope' => $organisation->id, 'q' => 'checklist', 'product_id' => $product->id, 'mode' => 'keyword',
        ]);
        $ownerHeaders = ['Authorization' => 'Bearer '.$ownerKey['plain']];
        $this->getJson($productSearch, $ownerHeaders)->assertOk()->assertJsonPath('results.0.id', $visible->id);

        $product->update(['inherits_from_parent' => false]);
        $this->getJson($productSearch, $ownerHeaders)->assertOk()->assertJsonPath('results', []);
        $this->getJson('/api/v1/items/'.$visible->id, $headers)->assertNotFound();
        $this->getJson('/api/v1/items/'.$visible->id.'?as_of='.$vault->label, $headers)->assertNotFound();
        $product->update(['inherits_from_parent' => true]);
    }

    Setting::query()->where(ResetLegacySourceSharingAction::marker())->delete();
    $this->getJson('/api/v1/items/'.$visible->id, $headers)->assertNotFound();
    Setting::query()->create([...ResetLegacySourceSharingAction::marker(), 'value' => true]);

    $shared->update(['is_shared' => false]);
    $this->getJson('/api/v1/items/'.$visible->id.'?as_of='.$vault->label, $headers)->assertNotFound();
})->with([ScopeTypeEnum::Company, ScopeTypeEnum::Product]);
