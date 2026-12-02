<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\CreateBrainApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\CreateBrainApiKeyData;
use App\Mcp\Resources\InstitutaResolvedProductResource;
use App\Mcp\Servers\HttpBrainServer;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\BrainRequestScopeService;
use App\Services\BrainResolvedService;
use App\Services\SourceSyncService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\File;

/** An agency with brain content at each level. */
function agencyBrainLayers(): array
{
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->client()->create(['organisation_id' => $organisation->id]);
    $product = Product::factory()->create(['company_id' => $company->id, 'inherits_from_parent' => true]);
    $make = function (?string $companyId, ?string $productId, string $path) use ($organisation): Item {
        $source = Source::factory()->create(['organisation_id' => $organisation->id, 'company_id' => $companyId, 'product_id' => $productId]);

        return Item::factory()->create(['source_id' => $source->id, 'organisation_id' => $organisation->id, 'company_id' => $companyId,
            'product_id' => $productId, 'path' => $path, 'resolution_key' => 'rules.'.strtok($path, '/'), 'area' => 'rules', 'visibility' => VisibilityEnum::Internal]);
    };

    return [$organisation, $company, $product,
        $make(null, null, 'org/rules.md'), $make($company->id, null, 'company/rules.md'), $make($company->id, $product->id, 'product/rules.md')];
}

it('lets an organisation member read the complete subtree', function (): void {
    [$organisation, , , $org, $company, $product] = agencyBrainLayers();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'role' => RoleEnum::Member]);
    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);

    expect(Item::query()->withinPerimeter($perimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$org->id, $company->id, $product->id]);
});

it('lets a company member read its company and products', function (): void {
    [$organisation, $companyModel, , , $company, $product] = agencyBrainLayers();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $companyModel->id]);
    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Company, $companyModel->id);

    expect(Item::query()->withinPerimeter($perimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$company->id, $product->id]);
});

it('lets a product member read their product and inherited rules', function (): void {
    [$organisation, , $productModel, $org, $company, $product] = agencyBrainLayers();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $productModel->id]);
    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $productModel->id);

    expect(Item::query()->withinPerimeter($perimeter)->pluck('id')->all())
        ->toEqualCanonicalizing([$org->id, $company->id, $product->id]);
});

it('caps an agent key at its creating owner’s visibility', function (): void {
    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $this->actingAs($principal->user);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $secret = Item::factory()->create(['source_id' => $source->id, 'visibility' => VisibilityEnum::Restricted]);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);
    expect($perimeter->maxVisibility)->toBe(VisibilityEnum::Internal);

    try {
        $issued = app(CreateBrainApiKeyAction::class)->execute($principal, $perimeter, new CreateBrainApiKeyData(
            name: 'agent', role: RoleEnum::Owner, maxVisibility: VisibilityEnum::Restricted, canWrite: false, expiresAt: null,
            agentName: 'Escalated agent', areas: [], pathPrefixes: [],
        ), $principal->user);
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->not->toBeEmpty();

        return;
    }

    $this->getJson('/api/v1/items/'.$secret->id, ['Authorization' => 'Bearer '.$issued['plain']])->assertNotFound();
});

it('a product member never sees another client\'s product through inherited layers', function (): void {
    [$organisation, , $productModel] = agencyBrainLayers();
    $otherClient = Company::factory()->create(['organisation_id' => $organisation->id]);
    Product::factory()->create(['company_id' => $otherClient->id, 'inherits_from_parent' => true]);
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $productModel->id,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $this->actingAs($principal->user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Product, $productModel->id);

    $visible = app(BrainResolvedService::class)->visibleProducts($perimeter)->pluck('id')->all();

    expect($visible)->toBe([$productModel->id]);
});

it('refuses to resolve another client\'s product over REST and MCP', function (): void {
    [$organisation, $company, $productModel] = agencyBrainLayers();
    $otherClient = Company::factory()->create(['organisation_id' => $organisation->id]);
    $otherProduct = Product::factory()->create(['company_id' => $otherClient->id, 'inherits_from_parent' => true]);
    $sibling = Product::factory()->create(['company_id' => $company->id, 'inherits_from_parent' => true]);
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $productModel->id,
        'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $issued = app(CreateApiKeyAction::class)->execute($principal, 'product key', ScopeTypeEnum::Product, $productModel->id,
        RoleEnum::Owner, VisibilityEnum::Restricted);
    $headers = ['Authorization' => 'Bearer '.$issued['plain']];

    $own = $this->getJson('/api/v1/products/'.$productModel->id.'/resolved', $headers)->assertOk()->json('entries');
    expect($own)->toHaveCount(3);
    $this->getJson('/api/v1/products/'.$otherProduct->id.'/resolved', $headers)
        ->assertNotFound()->assertJsonPath('error', 'not_found');
    $this->getJson('/api/v1/products/'.$sibling->id.'/resolved', $headers)->assertNotFound();

    foreach ([$sibling, $otherProduct] as $unavailableProduct) {
        $query = http_build_query(['scope' => $productModel->id, 'product_id' => $unavailableProduct->id, 'q' => 'rules']);
        $this->getJson('/api/v1/context?'.$query, $headers)->assertOk()->assertJsonPath('resolved', [])->assertJsonPath('sections', []);
        $this->getJson('/api/v1/search?'.$query, $headers)->assertOk()->assertJsonPath('results', []);
    }

    request()->attributes->set('instituta.api_key', $issued['key']);
    request()->attributes->set('instituta.perimeter', app(BrainRequestScopeService::class)->fromApiKey($issued['key']));
    HttpBrainServer::resource(InstitutaResolvedProductResource::class, ['product_id' => $otherProduct->id])
        ->assertHasErrors(['[not_found] Product not found.']);
});

