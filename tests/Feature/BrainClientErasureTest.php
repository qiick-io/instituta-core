<?php

declare(strict_types=1);

use App\Actions\ReconcileNativeSourcesAction;
use App\Actions\RefreshClientTypeGroupsAction;
use App\Actions\RollUpBrainUsageAction;
use App\Brain\Enums\PrincipalTypeEnum;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\GapTriageOutcomeEnum;
use App\Enums\OffboardingStatusEnum;
use App\Models\AgentSession;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\GapTriage;
use App\Models\Item;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Notifications\ProposalOpenedNotification;
use App\Notifications\SyncFinishedNotification;
use App\Services\BrainRequestScopeService;
use App\Services\ClientErasureService;
use App\Services\ClientExportService;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    $this->withoutVite();
});

/**
 * @return array{org: Organisation, user: User}
 */
function clientErasureOwnerContext(): array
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

    return compact('org', 'user');
}

it('erases client A content and keys without touching client B or own company', function (): void {
    ['org' => $org, 'user' => $user] = clientErasureOwnerContext();

    $clientA = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'slug' => 'erase-a',
    ]);
    $clientB = Company::factory()->client()->create([
        'organisation_id' => $org->id,
        'slug' => 'erase-b',
    ]);
    $own = Company::factory()->own()->create([
        'organisation_id' => $org->id,
        'slug' => 'erase-own',
    ]);

    Storage::fake('local');
    $organisationPrefix = 'organisations/'.$org->id.'/';
    Storage::disk('local')->put($organisationPrefix.'logos/companies/a.png', 'logo');
    Storage::disk('local')->put($organisationPrefix.'logos/products/a.png', 'logo');
    Storage::disk('local')->put($organisationPrefix.'logos/companies/b.png', 'logo');
    $clientA->forceFill(['logo_path' => 'logos/companies/a.png'])->save();
    $clientB->forceFill(['logo_path' => 'logos/companies/b.png'])->save();

    $productA = Product::factory()->create(['company_id' => $clientA->id, 'logo_path' => 'logos/products/a.png']);
    $productB = Product::factory()->create(['company_id' => $clientB->id]);
    $productOwn = Product::factory()->create(['company_id' => $own->id]);
    $reconcile = app(ReconcileNativeSourcesAction::class);
    $reconcile->execute();
    $this->assertDatabaseHas('sources', ['company_id' => $clientA->id, 'product_id' => $productA->id, 'provider' => 'native']);

    $sourceA = Source::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $clientA->id,
        'product_id' => $productA->id,
    ]);
    $sourceB = Source::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $clientB->id,
        'product_id' => $productB->id,
    ]);
    $sourceOwn = Source::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $own->id,
        'product_id' => $productOwn->id,
    ]);

    Item::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $clientA->id,
        'product_id' => $productA->id,
        'source_id' => $sourceA->id,
        'title' => 'A only',
        'path' => 'rules/a.md',
        'stable_key' => 'rules/a',
    ]);
    Item::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $clientB->id,
        'product_id' => $productB->id,
        'source_id' => $sourceB->id,
        'title' => 'B only',
        'path' => 'rules/b.md',
        'stable_key' => 'rules/b',
    ]);
    Item::factory()->create([
        'organisation_id' => $org->id,
        'company_id' => $own->id,
        'product_id' => $productOwn->id,
        'source_id' => $sourceOwn->id,
        'title' => 'Own only',
        'path' => 'rules/own.md',
        'stable_key' => 'rules/own',
    ]);

    $agent = Principal::factory()->create([
        'organisation_id' => $org->id,
        'type' => PrincipalTypeEnum::Agent,
        'user_id' => null,
    ]);
    createBrainGrant([
        'principal_id' => $agent->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientA->id,
        'role' => RoleEnum::Member,
        'max_visibility' => VisibilityEnum::Internal,
    ]);
    $keyA = ApiKey::factory()->create([
        'owner_principal_id' => $agent->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientA->id,
        'revoked_at' => null,
    ]);
    $keyB = ApiKey::factory()->create([
        'owner_principal_id' => $agent->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientB->id,
        'revoked_at' => null,
    ]);

    $vault = VaultVersion::factory()->create(['organisation_id' => $org->id]);
    AgentSession::factory()->create([
        'api_key_id' => $keyA->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientA->id,
        'vault_version_id' => $vault->id,
        'invalidated_at' => null,
    ]);
    ContractCall::factory()->create([
        'api_key_id' => $keyA->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientA->id,
        'organisation_id' => $org->id,
        'company_id' => $clientA->id,
        'product_id' => $productA->id,
        'tool_or_endpoint' => 'list',
    ]);
    ContractCall::factory()->create([
        'api_key_id' => $keyB->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $clientB->id,
        'organisation_id' => $org->id,
        'company_id' => $clientB->id,
        'product_id' => $productB->id,
        'tool_or_endpoint' => 'list',
    ]);

    $itemA = Item::query()->where('title', 'A only')->sole();
    $itemB = Item::query()->where('title', 'B only')->sole();
    // An organisation-wide key can read both clients in one call.
    $wideCall = ContractCall::factory()->create([
        'principal_id' => null, 'organisation_id' => $org->id, 'scope_id' => $org->id, 'tool_or_endpoint' => 'instituta_context',
        'client_type' => 'claude', 'target_product_id' => $productA->id, 'sections' => [$itemA->id => ['a'], $itemB->id => ['b']],
    ]);
    app(RollUpBrainUsageAction::class)->execute();
    app(RefreshClientTypeGroupsAction::class)->execute();
    $this->assertDatabaseCount('brain_client_type_groups', 1);
    $this->assertDatabaseHas('brain_call_days', ['product_id' => $productA->id, 'company_id' => $clientA->id]);

    $this->actingAs($user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($user->principals()->sole(), ScopeTypeEnum::Organisation, $org->id);
    $export = app(ClientExportService::class)->export($clientA, $perimeter);
    $request = $export['request'];

    $this->actingAs($user)
        ->post(route('clients.export.erase', [$clientA, $request]))
        ->assertRedirect(route('clients.index'));

    Storage::disk('local')->assertExists($export['path'].'/index.json');
    $this->travel(8)->days();
    $this->artisan('instituta:prune-client-exports')->assertSuccessful();
    Storage::disk('local')->assertMissing($export['path'].'/index.json');

    $this->assertDatabaseMissing('brain_call_days', ['company_id' => $clientA->id]);
    $this->assertDatabaseMissing('brain_item_days', ['item_id' => $itemA->id]);
    $this->assertDatabaseHas('brain_item_days', ['item_id' => $itemB->id]);
    // Its totals are gone, so it must not approve a client label either.
    expect($wideCall->refresh()->target_product_id)->toBeNull()
        ->and($wideCall->client_type)->toBeNull();
    $this->assertDatabaseEmpty('brain_client_type_groups');
    // A later run cannot bring the erased totals back, even for calls it had not counted yet.
    app(RollUpBrainUsageAction::class)->execute();
    $this->assertDatabaseMissing('brain_call_days', ['product_id' => $productA->id]);

    $reconcile->execute();
    $this->assertDatabaseMissing('sources', ['company_id' => $clientA->id]);
    $this->assertDatabaseHas('sources', ['company_id' => $clientB->id, 'product_id' => $productB->id, 'provider' => 'native']);
    $this->postJson(route('clients.products.store', $clientA), ['name' => 'New product', 'slug' => 'new-product'])->assertForbidden();

    $request->refresh();
    expect($request->status)->toBe(OffboardingStatusEnum::Erased)
        ->and($request->erased_at)->not->toBeNull()
        ->and(Item::query()->where('title', 'A only')->exists())->toBeFalse()
        ->and(Item::query()->where('title', 'B only')->exists())->toBeTrue()
        ->and(Item::query()->where('title', 'Own only')->exists())->toBeTrue()
        ->and(Source::query()->whereKey($sourceA->id)->exists())->toBeFalse()
        ->and(Source::query()->whereKey($sourceB->id)->exists())->toBeTrue()
        ->and(ContractCall::query()->where('company_id', $clientA->id)->exists())->toBeFalse()
        ->and(ContractCall::query()->where('company_id', $clientB->id)->exists())->toBeTrue()
        ->and($clientA->fresh()?->logo_path)->toBeNull()
        ->and($productA->fresh()?->logo_path)->toBeNull()
        ->and($clientB->fresh()?->logo_path)->toBe('logos/companies/b.png');

    Storage::disk('local')->assertMissing($organisationPrefix.'logos/companies/a.png');
    Storage::disk('local')->assertMissing($organisationPrefix.'logos/products/a.png');
    Storage::disk('local')->assertExists($organisationPrefix.'logos/companies/b.png');

    $keyA->refresh();
    $keyB->refresh();
    expect($keyA->revoked_at)->not->toBeNull()
        ->and($keyA->revoked_by)->toBe($user->id)
        ->and($keyA->revocation_reason)->toBe('admin')
        ->and($keyB->revoked_at)->toBeNull();

    $agent->refresh();
    expect($agent->deactivated_at)->toBeNull();

    $otherExport = app(ClientExportService::class)->export($clientB, $perimeter, storage_path('framework/testing/exports/erase-b'));
    $this->artisan('instituta:erase', ['offboarding' => $otherExport['request']->id])->assertSuccessful();

    expect(Item::query()->where('title', 'B only')->exists())->toBeFalse()
        ->and(Item::query()->where('title', 'Own only')->exists())->toBeTrue();
});

