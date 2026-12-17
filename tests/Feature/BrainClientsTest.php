<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\CompanyKindEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * @return array{org: Organisation, user: User, principal: Principal}
 */
function clientsOwnerContext(): array
{
    $org = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return compact('org', 'user', 'principal');
}

it('lists client companies and links the own company to its products', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $own = Company::factory()->create([
        'organisation_id' => $org->id,
        'kind' => CompanyKindEnum::Own,
        'name' => 'Own Co',
        'slug' => 'own-co',
    ]);
    $ownProduct = Product::factory()->create(['company_id' => $own->id]);

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'name' => 'Acme Client',
        'slug' => 'acme-client',
    ]);
    $product = Product::factory()->create([
        'company_id' => $client->id,
        'name' => 'Portal',
        'slug' => 'portal',
    ]);

    $otherOrg = Organisation::factory()->create();
    Company::factory()->client()->create([
        'organisation_id' => $otherOrg->id,
        'name' => 'Other Client',
        'slug' => 'other-client',
    ]);

    $this->actingAs($user)
        ->get(route('clients.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('brain/clients')
            ->where('is_owner', true)
            ->has('clients', 1)
            ->has('own_companies', 1)
            ->where('own_companies.0.id', $own->id)
            ->where('own_companies.0.name', 'Own Co')
            ->where('own_companies.0.slug', 'own-co')
            ->where('own_companies.0.products.0.id', $ownProduct->id)
            ->where('clients.0.id', $client->id)
            ->where('clients.0.name', 'Acme Client')
            ->where('clients.0.products.0.id', $product->id));
});

it('hides the clients list from non-owners', function (): void {
    $org = Organisation::factory()->create();
    $user = User::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    Company::factory()->client()->create([
        'organisation_id' => $org->id,
    ]);

    $this->actingAs($user)
        ->get(route('clients.index'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('brain/clients')
            ->where('is_owner', false)
            ->where('clients', []));
});

it('redirects client create and edit pages to the index drawer deep links', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'name' => 'Drawer Client',
        'slug' => 'drawer-client',
    ]);

    $this->actingAs($user)
        ->get(route('clients.create'))
        ->assertRedirect(route('clients.index', ['new' => 1]));

    $this->actingAs($user)
        ->get(route('clients.edit', $client))
        ->assertRedirect(route('clients.index', ['edit' => $client->id]));
});

it('creates a client company for organisation owners', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'New Client Co',
            'slug' => 'new-client-co',
        ])
        ->assertRedirect(route('clients.index'));

    $client = Company::query()
        ->where('organisation_id', $org->id)
        ->where('slug', 'new-client-co')
        ->first();

    expect($client)->not->toBeNull()
        ->and($client->name)->toBe('New Client Co')
        ->and($client->kind)->toBe(CompanyKindEnum::Client);

    $this->assertDatabaseHas('activity_log', [
        'event' => 'client.created',
        'subject_id' => $client->id,
    ]);
});

it('rejects client create outside owner perimeter and for non-owners', function (): void {
    $org = Organisation::factory()->create();
    $member = User::factory()->create();
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $member->id,
        'type' => 'person',
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $this->actingAs($member)
        ->post(route('clients.store'), [
            'name' => 'Forbidden',
            'slug' => 'forbidden-client',
        ])
        ->assertForbidden();

    expect(Company::query()->where('slug', 'forbidden-client')->exists())->toBeFalse();
});

it('updates an owned client company and blocks cross-tenant edits', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'name' => 'Before',
        'slug' => 'before-slug',
    ]);

    $otherOrg = Organisation::factory()->create();
    $foreign = Company::factory()->client()->create([
        'organisation_id' => $otherOrg->id,
        'name' => 'Foreign',
        'slug' => 'foreign-client',
    ]);

    $this->actingAs($user)
        ->put(route('clients.update', $client), [
            'name' => 'After Name',
            'slug' => 'after-slug',
        ])
        ->assertRedirect(route('clients.index'));

    $client->refresh();
    expect($client->name)->toBe('After Name')
        ->and($client->slug)->toBe('after-slug');

    $this->actingAs($user)
        ->put(route('clients.update', $foreign), [
            'name' => 'Hijacked',
            'slug' => 'hijacked',
        ])
        ->assertForbidden();

    $foreign->refresh();
    expect($foreign->name)->toBe('Foreign')
        ->and($foreign->slug)->toBe('foreign-client');
});

