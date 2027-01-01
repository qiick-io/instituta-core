<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\RevokeApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\ActivityLogQueryService;
use App\Services\BrainRequestScopeService;
use App\Services\PrincipalLifecycleService;

it('isolates overlapping company and product slugs across organisations', function (): void {
    $orgA = Organisation::factory()->create(['slug' => 'acme', 'name' => 'Acme A']);
    $orgB = Organisation::factory()->create(['slug' => 'beta', 'name' => 'Beta B']);

    $companyA = Company::factory()->client()->create([
        'organisation_id' => $orgA->id,
        'slug' => 'client',
        'name' => 'Client A',
    ]);
    $companyB = Company::factory()->client()->create([
        'organisation_id' => $orgB->id,
        'slug' => 'client',
        'name' => 'Client B',
    ]);

    $productA = Product::factory()->create([
        'company_id' => $companyA->id,
        'slug' => 'app',
        'name' => 'App A',
    ]);
    $productB = Product::factory()->create([
        'company_id' => $companyB->id,
        'slug' => 'app',
        'name' => 'App B',
    ]);

    $sourceA = Source::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
    ]);
    $sourceB = Source::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
    ]);

    $itemA = Item::factory()->create([
        'organisation_id' => $orgA->id,
        'company_id' => $companyA->id,
        'product_id' => $productA->id,
        'source_id' => $sourceA->id,
        'title' => 'Secret A',
        'visibility' => VisibilityEnum::Internal,
        'area' => 'rules',
        'path' => 'rules/a.md',
    ]);
    $itemB = Item::factory()->create([
        'organisation_id' => $orgB->id,
        'company_id' => $companyB->id,
        'product_id' => $productB->id,
        'source_id' => $sourceB->id,
        'title' => 'Secret B',
        'visibility' => VisibilityEnum::Internal,
        'area' => 'rules',
        'path' => 'rules/b.md',
    ]);

    $principalA = Principal::factory()->create(['organisation_id' => $orgA->id]);
    createBrainGrant([
        'principal_id' => $principalA->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $orgA->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $issuer = app(CreateApiKeyAction::class);
    $revoke = app(RevokeApiKeyAction::class);
    $created = $issuer->execute(
        principal: $principalA,
        name: 'owner-a',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $orgA->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    );

    request()->attributes->set('instituta.api_key', $created['key']);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($created['key']->fresh('principal'));

    $visible = Item::query()->withinPerimeter($perimeter)->pluck('id')->all();

    expect($visible)->toContain($itemA->id)
        ->and($visible)->not->toContain($itemB->id)
        ->and(Company::query()->where('slug', 'client')->count())->toBe(2)
        ->and(Product::query()->where('slug', 'app')->count())->toBe(2);
});

