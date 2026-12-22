<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Data\PerimeterRequestData;
use Qiick\Access\Resources\PerimeterEvaluatorService;
use Qiick\Access\Resources\PerimeterMissingException;
use Qiick\Access\Resources\ResourceRegistryService;

/**
 * Each named candidate must be an exact same-type subset of brain_perimeter_records
 * with the same policy facts. restrict() must authorize through that candidate, never
 * the multi-type UNION ALL view, and must match the full-view evaluator.
 */
it('registers a same-type candidate for every brain record type with matching policy facts', function (): void {
    $registry = app(ResourceRegistryService::class)->find(BrainResourceRegistryService::RESOURCE);
    expect($registry)->not->toBeNull()
        ->and($registry->candidateTables)->toEqual(app(BrainResourceRegistryService::class)->candidateTables());

    $source = Source::factory()->create();
    Item::factory()->create(['source_id' => $source->id, 'area' => 'policy', 'path' => 'docs/a.md', 'visibility' => VisibilityEnum::Internal]);
    Proposal::factory()->create([
        'organisation_id' => $source->organisation_id,
        'proposed_by_principal_id' => Principal::factory()->create(['organisation_id' => $source->organisation_id])->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $source->organisation_id,
        'source_id' => $source->id,
        'path' => 'docs/a.md',
        'area' => null,
    ]);
    GapReport::query()->create([
        'organisation_id' => $source->organisation_id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $source->organisation_id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Missing handbook',
        'related' => [],
        'reported_by_principal_id' => Principal::factory()->create(['organisation_id' => $source->organisation_id])->id,
    ]);

    foreach (BrainResourceRegistryService::RECORD_TYPES as $recordType) {
        $candidate = app(BrainResourceRegistryService::class)->candidateTable($recordType);
        $fromCandidate = DB::table($candidate)->orderBy('record_key')->get();
        $fromUnion = DB::table('brain_perimeter_records')->where('record_type', $recordType)->orderBy('record_key')->get();

        expect($fromCandidate->count())->toBe($fromUnion->count())
            ->and($fromCandidate->map(fn ($row) => (array) $row)->all())
            ->toEqual($fromUnion->map(fn ($row) => (array) $row)->all());

        // Trust boundary: a candidate must not project another type's rows.
        expect(DB::table($candidate)->where('record_type', '!=', $recordType)->count())->toBe(0);
    }
});

it('rejects an unregistered candidate name at the evaluator boundary', function (): void {
    $principal = Principal::factory()->create();
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $principal->organisation_id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $principal->organisation_id);
    $request = app(BrainPerimeterQueryService::class)->request($perimeter, BrainResourceRegistryService::READ);
    expect($request)->toBeInstanceOf(PerimeterRequestData::class);

    expect(fn () => app(PerimeterEvaluatorService::class)->constraintFor($request, 'not-a-branch'))
        ->toThrow(PerimeterMissingException::class);
});

