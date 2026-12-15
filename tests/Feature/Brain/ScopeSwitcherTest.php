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
use App\Services\SessionPerimeterService;
use Inertia\Testing\AssertableInertia as Assert;

function scopeSwitcherSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Qiick Org']);
    $company = Company::factory()->create([
        'organisation_id' => $org->id,
        'name' => 'Own Co',
    ]);
    $product = Product::factory()->create([
        'company_id' => $company->id,
        'name' => 'Instituta',
    ]);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return compact('user', 'org', 'company', 'product', 'principal');
}

it('shares the session perimeter and visible scopes on authenticated pages', function (): void {
    $seed = scopeSwitcherSeed();

    $this->actingAs($seed['user'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->has('instituta.perimeter')
            ->where('instituta.perimeter.scope_id', $seed['org']->id)
            ->where('instituta.label', 'Qiick Org')
            ->has('instituta.scopes', 3)
            ->where('instituta.scopes.0.scope_type', 'organisation')
            ->where('instituta.scopes.0.label', 'Qiick Org')
            ->where('instituta.scopes.0.logo_url', null)
            ->where('instituta.scopes.1.scope_type', 'company')
            ->where('instituta.scopes.1.label', 'Own Co')
            ->where('instituta.scopes.1.kind', $seed['company']->kind->value)
            ->where('instituta.scopes.1.logo_url', null)
            ->where('instituta.scopes.2.scope_type', 'product')
            ->where('instituta.scopes.2.label', 'Own Co / Instituta')
            ->where('instituta.scopes.2.logo_url', null));
});

it('exposes the company logo URL on company scope rows', function (): void {
    $seed = scopeSwitcherSeed();
    $seed['company']->forceFill([
        'logo_path' => 'logos/companies/own-co.png',
    ])->save();

    $this->actingAs($seed['user'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where(
                'instituta.scopes.1.logo_url',
                route('clients.logo', $seed['company'], absolute: false),
            )
            ->where('instituta.scopes.0.logo_url', null)
            ->where('instituta.scopes.2.logo_url', null));
});

it('keeps organisation and own-company scopes distinct when they share a display name', function (): void {
    $user = User::factory()->create();
    $org = Organisation::factory()->create(['name' => 'Instituta']);
    $company = Company::factory()->create([
        'organisation_id' => $org->id,
        'name' => 'Instituta',
        'kind' => CompanyKindEnum::Own,
    ]);
    $principal = Principal::factory()->create([
        'organisation_id' => $org->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('instituta.scopes', 2)
            ->where('instituta.scopes.0.scope_type', 'organisation')
            ->where('instituta.scopes.0.label', 'Instituta')
            ->where('instituta.scopes.0.kind', null)
            ->where('instituta.scopes.1.scope_type', 'company')
            ->where('instituta.scopes.1.scope_id', $company->id)
            ->where('instituta.scopes.1.label', 'Instituta')
            ->where('instituta.scopes.1.kind', 'own'));
});

it('switches the session scope to a child product', function (): void {
    $seed = scopeSwitcherSeed();

    $this->actingAs($seed['user'])
        ->from(route('dashboard'))
        ->post(route('scope.update'), [
            'scope_type' => 'product',
            'scope_id' => $seed['product']->id,
        ])
        ->assertRedirect(route('dashboard'));

    expect(session(SessionPerimeterService::SESSION_SCOPE_TYPE))->toBe('product')
        ->and(session(SessionPerimeterService::SESSION_SCOPE_ID))->toBe($seed['product']->id);

    $this->actingAs($seed['user'])
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('instituta.perimeter.scope_type', 'product')
            ->where('instituta.perimeter.scope_id', $seed['product']->id)
            ->where('instituta.label', 'Instituta'));
});

it('rejects a scope outside the principal grants', function (): void {
    $seed = scopeSwitcherSeed();
    $foreign = Organisation::factory()->create();

    $this->actingAs($seed['user'])
        ->from(route('dashboard'))
        ->post(route('scope.update'), [
            'scope_type' => 'organisation',
            'scope_id' => $foreign->id,
        ])
        ->assertRedirect(route('dashboard'))
        ->assertSessionHasErrors('scope_id');
});