it('stops keys when the owning person principal is deactivated', function (): void {
    $org = Organisation::factory()->create();
    $person = Principal::factory()->create(['organisation_id' => $org->id]);
    $agent = Principal::factory()->agent()->create([
        'organisation_id' => $org->id,
        'owner_principal_id' => $person->id,
    ]);

    createBrainGrant([
        'principal_id' => $person->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    createBrainGrant([
        'principal_id' => $agent->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);

    $issuer = app(CreateApiKeyAction::class);
    $revoke = app(RevokeApiKeyAction::class);
    $personKey = $issuer->execute(
        principal: $person,
        name: 'person',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Owner,
        maxVisibility: VisibilityEnum::Restricted,
    )['key'];
    $agentKey = $issuer->execute(
        principal: $agent,
        name: 'agent',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Member,
        maxVisibility: VisibilityEnum::Internal,
    )['key'];

    app(PrincipalLifecycleService::class)->deactivate($person);

    expect($person->fresh()->deactivated_at)->not->toBeNull()
        ->and($agent->fresh()->deactivated_at)->not->toBeNull()
        ->and($personKey->refresh()->revoked_at)->not->toBeNull()
        ->and($personKey->revocation_reason)->toBe('system')
        ->and($personKey->revoked_by)->toBeNull()
        ->and($agentKey->refresh()->revoked_at)->not->toBeNull()
        ->and($agentKey->revocation_reason)->toBe('system')
        ->and($agentKey->revoked_by)->toBeNull();

    expect(fn () => app(BrainRequestScopeService::class)->fromApiKey($personKey->fresh('principal')))
        ->toThrow(InvalidArgumentException::class);
});

it('creates lists and revokes keys via artisan', function (): void {
    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $this->artisan('instituta:key:create', [
        'principal' => $principal->id,
        '--name' => 'cli',
        '--scope-type' => 'organisation',
        '--scope-id' => $org->id,
        '--role' => 'owner',
        '--max-visibility' => 'restricted',
    ])->assertSuccessful();

    $keyId = $principal->apiKeys()->value('id');
    expect($keyId)->not->toBeNull();

    $this->artisan('instituta:key:list', ['principal' => $principal->id])->assertFailed();

    $credential = app(CreateApiKeyAction::class)->execute($principal, 'CLI reader', ScopeTypeEnum::Organisation, $org->id, RoleEnum::Owner, VisibilityEnum::Restricted);
    putenv('INSTITUTA_API_KEY='.$credential['plain']);
    try {
        $this->artisan('instituta:key:list', ['principal' => $principal->id])->assertSuccessful();
    } finally {
        putenv('INSTITUTA_API_KEY');
    }

    $this->artisan('instituta:key:revoke', ['key' => $keyId])
        ->assertSuccessful();

    $key = $principal->apiKeys()->findOrFail($keyId);
    $entry = Activity::query()->where('log_name', 'api-keys')->where('event', 'revoked')->where('subject_id', $key->id)->sole();

    expect($key->revoked_at)->not->toBeNull()
        ->and($key->revoked_by)->toBeNull()
        ->and($key->revocation_reason)->toBe('system')
        ->and($entry->causer)->toBeNull()
        ->and($entry->properties->get('actor_kind'))->toBe('unattended');
});

it('rejects a malformed key ID without querying the database', function (): void {
    $this->expectsDatabaseQueryCount(0);

    $this->artisan('instituta:key:revoke', ['key' => 'invalid-key-id'])
        ->expectsOutput('API key not found.')
        ->assertFailed();
});

it('refuses brain:write ability on issue for guest principals', function (): void {
    $org = Organisation::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => $org->id]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $org->id,
        'role' => RoleEnum::Guest,
        'max_visibility' => VisibilityEnum::Public,
    ]);

    expect(fn () => app(CreateApiKeyAction::class)->execute(
        principal: $principal,
        name: 'bad',
        scopeType: ScopeTypeEnum::Organisation,
        scopeId: $org->id,
        role: RoleEnum::Guest,
        maxVisibility: VisibilityEnum::Public,
        scopes: ['brain:write'],
    ))->toThrow(InvalidArgumentException::class, 'Guest keys cannot hold brain:write.');
});

it('resolves an owner organisation from the qualifying principal only', function (): void {
    $limitedOrganisation = Organisation::factory()->create();
    $ownerOrganisation = Organisation::factory()->create();
    $user = User::factory()->create();

    $limitedPrincipal = Principal::factory()->create([
        'organisation_id' => $limitedOrganisation->id,
        'user_id' => $user->id,
    ]);
    createBrainGrant([
        'principal_id' => $limitedPrincipal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $limitedOrganisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
        'areas' => ['rules'],
    ]);

    $ownerPrincipal = Principal::factory()->create([
        'organisation_id' => $ownerOrganisation->id,
        'user_id' => $user->id,
    ]);
    createBrainGrant([
        'principal_id' => $ownerPrincipal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $ownerOrganisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    $this->actingAs($user);
    expect(app(ActivityLogQueryService::class)->organisationIdForOwner($user))
        ->toBe($ownerOrganisation->id);
});