it('attributes a descendant key revoked by client offboarding to the administrator', function (): void {
    Storage::fake('local');
    ['org' => $org, 'user' => $user] = clientErasureOwnerContext();
    $client = Company::factory()->for($org)->client()->create();
    $otherClient = Company::factory()->for($org)->client()->create();
    $agent = Principal::factory()->agent()->create([
        'organisation_id' => $org->id,
        'owner_principal_id' => $user->principals()->sole()->id,
    ]);
    $descendant = Principal::factory()->agent()->create([
        'organisation_id' => $org->id,
        'owner_principal_id' => $agent->id,
    ]);
    foreach ([[$agent, $client], [$descendant, $otherClient]] as [$owner, $company]) {
        createBrainGrant([
            'principal_id' => $owner->id,
            'scope_type' => ScopeTypeEnum::Company,
            'scope_id' => $company->id,
            'role' => RoleEnum::Member,
            'max_visibility' => VisibilityEnum::Internal,
        ]);
    }
    $key = ApiKey::factory()->create([
        'owner_principal_id' => $descendant->id,
        'scope_type' => ScopeTypeEnum::Company,
        'scope_id' => $otherClient->id,
    ]);

    $this->actingAs($user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($user->principals()->sole(), ScopeTypeEnum::Organisation, $org->id);
    $export = app(ClientExportService::class)->export($client, $perimeter);
    $this->post(route('clients.export.erase', [$client, $export['request']]))->assertRedirect(route('clients.index'));

    expect($descendant->refresh()->deactivated_at)->not->toBeNull()
        ->and($key->refresh()->revoked_at)->not->toBeNull()
        ->and($key->revocation_reason)->toBe('admin')
        ->and($key->revoked_by)->toBe($user->id);
});

it('erases the gap reports about the client and keeps the others', function (): void {
    Storage::fake('local');
    ['org' => $org, 'user' => $user] = clientErasureOwnerContext();
    $principal = $user->principals()->sole();
    $client = Company::factory()->for($org)->client()->create();
    $product = Product::factory()->for($client)->create();
    $entry = function (string $title, array $scope) use ($org): array {
        $item = Item::factory()->for(Source::factory()->create(['organisation_id' => $org->id, ...$scope]))->create(['organisation_id' => $org->id, 'title' => $title, ...$scope]);

        return ['item' => $item->id, 'stable_key' => $item->stable_key, 'path' => $item->path, 'title' => $title, 'anchor' => null];
    };
    $clientEntry = $entry('Client contract', ['company_id' => $client->id, 'product_id' => $product->id]);
    $ownEntry = $entry('House rule', []);
    $report = fn (string $summary, array $attributes = []): GapReport => GapReport::query()->create([
        'organisation_id' => $org->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $org->id, 'kind' => GapReportKindEnum::Contradiction,
        'status' => GapReportStatusEnum::Open, 'summary' => $summary, 'reported_by_principal_id' => $principal->id, ...$attributes,
    ]);
    $ofCompany = $report('The client has no notice period', ['scope_type' => ScopeTypeEnum::Company, 'scope_id' => $client->id, 'company_id' => $client->id]);
    $report('The shop has no refund rule', ['scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id, 'company_id' => $client->id, 'product_id' => $product->id]);
    $report('The contract contradicts the house rule', ['related' => [$ownEntry, $clientEntry]]);
    $kept = [$report('The house rule is unclear', ['related' => [$ownEntry]])->id, $report('No rule on holidays')->id];
    (new GapTriage)->forceFill([
        'organisation_id' => $org->id, 'gap_report_id' => $ofCompany->id, 'outcome' => GapTriageOutcomeEnum::Unanswered, 'missing' => 'The client never said.', 'principal_id' => $principal->id,
    ])->save();

    $this->actingAs($user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $org->id);
    app(ClientErasureService::class)->erase(app(ClientExportService::class)->export($client, $perimeter)['request'], $user);

    expect(GapReport::query()->pluck('id')->all())->toEqualCanonicalizing($kept);
    $this->assertDatabaseEmpty('gap_triages');
});

it('forbids erase outside owner perimeter and before export', function (): void {
    ['org' => $org, 'user' => $user] = clientErasureOwnerContext();

    $client = Company::factory()->client()->create([
        'organisation_id' => $org->id,
    ]);
    $pending = OffboardingRequest::factory()->create([
        'company_id' => $client->id,
        'status' => OffboardingStatusEnum::Pending,
        'export_path' => null,
    ]);

    expect(fn () => app(ClientErasureService::class)->erase($pending))
        ->toThrow(InvalidArgumentException::class);

    $this->actingAs($user)
        ->post(route('clients.export.erase', [$client, $pending]))
        ->assertStatus(422);

    $foreignOrg = Organisation::factory()->create();
    $foreignClient = Company::factory()->client()->create([
        'organisation_id' => $foreignOrg->id,
    ]);
    $foreignExport = OffboardingRequest::factory()->create([
        'company_id' => $foreignClient->id,
        'status' => OffboardingStatusEnum::Exported,
        'export_path' => storage_path('framework/testing/foreign-erase'),
    ]);

    $this->actingAs($user)
        ->post(route('clients.export.erase', [$foreignClient, $foreignExport]))
        ->assertForbidden();
});

it('deletes the notifications about records that an erasure removes', function (): void {
    ['org' => $org, 'user' => $user] = clientErasureOwnerContext();
    $client = Company::factory()->client()->create(['organisation_id' => $org->id]);
    $kept = Source::factory()->create(['organisation_id' => $org->id, 'name' => 'Handbook']);
    $source = Source::factory()->create(['organisation_id' => $org->id, 'company_id' => $client->id, 'name' => 'Secret client']);
    $proposal = Proposal::factory()->create(['organisation_id' => $org->id, 'company_id' => $client->id, 'source_id' => $source->id, 'title' => 'Secret plan']);
    foreach ([new SyncFinishedNotification($kept, 1), new SyncFinishedNotification($source, 1), new ProposalOpenedNotification($proposal)] as $notification) {
        $user->notifyNow($notification);
    }

    $this->actingAs($user);
    $perimeter = app(BrainRequestScopeService::class)->forScope($user->principals()->sole(), ScopeTypeEnum::Organisation, $org->id);
    app(ClientErasureService::class)->erase(app(ClientExportService::class)->export($client, $perimeter)['request'], $user);

    expect($user->notifications()->get()->pluck('data.source_id')->all())->toBe([$kept->id]);
});
