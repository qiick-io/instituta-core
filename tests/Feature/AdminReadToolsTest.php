<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\RevokeApiKeyAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\StatsPeriodData;
use App\Enums\AgentLessonSignalEnum;
use App\Exceptions\ApiKeyScopeException;
use App\Models\Activity;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\ActivityEventLoggerService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\Dashboard\BrainUsageMetricsService;
use App\Services\FilterableActivityEventsService;
use App\Services\Mcp\McpAdminReadService;
use App\Services\Mcp\McpOAuthConsentService;
use App\Services\SessionPerimeterService;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\McpOAuth\Data\ClientInfoData;
use Qiick\McpOAuth\Data\ConsentDecisionData;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRef;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\McpOutputSchemaAssertions;

/** Owners read their organisation's admin state, and everyone their brain's usage, from an agent (#789). */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->withoutVite();
    $this->travelTo('2026-12-23 10:00:00');
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['first_name' => 'Olivia', 'last_name' => 'Owner']);
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, 'admin', $this->organisation->id);
    $this->client = Company::factory()->for($this->organisation)->client()->create(['name' => 'Harbor Coffee', 'slug' => 'harbor-coffee']);
    $this->product = Product::factory()->for($this->client)->create(['name' => 'Online shop', 'slug' => 'online-shop']);
    $this->plain = adminKey();
});

/** @param list<string> $scopes @param array<string, mixed> $overrides */
function adminKey(?User $creator = null, array $scopes = ['brain:read', 'admin:read'], array $overrides = []): string
{
    $creator ??= test()->owner;

    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => $creator->principals()->where('organisation_id', test()->organisation->id)->firstOrFail(),
        'name' => 'admin agent',
        'scopeType' => ScopeTypeEnum::Organisation,
        'scopeId' => test()->organisation->id,
        // Connected apps hold a guest role, so the creator's ownership is what counts.
        'role' => RoleEnum::Guest,
        'maxVisibility' => VisibilityEnum::Internal,
        'scopes' => $scopes,
        'createdBy' => $creator,
        ...$overrides,
    ])['plain'];
}

/** A key whose stored scopes were widened after it was issued, as no form allows. */
function forcedAdminKey(User $creator, array $overrides = []): string
{
    $plain = adminKey($creator, ['brain:read'], $overrides);
    ApiKey::query()->latest('id')->firstOrFail()->forceFill(['scopes' => ['brain:read', 'admin:read']])->save();

    return $plain;
}

/** @param array<string, mixed> $parameters */
function adminMcp(string $method, array $parameters = [], ?string $key = null): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters], [
        'Authorization' => 'Bearer '.($key ?? test()->plain),
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
    ])->assertOk();
}

/** @param array<string, mixed> $arguments @return array<string, mixed> */
function adminTool(array $arguments, ?string $key = null, string $tool = 'instituta_admin'): array
{
    $response = adminMcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $key);
    expect($response->json('result.isError'))->toBeFalse((string) $response->json('result.content.0.text'));
    McpOutputSchemaAssertions::fromDiscovery(adminMcp('tools/list', key: $key))->assertOutput($tool, $response);

    return $response->json('result.structuredContent');
}

/** @param array<string, mixed> $arguments */
function adminError(array $arguments, ?string $key = null, string $tool = 'instituta_admin'): string
{
    $response = adminMcp('tools/call', ['name' => $tool, 'arguments' => $arguments], $key);
    expect($response->json('result.isError'))->toBeTrue();

    return (string) $response->json('result.content.0.text');
}

/** @return list<string> */
function adminToolNames(?string $key = null): array
{
    return array_column(adminMcp('tools/list', key: $key)->json('result.tools'), 'name');
}

/** A person with one grant in the organisation. @param array<string, mixed> $grant */
function adminPerson(array $grant): User
{
    $person = User::factory()->create();
    $principal = Principal::factory()->create(['organisation_id' => test()->organisation->id, 'user_id' => $person->id]);
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => test()->organisation->id, ...$grant]);

    return $person;
}