it('rejects invalid or duplicate client slugs', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'slug' => 'taken-slug',
    ]);

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Bad Slug',
            'slug' => 'Bad Slug!',
        ])
        ->assertSessionHasErrors('slug');

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Slash Path',
            'slug' => 'a/b',
        ])
        ->assertSessionHasErrors('slug');

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Taken',
            'slug' => 'taken-slug',
        ])
        ->assertSessionHasErrors('slug');
});

it('rejects an omitted client slug that derives to a duplicate', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'name' => 'FileGrant',
        'slug' => 'filegrant',
    ]);

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'FileGrant',
            // slug key omitted — prepareForValidation derives filegrant
        ])
        ->assertSessionHasErrors('slug');
});

it('rejects an explicitly null or non-string client slug', function (): void {
    ['user' => $user] = clientsOwnerContext();

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Null Slug',
            'slug' => null,
        ])
        ->assertSessionHasErrors('slug');

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Array Slug',
            'slug' => ['not-a-string'],
        ])
        ->assertSessionHasErrors('slug');
});

it('includes client scopes in the shared shell payload for owners', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'name' => 'Scoped Client',
    ]);
    $product = Product::factory()->create([
        'company_id' => $client->id,
        'name' => 'App',
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('instituta.scopes')
            ->where('instituta.scopes', function ($scopes) use ($client, $product): bool {
                $rows = collect($scopes);

                return $rows->contains(fn ($scope): bool => $scope['scope_type'] === 'company'
                    && $scope['scope_id'] === $client->id
                    && ($scope['kind'] ?? null) === 'client')
                    && $rows->contains(fn ($scope): bool => $scope['scope_type'] === 'product'
                        && $scope['scope_id'] === $product->id
                        && ($scope['kind'] ?? null) === 'client');
            }));
});

it('switches the session perimeter to a client company', function (): void {
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
    ]);

    $this->actingAs($user)
        ->post(route('scope.update'), [
            'scope_type' => 'company',
            'scope_id' => $client->id,
        ])
        ->assertRedirect();

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('instituta.perimeter.scope_type', 'company')
            ->where('instituta.perimeter.scope_id', $client->id));
});

it('stores, replaces and removes a client logo, and refuses svg', function (): void {
    Storage::fake('local');
    ['org' => $org, 'user' => $user] = clientsOwnerContext();

    $this->actingAs($user)
        ->post(route('clients.store'), [
            'name' => 'Logo Co',
            'slug' => 'logo-co',
            'logo' => UploadedFile::fake()->image('logo.png', 64, 64),
        ])
        ->assertRedirect(route('clients.index'));

    $client = Company::query()->where('slug', 'logo-co')->sole();
    $organisationPrefix = 'organisations/'.$org->id.'/';
    $firstLogo = $organisationPrefix.$client->logo_path;
    Storage::disk('local')->assertExists($firstLogo);

    $logoRoute = route('clients.logo', $client);
    $this->get($logoRoute)->assertOk()->assertHeader('Content-Type', 'image/png')
        ->assertStreamedContent(Storage::disk('local')->get($firstLogo));
    $this->getJson('/storage/'.$firstLogo)->assertNotFound();
    $this->actingAs(User::factory()->create())->get($logoRoute)->assertForbidden();

    $this->actingAs($user)
        ->get(route('clients.index'))
        ->assertInertia(fn ($page) => $page->where('clients.0.logo_url', route('clients.logo', $client, absolute: false)));

    $this->actingAs($user)
        ->post(route('clients.update', $client), [
            '_method' => 'put',
            'name' => 'Logo Co',
            'slug' => 'logo-co',
            'logo' => UploadedFile::fake()->image('new.webp', 64, 64),
        ])
        ->assertRedirect(route('clients.index'));

    $client->refresh();
    Storage::disk('local')->assertMissing($firstLogo);
    Storage::disk('local')->assertExists($organisationPrefix.$client->logo_path);

    $this->actingAs($user)
        ->post(route('clients.update', $client), [
            '_method' => 'put',
            'name' => 'Logo Co',
            'slug' => 'logo-co',
            'remove_logo' => '1',
        ])
        ->assertRedirect(route('clients.index'));

    expect($client->fresh()?->logo_path)->toBeNull();
    $this->get($logoRoute)->assertNotFound();

    $this->actingAs($user)
        ->post(route('clients.update', $client), [
            '_method' => 'put',
            'name' => 'Logo Co',
            'slug' => 'logo-co',
            'logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
        ])
        ->assertSessionHasErrors('logo');
});