it('keeps company products in a company-key export', function (): void {
    [$organisation, $company, $product, , $companyItem, $productItem] = agencyBrainLayers();
    $principal = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company->id], isOwner: true);
    $credential = app(CreateApiKeyAction::class)->execute($principal, 'Client export', ScopeTypeEnum::Company, $company->id,
        RoleEnum::Owner, VisibilityEnum::Restricted);
    $destination = storage_path('framework/testing/company-export-'.uniqid());

    putenv('INSTITUTA_API_KEY='.$credential['plain']);
    try {
        $this->artisan('instituta:export', ['company' => $company->id, '--path' => $destination])->assertSuccessful();
        $manifest = json_decode(File::get($destination.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        $index = json_decode(File::get($destination.'/index.json'), true, flags: JSON_THROW_ON_ERROR);

        expect(array_column($manifest['products'], 'id'))->toBe([$product->id]);
        expect(array_column($index['items'], 'id'))->toEqualCanonicalizing([$companyItem->id, $productItem->id]);
    } finally {
        putenv('INSTITUTA_API_KEY');
        File::deleteDirectory($destination);
    }
});

it('limits local source registration to an instance super-admin and the configured directory', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    [$organisation, , $product] = agencyBrainLayers();
    $productOwner = Principal::factory()->create(['organisation_id' => $organisation->id]);
    createBrainGrant(['principal_id' => $productOwner->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id], isOwner: true);
    $superAdmin = grantInstanceSuperAdmin(User::factory()->create());
    app(GrantOrganisationAccessAction::class)->execute($superAdmin, $organisation, RoleEnum::Owner);
    $organisationOwner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($organisationOwner, $organisation, RoleEnum::Owner);
    $fixture = storage_path('framework/testing/local-registration-'.uniqid());
    File::ensureDirectoryExists($fixture.'/allowed/brain');
    File::ensureDirectoryExists($fixture.'/allowed-sibling');
    symlink($fixture.'/allowed-sibling', $fixture.'/allowed/escaped');
    config(['instituta.ingest.local_source_roots' => [$fixture.'/allowed']]);
    $payload = ['name' => 'Local fixture', 'provider' => 'local', 'local_path' => $fixture.'/allowed/brain',
        'adapter' => 'markdown', 'default_visibility' => 'internal'];

    try {
        $this->actingAs($productOwner->user)->post(route('repositories.store'), $payload)->assertForbidden();
        $this->post(route('repositories.store'), [...$payload, 'provider' => 'git', 'remote_url' => 'file://'.$fixture.'/allowed/brain'])
            ->assertSessionHasErrors('name');
        $this->actingAs($superAdmin)->post(route('repositories.store'), [...$payload, 'local_path' => $fixture.'/allowed/escaped'])->assertSessionHasErrors('name');
        $this->post(route('repositories.store'), [...$payload, 'local_path' => $fixture.'/allowed-sibling'])->assertSessionHasErrors('name');
        $this->post(route('repositories.store'), [...$payload, 'path' => '../../allowed-sibling'])->assertSessionHasErrors('name');
        $this->post(route('repositories.store'), $payload)->assertSessionHasNoErrors();
        $source = Source::query()->where('name', 'Local fixture')->sole();
        expect($source->local_path)->toBe(realpath($fixture.'/allowed/brain'));
        $this->actingAs($organisationOwner)->put(route('repositories.update', $source), $payload)->assertForbidden();

        symlink($fixture.'/allowed-sibling', $fixture.'/allowed/brain/escaped');
        $report = app(SourceSyncService::class)->sync($source);
        expect($report['reason'])->toBe('sync_failed')->and($report['items_upserted'])->toBe(0);
    } finally {
        File::deleteDirectory($fixture);
    }
});