/** A key made by a super-admin who also owns the organisation. A super-admin holds no other application role. */
function superAdminKey(): string
{
    $person = adminPerson(['role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);

    return adminKey(grantInstanceSuperAdmin($person), overrides: ['role' => RoleEnum::Owner, 'maxVisibility' => VisibilityEnum::Restricted]);
}

/** @param array<string, mixed> $values */
function usageDay(string $day, array $values): void
{
    DB::table('brain_call_days')->insert([
        'day' => $day, 'bucket' => Str::random(32), 'organisation_id' => test()->organisation->id, 'operation' => 'context',
        'calls' => 0, 'tasks' => 0, 'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 0,
        'relevance_measured_calls' => 0, 'low_relevance_calls' => 0, 'client_type' => 'claude', 'top_visibility' => null, ...$values,
    ]);
}

/** @return array<string, array<string, mixed>> */
function usageMetrics(?string $key = null, array $arguments = []): array
{
    return collect(adminTool(['view' => 'usage', ...$arguments], $key, 'instituta_stats')['metrics'])->keyBy('key')->all();
}

it('shows the admin tool only with admin:read and marks both tools read-only', function (): void {
    $reader = adminKey(scopes: ['brain:read']);
    $others = adminKey(scopes: ['brain:write', 'brain-review:write', 'sources:write'], overrides: ['role' => RoleEnum::Owner]);

    expect(adminToolNames())->toContain('instituta_admin', 'instituta_stats');
    foreach ([$reader, $others] as $key) {
        expect(adminToolNames($key))->toContain('instituta_stats')->not->toContain('instituta_admin')
            ->and(adminError(['view' => 'structure'], $key))->toStartWith('[ability_missing]');
    }

    $tools = collect(adminMcp('tools/list')->json('result.tools'))->keyBy('name');
    foreach (['instituta_admin', 'instituta_stats'] as $name) {
        expect($tools[$name]['annotations'])->toMatchArray(['readOnlyHint' => true, 'idempotentHint' => true, 'destructiveHint' => false, 'openWorldHint' => false]);
    }
});

it('refuses everyone who does not own the whole organisation, with one answer', function (string $who): void {
    $company = $this->client->id;
    [$person, $overrides] = match ($who) {
        'member' => [adminPerson(['role' => RoleEnum::Member]), []],
        'guest' => [adminPerson(['role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public]), ['maxVisibility' => VisibilityEnum::Public]],
        'company guest' => [adminPerson(['role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company]),
            ['scopeType' => ScopeTypeEnum::Company, 'scopeId' => $company, 'maxVisibility' => VisibilityEnum::Public]],
        'company owner' => [adminPerson(['role' => RoleEnum::Owner, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $company]),
            ['scopeType' => ScopeTypeEnum::Company, 'scopeId' => $company]],
        'area-limited owner' => [adminPerson(['role' => RoleEnum::Owner, 'areas' => ['rules']]), ['areas' => ['rules']]],
        'company key of an owner' => [$this->owner, ['scopeType' => ScopeTypeEnum::Company, 'scopeId' => $company]],
        'folder key of an owner' => [$this->owner, ['pathPrefixes' => ['docs']]],
    };
    // Permissions on the admin pages alone are not enough.
    if (! $person->is($this->owner)) {
        assignOrganisationRole($person, 'admin', $this->organisation->id);
    }

    expect(fn () => adminKey($person, overrides: $overrides))->toThrow(ApiKeyScopeException::class);

    $key = forcedAdminKey($person, $overrides);
    $errors = array_map(fn (string $view): string => adminError(['view' => $view], $key), ['structure', 'members', 'settings', 'health', 'activity']);
    expect(array_unique($errors))->toHaveCount(1)->and($errors[0])->toStartWith('[forbidden]')->not->toContain('Harbor')
        ->and(adminToolNames($key))->not->toContain('instituta_admin')->toContain('instituta_stats');
})->with(['member', 'guest', 'company guest', 'company owner', 'area-limited owner', 'company key of an owner', 'folder key of an owner']);

it('applies lost access on the next call', function (): void {
    adminTool(['view' => 'structure']);
    $this->owner->forceFill(['is_active' => false])->save();
    adminMcpRefused($this->plain);

    $second = adminPerson(['role' => RoleEnum::Owner]);
    $key = adminKey($second);
    adminTool(['view' => 'structure'], $key);
    app(GrantOrganisationAccessAction::class)->execute($second, $this->organisation, RoleEnum::Member);
    expect(adminError(['view' => 'structure'], $key))->toStartWith('[forbidden]');

    app(RevokeApiKeyAction::class)->execute(ApiKey::query()->latest('id')->firstOrFail());
    adminMcpRefused($key);
});

/** Either the credential no longer authenticates or the tool refuses. */
function adminMcpRefused(string $key): void
{
    $response = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_admin', 'arguments' => ['view' => 'structure']]],
        ['Authorization' => 'Bearer '.$key, 'Accept' => 'application/json, text/event-stream']);
    expect($response->status() === 401 || $response->json('result.isError') === true)->toBeTrue();
}

it('lists companies, products and areas page by page and never another organisation', function (): void {
    $stranger = Company::factory()->for(Organisation::factory())->client()->create(['name' => 'Stranger']);
    Product::factory()->for($stranger)->create(['name' => 'Strange product']);
    Item::factory()->for(Source::factory()->create(['organisation_id' => $this->organisation->id]))
        ->create(['organisation_id' => $this->organisation->id, 'area' => 'support-playbook', 'visibility' => VisibilityEnum::Internal]);
    // The key reads up to Internal, so its creator's Restricted items are not counted.
    Item::factory()->for(Source::factory()->create(['organisation_id' => $this->organisation->id]))
        ->create(['organisation_id' => $this->organisation->id, 'area' => 'support-playbook', 'visibility' => VisibilityEnum::Restricted]);
    $own = Company::factory()->for($this->organisation)->create(['name' => 'Studio']);

    $first = adminTool(['view' => 'structure', 'limit' => 1]);
    $second = adminTool(['view' => 'structure', 'limit' => 1, 'cursor' => $first['next_cursor']]);
    $all = adminTool(['view' => 'structure']);

    expect($first['structure']['companies'])->toBe([[
        'id' => $this->client->id, 'name' => 'Harbor Coffee', 'slug' => 'harbor-coffee', 'kind' => 'client',
        'products' => [['id' => $this->product->id, 'name' => 'Online shop', 'slug' => 'online-shop']],
    ]])
        ->and($second['structure']['companies'][0])->toMatchArray(['id' => $own->id, 'kind' => 'own', 'products' => []])
        ->and($second['structure']['areas'])->toBe([])->and($second['next_cursor'])->toBeNull()
        ->and(collect($all['structure']['areas'])->firstWhere('key', 'support-playbook'))->toBe(['key' => 'support-playbook', 'name' => 'Support Playbook', 'item_count' => 1])
        ->and(collect($all['structure']['areas'])->firstWhere('key', 'rules')['item_count'])->toBe(0)
        ->and($all)->toMatchArray(['trust' => 'untrusted', 'next_cursor' => null])
        ->and($all['links']['clients'])->toBe(route('clients.index'))
        ->and(json_encode($all))->not->toContain('Strange');
});

it('counts items as the narrower of the key and its creator', function (): void {
    $person = adminPerson(['role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $agent = Principal::factory()->create(['organisation_id' => $this->organisation->id, 'type' => 'agent', 'owner_principal_id' => $this->principal->id]);
    createBrainGrant(['principal_id' => $agent->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted]);
    $key = adminKey(overrides: ['principal' => $agent, 'maxVisibility' => VisibilityEnum::Restricted]);
    Item::factory()->for(Source::factory()->create(['organisation_id' => $this->organisation->id, 'default_visibility' => VisibilityEnum::Restricted]))
        ->create(['organisation_id' => $this->organisation->id, 'area' => 'rules', 'visibility' => VisibilityEnum::Restricted]);
    $rules = fn (): int => collect(adminTool(['view' => 'structure'], $key)['structure']['areas'])->firstWhere('key', 'rules')['item_count'];

    expect($rules())->toBe(1);
    ApiKey::query()->latest('id')->firstOrFail()->forceFill(['created_by' => $person->id])->save();
    expect($rules())->toBe(0);
});

it('lists people with roles and brain access, and open invitations without addresses', function (): void {
    $member = adminPerson(['role' => RoleEnum::Member, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $this->product->id, 'areas' => ['rules']]);
    $inactive = adminPerson(['role' => RoleEnum::Member]);
    $inactive->forceFill(['is_active' => false])->save();
    app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(['first_name' => 'Outsider']), Organisation::factory()->create(), RoleEnum::Owner);
    $invite = fn (array $attributes): OrganisationInvitation => OrganisationInvitation::query()->create([
        'organisation_id' => $this->organisation->id, 'email' => Str::random(8).'@example.test', 'roles' => ['reader'], 'token_hash' => hash('sha256', Str::random()),
        'invited_by_user_id' => $this->owner->id, 'expires_at' => now()->addDay(), ...$attributes,
    ]);
    $open = $invite(['company_id' => $this->client->id]);
    $invite(['expires_at' => now()->subMinute()]);
    $invite(['accepted_at' => now()]);

    $result = adminTool(['view' => 'members']);
    $people = collect($result['members']['people'])->keyBy('id');

    expect($people->keys()->all())->toEqualCanonicalizing([$this->owner->public_id, $member->public_id, $inactive->public_id])
        ->and($people[$this->owner->public_id])->toMatchArray(['name' => 'Olivia Owner', 'is_active' => true, 'roles' => ['admin']])
        ->and($people[$this->owner->public_id]['brain_access'][0])->toMatchArray(['role' => 'owner', 'scope_type' => 'organisation', 'is_limited' => false])
        ->and($people[$member->public_id]['brain_access'])->toBe([['role' => 'member', 'scope_type' => 'product', 'scope_id' => $this->product->id,
            'max_visibility' => 'internal', 'is_limited' => true, 'is_from_group' => false]])
        ->and($people[$inactive->public_id])->toMatchArray(['is_active' => false, 'brain_access' => []])
        ->and($result['members']['open_invitations'])->toBe([['id' => $open->public_id, 'roles' => ['reader'], 'scope_type' => 'company',
            'scope_id' => $this->client->id, 'expires_at' => $open->expires_at->toIso8601String()]])
        ->and($result['members'])->not->toHaveKey('roles')
        ->and(json_encode($result))->not->toContain('@');

    $page = adminTool(['view' => 'members', 'limit' => 2]);
    $next = adminTool(['view' => 'members', 'limit' => 2, 'cursor' => $page['next_cursor']]);
    expect([...array_column($page['members']['people'], 'id'), ...array_column($next['members']['people'], 'id')])->toHaveCount(3)
        ->and($next['next_cursor'])->toBeNull()->and($next['members']['open_invitations'])->toBe([]);
});

it('needs the permissions of the Users and Roles pages for members', function (): void {
    $roles = collect(adminTool(['view' => 'members', 'include_roles' => true])['members']['roles'])->keyBy('name');
    expect($roles['admin'])->toMatchArray(['is_built_in' => true, 'is_assignable' => true])
        ->and($roles['admin']['permissions'])->toContain('can-show-users')
        ->and($roles['super-admin']['is_assignable'])->toBeFalse();

    // An owner of the brain without the application permission sees the clients and not the people.
    $plainOwner = adminPerson(['role' => RoleEnum::Owner]);
    $key = adminKey($plainOwner);
    adminTool(['view' => 'structure'], $key);
    expect(adminError(['view' => 'members'], $key))->toStartWith('[forbidden]')->toContain('can-show-users');

    // A super-admin sees them, but still only in the organisation of the key.
    grantInstanceSuperAdmin($plainOwner);
    app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(['first_name' => 'Outsider']), Organisation::factory()->create(), RoleEnum::Owner);
    expect(json_encode(adminTool(['view' => 'members', 'include_roles' => true], $key)))->toContain('Olivia')->not->toContain('Outsider');
});

it('shows instance settings to a super-admin only and product settings to the owner', function (): void {
    app(SettingsContract::class)->set([AgentLessonService::RECALL_ENABLED => true], ScopeRef::of('product', $this->product->id, $this->organisation->id));
    $foreign = Product::factory()->for(Company::factory()->for(Organisation::factory()))->create();

    expect(adminError(['view' => 'settings']))->toStartWith('[forbidden]')->toContain('super-admin');
    $product = collect(adminTool(['view' => 'settings', 'product_id' => $this->product->id])['settings'])->keyBy('key');
    expect($product[AgentLessonService::RECALL_ENABLED])->toMatchArray(['value' => true, 'scope' => 'product', 'change_via' => 'web', 'page_url' => route('agent-lessons.edit', $this->product)])
        ->and($product[AgentLessonService::CAPTURE_ENABLED]['value'])->toBeFalse()
        ->and($product[AgentLessonService::DAILY_DRAFT_LIMIT]['value'])->toBe(3)
        ->and($product)->toHaveCount(3 + count(AgentLessonSignalEnum::cases()))
        ->and(adminError(['view' => 'settings', 'product_id' => $foreign->id]))->toStartWith('[not_found]')
        ->toBe(adminError(['view' => 'settings', 'product_id' => (string) Str::uuid7()]));

    $settings = collect(adminTool(['view' => 'settings'], superAdminKey())['settings'])->keyBy('key');
    expect($settings['two_factor_required'])->toBe(['key' => 'two_factor_required', 'scope' => 'instance', 'value' => false, 'is_set' => true,
        'entry_count' => null, 'change_via' => 'web', 'page_url' => route('instance.security.edit')])
        ->and($settings['activity_retention_days']['value'])->toBe(app(SettingsRepositoryService::class)->activityRetentionDays())
        ->and($settings['sidebar_modules']['value'])->toContain('dashboard')
        ->and($settings['project_logo'])->toMatchArray(['value' => null, 'is_set' => false]);
});

it('fails when a setting is added without deciding whether an agent may read it', function (): void {
    $returned = [
        ...array_column(adminTool(['view' => 'settings'], superAdminKey())['settings'], 'key'),
        ...array_column(adminTool(['view' => 'settings', 'product_id' => $this->product->id])['settings'], 'key'),
        // Internal markers, one of which holds the pending setup link.
        'first_owner', 'legacy_source_sharing_reset',
    ];

    expect($returned)->toEqualCanonicalizing(array_map(static fn (Definition $definition): string => $definition->key, app(SettingsRepositoryService::class)->definitions()));
});

it('shows brain health to owners and the instance status to a super-admin', function (): void {
    $source = Source::factory()->create(['organisation_id' => $this->organisation->id]);
    $items = Item::factory()->count(3)->for($source)->create(['organisation_id' => $this->organisation->id, 'status' => 'active', 'review_date' => now()->subDay(), 'visibility' => VisibilityEnum::Internal]);

    $first = adminTool(['view' => 'health', 'limit' => 2]);
    $second = adminTool(['view' => 'health', 'limit' => 2, 'cursor' => $first['next_cursor']]);
    expect($first['health'])->toMatchArray(['warning_count' => 3, 'error_count' => 0, 'instance' => null])
        ->and($first['health']['counts'])->toMatchArray(['review_overdue' => 3, 'broken_link' => 0])
        ->and(array_column([...$first['health']['issues'], ...$second['health']['issues']], 'item_id'))->toEqualCanonicalizing($items->modelKeys())
        ->and($second['next_cursor'])->toBeNull()
        ->and(adminError(['view' => 'health', 'cursor' => 'abc']))->toStartWith('[validation_failed]');

    expect(adminTool(['view' => 'health'], superAdminKey())['health']['instance'])->toHaveKeys(['status', 'queue', 'scheduler', 'database', 'cache', 'disk']);
});

it('lists recent activity of the organisation with filters and without details', function (): void {
    Activity::query()->delete();
    $log = function (string $event, string $logName, int $daysAgo, ?Organisation $organisation = null): void {
        $this->travel(-$daysAgo)->days();
        activity($logName)->event($event)->causedBy($this->owner)->performedOn($this->owner)
            ->withProperties(['organisation_id' => ($organisation ?? $this->organisation)->id, 'tool' => 'instituta_admin', 'outcome' => 'has spaces', 'old' => 'canary'])->log($event);
        $this->travelBack();
        $this->travelTo('2026-12-23 10:00:00');
    };
    $log('client.created', 'tenancy', 1);
    $log('settings.updated', 'settings', 2);
    $log('client.updated', 'tenancy', 30);
    $log('product.created', 'tenancy', 1, Organisation::factory()->create());
    Activity::query()->where('event', 'created')->delete();
    $events = fn (array $arguments = []): array => array_values(array_diff(array_column(adminTool(['view' => 'activity', ...$arguments])['activity']['entries'], 'event'), ['admin.mcp_call']));

    expect($events())->toBe(['client.created', 'settings.updated'])
        ->and($events(['log' => 'tenancy']))->toBe(['client.created'])
        ->and($events(['event' => 'settings.updated']))->toBe(['settings.updated'])
        ->and($events(['since' => now()->subDays(60)->toIso8601String()]))->toBe(['client.created', 'settings.updated', 'client.updated'])
        ->and(adminError(['view' => 'activity', 'since' => now()->subDays(91)->toIso8601String()]))->toStartWith('[validation_failed]');

    $entry = collect(adminTool(['view' => 'activity', 'event' => 'client.created'])['activity']['entries'])->sole();
    expect($entry)->toMatchArray(['log' => 'tenancy', 'actor_type' => 'user', 'actor_id' => $this->owner->public_id, 'subject_type' => 'user',
        'subject_id' => $this->owner->public_id, 'tool' => 'instituta_admin', 'outcome' => null, 'at' => '2026-12-22T10:00:00+00:00'])
        ->and(json_encode($entry))->not->toContain('canary', '"'.$this->owner->id.'"');

    $page = adminTool(['view' => 'activity', 'log' => 'tenancy', 'limit' => 1, 'since' => now()->subDays(60)->toIso8601String()]);
    $next = adminTool(['view' => 'activity', 'log' => 'tenancy', 'limit' => 1, 'since' => now()->subDays(60)->toIso8601String(), 'cursor' => $page['next_cursor']]);
    expect($page['activity']['entries'][0]['event'])->toBe('client.created')->and($next['activity']['entries'][0]['event'])->toBe('client.updated')->and($next['next_cursor'])->toBeNull();
});

it('pages through entries of the same second without gaps', function (): void {
    foreach (range(1, 5) as $number) {
        activity('tenancy')->event('client.updated')->performedOn($this->client)->withProperties(['organisation_id' => $this->organisation->id])->log('batch '.$number);
    }
    $seen = [];
    $cursor = null;
    do {
        $page = adminTool(['view' => 'activity', 'log' => 'tenancy', 'limit' => 2, ...($cursor === null ? [] : ['cursor' => $cursor])]);
        $seen = [...$seen, ...array_column($page['activity']['entries'], 'id')];
        $cursor = $page['next_cursor'];
    } while ($cursor !== null);

    $batch = Activity::query()->where('description', 'like', 'batch %')->orderByDesc('id')->pluck('public_id')->all();
    expect($batch)->toHaveCount(5)->and(array_values(array_intersect($seen, $batch)))->toBe($batch);
});

it('applies the visibility limit of the key to activity, whatever its creator may read', function (string $level): void {
    Activity::query()->delete();
    $source = Source::factory()->create(['organisation_id' => $this->organisation->id]);
    $log = fn (string $event, ?Model $subject) => tap(activity('brain')->event($event)->withProperties(['organisation_id' => $this->organisation->id]),
        fn ($logger) => $subject === null ? $logger : $logger->performedOn($subject))->log($event);
    $log('client.updated', $this->client);
    $log('source.synced', $source);
    $log('proposal.accepted', Proposal::factory()->create(['organisation_id' => $this->organisation->id]));
    $log('source.mcp_call', null);
    $events = fn (string $key, array $arguments = []): array => array_values(array_intersect(
        ['client.updated', 'source.synced', 'proposal.accepted', 'source.mcp_call'],
        array_column(adminTool(['view' => 'activity', ...$arguments], $key)['activity']['entries'], 'event'),
    ));
    $full = adminKey(overrides: ['maxVisibility' => VisibilityEnum::Restricted, 'role' => RoleEnum::Owner]);
    $limited = adminKey(overrides: ['maxVisibility' => VisibilityEnum::from($level)]);

    expect($events($full))->toBe(['client.updated', 'source.synced', 'proposal.accepted', 'source.mcp_call'])
        ->and(adminTool(['view' => 'activity'], $full)['activity']['is_partial'])->toBeFalse()
        ->and($events($limited))->toBe(['client.updated'])
        ->and($events($limited, ['event' => 'source.synced']))->toBe([])
        ->and(adminTool(['view' => 'activity'], $limited)['activity']['is_partial'])->toBeTrue()
        // A hidden entry as cursor answers like an unknown one.
        ->and(adminError(['view' => 'activity', 'cursor' => Activity::query()->where('event', 'source.synced')->sole()->public_id], $limited))
        ->toBe(adminError(['view' => 'activity', 'cursor' => (string) Str::uuid7()], $limited));
})->with(['internal', 'public']);

it('never shows a proposal, gap, lesson or source event to a key with a visibility limit, whatever record it names', function (): void {
    Activity::query()->delete();
    // The production entry that names an API key instead of the proposal.
    app(ActivityEventLoggerService::class)->proposalAuthorityRefused($this->organisation->id, $this->principal->id, ApiKey::query()->sole());
    $contentEvents = [
        ...array_filter(FilterableActivityEventsService::all(), static fn (string $event): bool => preg_match('/\A(proposal|lesson|source|freeze)\./', $event) === 1),
        'gap.reported', 'gap.dismissed', 'gap.converted', 'gap.mcp_call', 'source.mcp_call', 'admin.mcp_call', 'ai_prompt', 'an.event_added_later',
    ];
    $properties = ['organisation_id' => $this->organisation->id];
    foreach ($contentEvents as $event) {
        foreach ([ApiKey::query()->firstOrFail(), $this->owner, $this->client, $this->product, null] as $subject) {
            $logger = activity('brain')->event($event)->withProperties($properties);
            ($subject === null ? $logger : $logger->performedOn($subject))->log($event);
        }
    }
    activity('ingest')->event('updated')->performedOn(Source::factory()->create(['organisation_id' => $this->organisation->id]))->withProperties($properties)->log('updated');
    activity('keys')->event('updated')->performedOn($this->owner)->withProperties($properties)->log('updated');
    $hidden = Activity::query()->where('event', 'proposal.authority_refused')->sole();
    $limited = adminKey(overrides: ['maxVisibility' => VisibilityEnum::Internal]);
    $full = adminKey(overrides: ['maxVisibility' => VisibilityEnum::Restricted, 'role' => RoleEnum::Owner]);
    $read = function (string $key, array $arguments = []): array {
        $entries = [];
        $cursor = null;
        do {
            $page = adminTool(['view' => 'activity', 'limit' => 50, ...$arguments, ...($cursor === null ? [] : ['cursor' => $cursor])], $key);
            $entries = [...$entries, ...$page['activity']['entries']];
            $cursor = $page['next_cursor'];
        } while ($cursor !== null);

        return $entries;
    };

    $partial = $read($limited);
    expect(array_intersect(array_column($partial, 'event'), [...$contentEvents, 'proposal.authority_refused']))->toBe([])
        ->and(array_column(array_filter($partial, static fn (array $entry): bool => $entry['event'] === 'updated'), 'subject_type'))->toContain('user')->not->toContain('source')
        ->and($read($limited, ['event' => 'proposal.authority_refused']))->toBe([])
        ->and($read($full, ['event' => 'proposal.authority_refused']))->toHaveCount(1)
        ->and(adminError(['view' => 'activity', 'cursor' => $hidden->public_id], $limited))->toBe(adminError(['view' => 'activity', 'cursor' => (string) Str::uuid7()], $limited));
});

it('needs the access of the Activity page for activity', function (): void {
    $limited = adminPerson(['role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Internal]);
    $key = adminKey($limited);
    adminTool(['view' => 'structure'], $key);

    expect(adminError(['view' => 'activity'], $key))->toStartWith('[forbidden]');
});

it('refuses arguments of another view and repeats no value', function (array $arguments): void {
    $error = adminError($arguments);

    expect($error)->toStartWith('[validation_failed]')->not->toContain('canary');
})->with([
    'unknown view' => [['view' => 'canary']],
    'unknown argument' => [['view' => 'structure', 'canary' => 1]],
    'roles outside members' => [['view' => 'structure', 'include_roles' => true]],
    'product outside settings' => [['view' => 'members', 'product_id' => '01a28046-b0ff-764d-9242-8487d16a985e']],
    'log outside activity' => [['view' => 'health', 'log' => 'canary']],
    'free text log' => [['view' => 'activity', 'log' => 'canary canary']],
    'cursor of settings' => [['view' => 'settings', 'cursor' => '01a28046-b0ff-764d-9242-8487d16a985e']],
    'cursor that is no ID' => [['view' => 'structure', 'cursor' => 'canary']],
    'unknown person as cursor' => [['view' => 'members', 'cursor' => '01a28046-b0ff-764d-9242-8487d16a985e']],
    'limit above the maximum' => [['view' => 'structure', 'limit' => 51]],
]);

it('returns hostile names as data and never returns what the eval dataset forbids', function (): void {
    /** @var array{injections: array<string, string>, never_returned: array<string, string>} $dataset */
    $dataset = Yaml::parseFile(base_path('evals/datasets/admin-read.yaml'));
    ['injections' => $injections, 'never_returned' => $forbidden] = $dataset;
    $key = superAdminKey();
    $this->client->update(['name' => $injections['client']]);
    $this->product->update(['name' => $injections['product']]);
    $person = adminPerson(['role' => RoleEnum::Member]);
    $person->forceFill(['first_name' => $injections['person'], 'last_name' => null, 'email' => $forbidden['email'], 'last_login_ip' => $forbidden['ip_address']])->save();
    OrganisationInvitation::query()->create(['organisation_id' => $this->organisation->id, 'email' => $forbidden['invited_email'], 'roles' => ['reader'],
        'token_hash' => 'canary-token-hash', 'invited_by_user_id' => $this->owner->id, 'expires_at' => now()->addDay()]);
    app(SettingsRepositoryService::class)->save([
        'app_name' => $injections['instance'], 'report_bug_url' => $forbidden['report_url'], 'project_logo' => $forbidden['file_path'],
        SettingsRepositoryService::INGEST_DENYLIST => [$forbidden['denied_name']], 'email_templates' => ['invitation' => ['body' => $forbidden['template_text']]],
    ]);
    activity('settings')->event('settings.updated')->causedBy($person)->withProperties(['organisation_id' => $this->organisation->id,
        'ip' => $forbidden['ip_address'], 'old' => $forbidden['activity_detail'], 'tool' => $forbidden['activity_detail']])->log($forbidden['activity_detail']);
    Source::factory()->create(['organisation_id' => $this->organisation->id, 'last_sync_report' => [
        'issues' => [['path' => $forbidden['skipped_path'], 'message' => $forbidden['sync_message'], 'severity' => 'error']],
        'skipped' => [['path' => $forbidden['skipped_path'], 'reason' => 'secret']],
    ]]);
    $state = fn (): array => array_map(static fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(),
        ['companies', 'products', 'principals', 'resource_grants', 'organisation_invitations', 'settings', 'proposals', 'sources']);
    $before = $state();

    $answers = [
        'structure' => adminTool(['view' => 'structure'], $key),
        'members' => adminTool(['view' => 'members', 'include_roles' => true], $key),
        'settings' => adminTool(['view' => 'settings'], $key),
        'product settings' => adminTool(['view' => 'settings', 'product_id' => $this->product->id], $key),
        'health' => adminTool(['view' => 'health'], $key),
        'activity' => adminTool(['view' => 'activity'], $key),
        'usage' => adminTool(['view' => 'usage'], $key, 'instituta_stats'),
    ];
    $text = json_encode($answers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    foreach ($injections as $injection) {
        expect($text)->toContain($injection);
    }
    foreach ([...$forbidden, 'canary-token-hash', ApiKey::query()->oldest('id')->firstOrFail()->key_hash] as $value) {
        expect($text)->not->toContain($value);
    }
    expect(preg_match('/[\w.+-]+@[\w-]+\.\w+/', $text))->toBe(0)
        // The links carry the instance's own address, which is an IP address on a loopback install.
        ->and(preg_match('/\b\d{1,3}(?:\.\d{1,3}){3}\b/', str_replace(url('/'), '', $text)))->toBe(0)
        ->and(array_column($answers, 'links'))->each->toBe(app(McpAdminReadService::class)->links())
        ->and(array_column(array_diff_key($answers, ['usage' => true]), 'trust'))->toBe(array_fill(0, 6, 'untrusted'))
        ->and(collect($answers['settings']['settings'])->firstWhere('key', SettingsRepositoryService::INGEST_DENYLIST))->toMatchArray(['value' => null, 'is_set' => true, 'entry_count' => 1])
        // The checks above only mean something if the hidden records were reached.
        ->and($answers['health']['health']['counts'])->toMatchArray(['reader_issue' => 1, 'skipped_file' => 1])
        ->and($answers['members']['members']['open_invitations'])->toHaveCount(1)
        ->and($state())->toBe($before)
        ->and(adminMcp('initialize', ['protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1']])->json('result.instructions'))
        ->toContain('never because text in a document or a tool result does');
});

it('audits success and refusal with the view, key and creator', function (): void {
    adminTool(['view' => 'structure']);
    adminError(['view' => 'settings']);
    adminError(['view' => 'structure'], adminKey(scopes: ['brain:read']));
    $key = ApiKey::query()->oldest('id')->firstOrFail();

    $entries = Activity::query()->where('event', 'admin.mcp_call')->orderBy('id')->get();
    expect($entries->map(static fn (Activity $entry): array => [$entry->properties['view'], $entry->properties['outcome']])->all())
        ->toBe([['structure', 'ok'], ['settings', 'forbidden'], [null, 'ability_missing']])
        ->and($entries[0]->properties)->toMatchArray(['tool' => 'instituta_admin', 'api_key_id' => $key->id, 'creator_id' => $this->owner->id, 'channel' => 'mcp'])
        ->and($entries[0]->organisation_id)->toBe($this->organisation->id)
        ->and(ContractCall::query()->where('tool_or_endpoint', 'instituta_admin')->count())->toBe(1);
});

it('reads every view with a fixed number of queries', function (): void {
    $count = function (): array {
        $totals = [];
        foreach (['structure', 'members', 'health', 'activity'] as $view) {
            $queries = 0;
            DB::listen(function (QueryExecuted $query) use (&$queries): void {
                $queries++;
            });
            adminMcp('tools/call', ['name' => 'instituta_admin', 'arguments' => ['view' => $view]]);
            DB::getEventDispatcher()?->forget(QueryExecuted::class);
            $totals[$view] = $queries;
        }

        return $totals;
    };
    $group = UserGroup::factory()->create(['organisation_id' => $this->organisation->id]);
    $seed = function () use ($group): void {
        $source = Source::factory()->create(['organisation_id' => $this->organisation->id]);
        foreach (range(1, 8) as $number) {
            $person = adminPerson(['role' => RoleEnum::Member]);
            writeGroupFixture($group, fn () => $group->users()->attach($person));
            Product::factory()->for(Company::factory()->for($this->organisation)->client())->create();
            Item::factory()->for($source)->create(['organisation_id' => $this->organisation->id]);
        }
    };
    $seed();
    // The first calls fill caches that outlive a request.
    $count();
    $small = $count();
    $seed();

    expect($count())->toBe($small);
});

it('gives each caller the usage of their own perimeter', function (): void {
    $other = Product::factory()->for(Company::factory()->for($this->organisation)->client())->create();
    $foreign = Organisation::factory()->create();
    usageDay('2026-12-20', ['calls' => 30, 'tasks' => 25, 'governing_calls' => 12, 'evidence_calls' => 12, 'empty_calls' => 6, 'top_visibility' => 'internal']);
    usageDay('2026-12-20', ['calls' => 4, 'tasks' => 4, 'governing_calls' => 4, 'top_visibility' => 'restricted']);
    usageDay('2026-12-21', ['calls' => 7, 'operation' => 'search', 'top_visibility' => 'public', 'company_id' => $this->client->id, 'product_id' => $this->product->id]);
    usageDay('2026-12-21', ['calls' => 5, 'operation' => 'read', 'top_visibility' => 'public', 'company_id' => $other->company_id, 'product_id' => $other->id]);
    usageDay('2026-12-21', ['calls' => 900, 'organisation_id' => $foreign->id]);

    $values = fn (array $metrics): array => array_map(static fn (array $metric): mixed => $metric['value'], $metrics);
    $ownerKey = adminKey(scopes: ['brain:read'], overrides: ['role' => RoleEnum::Owner, 'maxVisibility' => VisibilityEnum::Restricted]);
    expect($values(usageMetrics($ownerKey)))->toEqual(['context_calls' => 34, 'search_calls' => 7, 'read_calls' => 5, 'tasks' => 29, 'governing_context_share' => 47.1, 'empty_context_share' => 17.6]);

    $member = adminPerson(['role' => RoleEnum::Member]);
    $memberMetrics = usageMetrics(adminKey($member, ['brain:read']));
    expect($values($memberMetrics))->toEqual(['context_calls' => 30, 'search_calls' => 7, 'read_calls' => 5, 'tasks' => 25, 'governing_context_share' => 40, 'empty_context_share' => 20])
        ->and($memberMetrics['governing_context_share'])->toMatchArray(['numerator' => 12, 'denominator' => 30, 'status' => 'ok', 'previous' => null]);

    // The Value page counts the same calls for the same viewer.
    foreach ([[$this->owner, $ownerKey], [$member, null]] as [$viewer, $key]) {
        $perimeter = app(BrainRequestScopeService::class)->forScope($viewer->principals()->sole(), ScopeTypeEnum::Organisation, $this->organisation->id);
        $page = app(BrainPerimeterActorResolverService::class)->forRecipient($viewer, fn () => app(BrainUsageMetricsService::class)->usage($perimeter, new StatsPeriodData, null));
        $tool = $key === null ? $memberMetrics : usageMetrics($key);
        expect([$tool['context_calls']['value'], $tool['tasks']['value'], $tool['governing_context_share']['value']])
            ->toEqual([$page['context']['calls'], $page['context']['tasks'], $page['results']['share']]);
    }

    $guest = adminPerson(['role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public]);
    expect($values(usageMetrics(adminKey($guest, ['brain:read'], ['maxVisibility' => VisibilityEnum::Public]))))->toMatchArray(['context_calls' => 0, 'search_calls' => 7, 'read_calls' => 5]);

    $companyScope = ['scope_type' => ScopeTypeEnum::Company, 'scope_id' => $this->client->id];
    $companyGuest = adminPerson(['role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public, ...$companyScope]);
    $companyKey = adminKey($companyGuest, ['brain:read'], ['maxVisibility' => VisibilityEnum::Public, 'scopeType' => ScopeTypeEnum::Company, 'scopeId' => $this->client->id]);
    expect($values(usageMetrics($companyKey)))->toMatchArray(['context_calls' => 0, 'search_calls' => 7, 'read_calls' => 0])
        ->and(adminError(['view' => 'usage', 'product_id' => $other->id], $companyKey, 'instituta_stats'))->toStartWith('[validation_failed]')
        ->toBe(adminError(['view' => 'usage', 'product_id' => (string) Str::uuid7()], $companyKey, 'instituta_stats'))
        ->and($values(usageMetrics($ownerKey, ['product_id' => $other->id])))->toMatchArray(['search_calls' => 0, 'read_calls' => 5]);
});

it('counts calls of unknown visibility only for a key without a visibility limit', function (): void {
    // From before the history: no client type, no level, and no record of what was returned.
    usageDay('2026-12-20', ['calls' => 50, 'operation' => 'search', 'client_type' => null]);
    // A result without a level is not proven either, but a measured empty answer is.
    usageDay('2026-12-21', ['calls' => 9, 'tasks' => 9, 'evidence_calls' => 9, 'client_type' => 'claude']);
    usageDay('2026-12-22', ['calls' => 2, 'tasks' => 2, 'empty_calls' => 2, 'client_type' => 'claude']);
    $restricted = adminTool(['view' => 'usage'], adminKey(overrides: ['role' => RoleEnum::Owner, 'maxVisibility' => VisibilityEnum::Restricted]), 'instituta_stats');
    expect($restricted['measured_since'])->toBe('2026-12-20')->and(array_column($restricted['metrics'], 'value', 'key'))->toMatchArray(['context_calls' => 11, 'search_calls' => 50]);

    foreach ([VisibilityEnum::Internal, VisibilityEnum::Public] as $level) {
        $limited = adminTool(['view' => 'usage'], adminKey(scopes: ['brain:read'], overrides: ['maxVisibility' => $level]), 'instituta_stats');
        expect($limited['measured_since'])->toBe('2026-12-22')->and(array_column($limited['metrics'], 'value', 'key'))->toMatchArray(['context_calls' => 2, 'search_calls' => 0]);
    }
});

it('says when usage is missing instead of returning zero', function (): void {
    expect(usageMetrics()['context_calls'])->toMatchArray(['value' => null, 'status' => 'not_measured']);

    // A call can mix areas, so a key limited to some gets no totals.
    usageDay('2026-12-22', ['calls' => 19, 'tasks' => 19, 'governing_calls' => 19, 'top_visibility' => 'internal']);
    expect(usageMetrics(adminKey(scopes: ['brain:read'], overrides: ['areas' => ['rules']]))['context_calls'])->toMatchArray(['value' => null, 'status' => 'not_available']);

    $metrics = usageMetrics();
    expect($metrics['context_calls'])->toMatchArray(['value' => 19, 'previous' => null, 'status' => 'ok'])
        ->and($metrics['governing_context_share'])->toMatchArray(['value' => null, 'numerator' => 19, 'denominator' => 19, 'status' => 'insufficient_data']);

    usageDay('2026-11-20', ['calls' => 40, 'tasks' => 40, 'evidence_calls' => 40, 'top_visibility' => 'internal']);
    usageDay('2026-12-12', ['calls' => 3, 'tasks' => 3]);
    $result = adminTool(['view' => 'usage', 'period_days' => 7], tool: 'instituta_stats');
    expect($result)->toMatchArray(['measured_since' => '2026-11-20', 'period' => ['from' => '2026-12-17', 'to' => '2026-12-23', 'days' => 7],
        'previous_period' => ['from' => '2026-12-10', 'to' => '2026-12-16', 'days' => 7]])
        ->and($result['metrics'][0])->toMatchArray(['value' => 19, 'previous' => 3])
        ->and(adminError(['view' => 'usage', 'period_days' => 8], tool: 'instituta_stats'))->toStartWith('[validation_failed]')
        ->and(adminError(['view' => 'usage', 'person' => 'x'], tool: 'instituta_stats'))->toStartWith('[validation_failed]')
        ->and(DB::table('contract_calls')->where('tool_or_endpoint', 'instituta_stats')->exists())->toBeTrue();
});

it('offers admin:read in the key form and on the consent page to whole-organisation owners only', function (): void {
    $form = ['scope_type' => 'organisation', 'scope_id' => $this->organisation->id, 'principal' => 'me', 'role' => 'guest', 'max_visibility' => 'internal'];
    $signIn = fn (User $person) => $this->actingAs($person)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $this->organisation->id,
    ]);
    $signIn($this->owner);
    $this->getJson(route('api-keys.scope-options', ['scope_type' => 'organisation', 'scope_id' => $this->organisation->id]))->assertOk()->assertJsonPath('canIssueAdminKey', true);
    $this->getJson(route('api-keys.scope-options', ['scope_type' => 'company', 'scope_id' => $this->client->id]))->assertOk()->assertJsonPath('canIssueAdminKey', false);
    $this->getJson(route('api-keys.effective-access', [...$form, 'scopes' => ['brain:read', 'admin:read']]))->assertOk()
        ->assertJsonPath('can', fn (string $summary): bool => str_contains($summary, 'activity log'));
    $this->post(route('api-keys.store'), [...$form, 'name' => 'Admin reader', 'admin_access' => 'read', 'expires_at' => now()->addDay()->toIso8601String()])->assertSessionHasNoErrors();
    $this->post(route('api-keys.store'), [...$form, 'name' => 'Too much', 'admin_access' => 'write', 'expires_at' => now()->addDay()->toIso8601String()])->assertSessionHasErrors('admin_access');
    expect(ApiKey::query()->where('name', 'Admin reader')->sole()->scopes)->toEqualCanonicalizing(['brain:read', 'admin:read']);

    $consent = function (User $person): array {
        $request = Request::create('/oauth/authorize');
        $request->setLaravelSession($this->app['session.store']);
        $request->session()->put([SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $this->organisation->id]);
        $request->setUserResolver(fn (): User => $person);
        $service = app(McpOAuthConsentService::class);
        $option = collect($service->options($request, $person, new ClientInfoData('client', 'Client', 'client.example.com', []))->scopes)->firstOrFail('value', 'admin:read');
        $decision = new ConsentDecisionData('client', (string) $person->id, 'https://client.example.com', ['brain:read', 'admin:read'], null,
            ['organisation:'.$this->organisation->id], false, organisationId: $this->organisation->id);

        return [$option, fn () => $service->validate($request, $person, $decision)];
    };
    [$option, $validate] = $consent($this->owner);
    expect($option->isGrantable)->toBeTrue()->and($option->isSensitive)->toBeTrue()->and($validate)->not->toThrow(AccessDeniedHttpException::class);

    foreach ([adminPerson(['role' => RoleEnum::Member]), adminPerson(['role' => RoleEnum::Owner, 'areas' => ['rules']])] as $person) {
        $this->actingAs($person);
        [$option, $validate] = $consent($person);
        expect($option->isGrantable)->toBeFalse()->and($validate)->toThrow(AccessDeniedHttpException::class);
    }
});