it('keeps restrict results identical between the full union and each named candidate', function (): void {
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'inherits_from_parent' => true]);
    $foreign = Organisation::factory()->create();

    $owner = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $member = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $guest = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $areaOnly = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $companyMember = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $productMember = Principal::factory()->create(['organisation_id' => $organisation->id]);
    $foreignOwner = Principal::factory()->create(['organisation_id' => $foreign->id]);

    createBrainGrant([
        'principal_id' => $owner->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    createBrainGrant([
        'principal_id' => $member->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    createBrainGrant([
        'principal_id' => $guest->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Guest,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    createBrainGrant([
        'principal_id' => $areaOnly->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
        'areas' => ['policy'],
        'path_prefixes' => ['docs'],
    ]);
    createBrainGrant([
        'principal_id' => $companyMember->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $company->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    createBrainGrant([
        'principal_id' => $productMember->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    createBrainGrant([
        'principal_id' => $foreignOwner->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $foreign->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $orgSource = Source::factory()->create(['organisation_id' => $organisation->id]);
    $productSource = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
    ]);
    $foreignSource = Source::factory()->create(['organisation_id' => $foreign->id]);

    $visiblePolicy = Item::factory()->create([
        'organisation_id' => $organisation->id,
        'source_id' => $orgSource->id,
        'area' => 'policy',
        'path' => 'docs/handbook.md',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $visibleSupport = Item::factory()->create([
        'organisation_id' => $organisation->id,
        'source_id' => $orgSource->id,
        'area' => 'support',
        'path' => 'runbooks/start.md',
        'visibility' => VisibilityEnum::Internal,
    ]);
    $restricted = Item::factory()->create([
        'organisation_id' => $organisation->id,
        'source_id' => $orgSource->id,
        'area' => 'policy',
        'path' => 'docs/secret.md',
        'visibility' => VisibilityEnum::Restricted,
    ]);
    $productItem = Item::factory()->create([
        'organisation_id' => $organisation->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'source_id' => $productSource->id,
        'area' => 'policy',
        'path' => 'docs/product.md',
        'visibility' => VisibilityEnum::Internal,
    ]);
    Item::factory()->create([
        'organisation_id' => $foreign->id,
        'source_id' => $foreignSource->id,
        'area' => 'policy',
        'path' => 'docs/foreign.md',
        'visibility' => VisibilityEnum::Internal,
    ]);

    $proposal = Proposal::factory()->create([
        'organisation_id' => $organisation->id,
        'proposed_by_principal_id' => $owner->id,
        'company_id' => null,
        'product_id' => null,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'source_id' => $orgSource->id,
        'path' => 'docs/handbook.md',
        'area' => 'policy',
    ]);
    $gap = GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'company_id' => null,
        'product_id' => null,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Missing handbook',
        'related' => [],
        'reported_by_principal_id' => $owner->id,
    ]);

    $cases = [
        [$owner, ScopeTypeEnum::Organisation, $organisation->id],
        [$member, ScopeTypeEnum::Organisation, $organisation->id],
        [$guest, ScopeTypeEnum::Organisation, $organisation->id],
        [$areaOnly, ScopeTypeEnum::Organisation, $organisation->id],
        [$companyMember, ScopeTypeEnum::Company, $company->id],
        [$productMember, ScopeTypeEnum::Product, $product->id],
        [$foreignOwner, ScopeTypeEnum::Organisation, $foreign->id],
    ];

    $queries = app(BrainPerimeterQueryService::class);
    $evaluator = app(PerimeterEvaluatorService::class);
    $actions = [
        BrainResourceRegistryService::READ,
        BrainResourceRegistryService::WRITE,
    ];

    /** @var array<string, Builder<Model>> $modelQueries */
    $modelQueries = [
        'items' => Item::query(),
        'proposals' => Proposal::query(),
        'gap_reports' => GapReport::query(),
        'sources' => Source::query(),
        'companies' => Company::query(),
        'products' => Product::query(),
        'organisations' => Organisation::query(),
    ];

    foreach ($cases as [$principal, $scopeType, $scopeId]) {
        $this->actingAs($principal->user);
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, $scopeType, $scopeId);
        expect($perimeter)->not->toBeNull();

        foreach ($actions as $action) {
            $request = $queries->request($perimeter, $action);
            expect($request)->not->toBeNull();

            foreach ($modelQueries as $recordType => $modelQuery) {
                $viaRestrict = $queries->restrict((clone $modelQuery), $perimeter, $action)
                    ->orderBy($modelQuery->getModel()->getQualifiedKeyName())
                    ->pluck('id')
                    ->all();

                $fullKeys = $evaluator->constraintFor($request)->query()->useWritePdo()
                    ->orderBy('record_key')->pluck('record_key')->all();
                $candidateKeys = $evaluator->constraintFor($request, $recordType)->query()->useWritePdo()
                    ->orderBy('record_key')->pluck('record_key')->all();
                $unionFiltered = DB::table('brain_perimeter_records')->where('record_type', $recordType)
                    ->whereIn('record_key', $fullKeys)->orderBy('record_key')->pluck('record_key')->all();

                expect($candidateKeys)->toEqual($unionFiltered);

                $sql = $queries->restrict((clone $modelQuery), $perimeter, $action)->toSql();
                expect($sql)->toContain(app(BrainResourceRegistryService::class)->candidateTable($recordType))
                    ->and($sql)->not->toContain('brain_perimeter_records');

                $fromCandidateRows = DB::table(app(BrainResourceRegistryService::class)->candidateTable($recordType))
                    ->whereIn('record_key', $candidateKeys)
                    ->orderBy('record_id')
                    ->pluck('record_id')
                    ->all();
                expect($viaRestrict)->toEqual($fromCandidateRows);
            }
        }
    }

    $this->actingAs($owner->user);
    $ownerPerimeter = app(BrainRequestScopeService::class)->forScope($owner, ScopeTypeEnum::Organisation, $organisation->id);
    expect($queries->restrict(Item::query(), $ownerPerimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$visiblePolicy->id, $visibleSupport->id, $restricted->id, $productItem->id])
        ->and($queries->restrict(Proposal::query(), $ownerPerimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$proposal->id])
        ->and($queries->restrict(GapReport::query(), $ownerPerimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$gap->id]);

    $this->actingAs($areaOnly->user);
    $areaPerimeter = app(BrainRequestScopeService::class)->forScope($areaOnly, ScopeTypeEnum::Organisation, $organisation->id);
    expect($queries->restrict(Item::query(), $areaPerimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$visiblePolicy->id, $productItem->id])
        ->and($queries->restrict(Proposal::query(), $areaPerimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$proposal->id]);
});

it('proves the same product membership for a scope row as the shared relation', function (): void {
    $company = Company::factory()->create();
    Product::factory()->for($company)->inheriting()->create();
    Product::factory()->for($company)->create(['inherits_from_parent' => false]);
    Product::factory()->create();
    Item::factory()->create(['source_id' => Source::factory()->create(['organisation_id' => $company->organisation_id])->id]);
    $memberships = static fn (string $relation, array $recordTypes): array => DB::table($relation)
        ->where(function ($records) use ($recordTypes): void {
            foreach ($recordTypes as $recordType) {
                $records->orWhere('record_key', 'like', $recordType.':%');
            }
        })->orderBy('record_key')->orderBy('product_id')->get(['record_key', 'organisation_id', 'product_id'])
        ->map(static fn (object $membership): array => (array) $membership)->all();

    // allowsLocation() proposes a row under its organisation, company or product key.
    $locations = ['organisations', 'companies', 'products'];
    $candidate = app(BrainResourceRegistryService::class)->candidateTable('products');
    expect($memberships($candidate, $locations))->toHaveCount(3)
        ->toBe($memberships('brain_perimeter_product_scope', $locations));
});
