<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\BrainRequestScopeService;
use App\Services\GraphRevisionService;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * An owner with one source and two items in its own organisation.
 *
 * @return array{user: User, org: Organisation, principal: Principal, source: Source, item: Item, other: Item}
 */
function graphRevisionSeed(): array
{
    $user = User::factory()->create();
    $org = Organisation::factory()->create();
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
    $source = Source::factory()->create(['organisation_id' => $org->id]);
    $item = Item::factory()->create([
        'organisation_id' => $org->id, 'source_id' => $source->id, 'path' => 'notes/item.md',
        'stable_key' => 'notes/item', 'visibility' => VisibilityEnum::Internal,
    ]);
    $other = Item::factory()->create([
        'organisation_id' => $org->id, 'source_id' => $source->id, 'path' => 'notes/other.md',
        'stable_key' => 'notes/other', 'visibility' => VisibilityEnum::Internal,
    ]);

    return compact('user', 'org', 'principal', 'source', 'item', 'other');
}

function graphCounter(string $organisationId, string $counter): int
{
    return (int) DB::table('organisations')->where('id', $organisationId)->value($counter);
}

function readGraphRevision(User $user, string $scopeId): ?string
{
    return test()->withoutMiddleware(ThrottleRequests::class)->actingAs($user)
        ->getJson(route('graph.revision', ['scope' => $scopeId]))->assertOk()->json('revision');
}

/**
 * One row per triggered table: creates it in the organisation and returns how to find and touch it.
 *
 * @return array<string, Closure(array<string, mixed>): array{0: array<string, mixed>, 1: array<string, mixed>}>
 */
function graphTriggeredRows(): array
{
    $roleRow = static function (string $organisationId): int {
        return (int) DB::table('roles')->insertGetId([
            'organisation_id' => $organisationId,
            'name' => 'graph-revision-'.Str::random(6),
            'guard_name' => 'web',
            'is_system' => false,
            'is_assignable' => true,
            'public_id' => (string) Str::uuid7(),
        ]);
    };

    return [
        'items' => fn (array $seed): array => [['id' => Item::factory()->create([
            'organisation_id' => $seed['org']->id, 'source_id' => $seed['source']->id, 'path' => 'notes/written.md',
        ])->id], ['title' => 'Edited']],
        'item_links' => fn (array $seed): array => [['id' => ItemLink::factory()->create([
            'from_item_id' => $seed['item']->id, 'to_item_id' => $seed['other']->id, 'organisation_id' => $seed['org']->id,
            'target' => $seed['other']->stable_key, 'relation' => 'related',
        ])->id], ['relation' => 'supersedes']],
        'sources' => fn (array $seed): array => [['id' => Source::factory()->create(['organisation_id' => $seed['org']->id])->id], ['updated_at' => now()]],
        'proposals' => fn (array $seed): array => [['id' => Proposal::factory()->create([
            'organisation_id' => $seed['org']->id, 'proposed_by_principal_id' => $seed['principal']->id, 'stable_key' => $seed['item']->stable_key,
        ])->id], ['stable_key' => $seed['other']->stable_key]],
        'gap_reports' => fn (array $seed): array => [['id' => GapReport::query()->create([
            'organisation_id' => $seed['org']->id, 'scope_type' => 'organisation', 'scope_id' => $seed['org']->id,
            'kind' => GapReportKindEnum::Missing, 'status' => GapReportStatusEnum::Open, 'summary' => 'Missing example',
            'reported_by_principal_id' => $seed['principal']->id,
        ])->id], ['status' => GapReportStatusEnum::Dismissed->value]],
        'resource_grants' => function (array $seed): array {
            $principal = Principal::factory()->create(['organisation_id' => $seed['org']->id, 'type' => 'person']);
            createBrainGrant(['principal_id' => $principal->id, 'scope_id' => $seed['org']->id]);

            return [['principal_id' => $principal->id], ['expires_at' => now()->addDay()]];
        },
        'principals' => fn (array $seed): array => [['id' => Principal::factory()->create([
            'organisation_id' => $seed['org']->id, 'type' => 'person',
        ])->id], ['name' => 'Renamed']],
        'user_groups' => fn (array $seed): array => [['id' => UserGroup::factory()->create(['organisation_id' => $seed['org']->id])->id], ['name' => 'Renamed group']],
        'user_group_user' => function (array $seed): array {
            $group = UserGroup::factory()->create(['organisation_id' => $seed['org']->id]);
            DB::table('user_group_user')->insert(['user_group_id' => $group->id, 'user_id' => $seed['user']->id]);

            return [['user_group_id' => $group->id, 'user_id' => $seed['user']->id], ['expires_at' => now()->addDay()]];
        },
        'user_group_role' => function (array $seed) use ($roleRow): array {
            $group = UserGroup::factory()->create(['organisation_id' => $seed['org']->id]);
            $role = $roleRow($seed['org']->id);
            DB::table('user_group_role')->insert(['user_group_id' => $group->id, 'role_id' => $role]);

            return [['user_group_id' => $group->id, 'role_id' => $role], ['updated_at' => now()]];
        },
        'model_has_roles' => function (array $seed) use ($roleRow): array {
            $role = $roleRow($seed['org']->id);
            $row = ['role_id' => $role, 'model_type' => User::class, 'model_id' => $seed['user']->id, 'organisation_id' => $seed['org']->id];
            DB::table('model_has_roles')->insert($row);

            return [$row, ['model_type' => User::class]];
        },
        'companies' => fn (array $seed): array => [['id' => Company::factory()->create(['organisation_id' => $seed['org']->id])->id], ['name' => 'Renamed company']],
        'products' => fn (array $seed): array => [['id' => Product::factory()->create([
            'company_id' => Company::factory()->create(['organisation_id' => $seed['org']->id])->id,
        ])->id], ['name' => 'Renamed product']],
    ];
}

it('lists a row fixture and installs triggers for every triggered table', function (): void {
    expect(array_keys(graphTriggeredRows()))->toEqualCanonicalizing(array_keys(GraphRevisionService::TRIGGERED_TABLES));

    $seed = graphRevisionSeed();
    expect(readGraphRevision($seed['user'], $seed['org']->id))->toBeString();
});

it('bumps its counter in the writing organisation on insert, update and delete', function (string $table): void {
    $seed = graphRevisionSeed();
    $bystander = Organisation::factory()->create();
    [$counter] = GraphRevisionService::TRIGGERED_TABLES[$table];
    $before = graphCounter($seed['org']->id, $counter);

    [$key, $change] = graphTriggeredRows()[$table]($seed);
    $afterInsert = graphCounter($seed['org']->id, $counter);
    expect($afterInsert)->toBeGreaterThan($before);

    // Query-builder writes skip Eloquent events, so only a database trigger can catch them.
    expect(DB::table($table)->where($key)->update($change))->toBeGreaterThan(0);
    $afterUpdate = graphCounter($seed['org']->id, $counter);
    expect($afterUpdate)->toBeGreaterThan($afterInsert);

    expect(DB::table($table)->where($key)->delete())->toBeGreaterThan(0);
    expect(graphCounter($seed['org']->id, $counter))->toBeGreaterThan($afterUpdate)
        ->and(graphCounter($bystander->id, GraphRevisionService::GRAPH_COUNTER))->toBe(0)
        ->and(graphCounter($bystander->id, GraphRevisionService::ACCESS_COUNTER))->toBe(0);
})->with(array_keys(GraphRevisionService::TRIGGERED_TABLES));

it('changes the marker when an open proposal moves between items at the same total', function (): void {
    $this->freezeSecond();
    $seed = graphRevisionSeed();
    $proposal = Proposal::factory()->create([
        'organisation_id' => $seed['org']->id,
        'proposed_by_principal_id' => $seed['principal']->id,
        'stable_key' => $seed['item']->stable_key,
        'status' => ProposalStatusEnum::Open,
    ]);
    $start = readGraphRevision($seed['user'], $seed['org']->id);

    Proposal::query()->whereKey($proposal->id)->toBase()->update(['stable_key' => $seed['other']->stable_key]);

    expect(readGraphRevision($seed['user'], $seed['org']->id))->not->toBe($start);
});

it('changes the marker for access changes, timed grant boundaries and another perimeter', function (): void {
    $seed = graphRevisionSeed();
    $start = readGraphRevision($seed['user'], $seed['org']->id);

    // A grant that ends tomorrow: the marker moves when it is written and again when it ends.
    $colleague = Principal::factory()->create(['organisation_id' => $seed['org']->id, 'type' => 'person']);
    createBrainGrant(['principal_id' => $colleague->id, 'scope_id' => $seed['org']->id]);
    DB::table('resource_grants')->where('principal_id', $colleague->id)->update(['expires_at' => now()->addDay()]);
    $afterGrant = readGraphRevision($seed['user'], $seed['org']->id);
    expect($afterGrant)->not->toBe($start);

    $this->travel(2)->days();
    $afterExpiry = readGraphRevision($seed['user'], $seed['org']->id);
    expect($afterExpiry)->not->toBe($afterGrant);

    // A company scope is another perimeter with its own marker.
    $company = Company::factory()->create(['organisation_id' => $seed['org']->id]);
    $this->actingAs($seed['user'])->post(route('scope.update'), ['scope_type' => 'company', 'scope_id' => $company->id]);
    expect(readGraphRevision($seed['user'], $company->id))->not->toBe($afterExpiry);
});

it('leaves the marker alone when another organisation writes', function (): void {
    $seed = graphRevisionSeed();
    $elsewhere = graphRevisionSeed();
    $start = readGraphRevision($seed['user'], $seed['org']->id);

    $elsewhere['item']->update(['title' => 'Elsewhere']);
    Proposal::factory()->create([
        'organisation_id' => $elsewhere['org']->id,
        'proposed_by_principal_id' => $elsewhere['principal']->id,
        'stable_key' => $elsewhere['item']->stable_key,
    ]);

    expect(readGraphRevision($seed['user'], $seed['org']->id))->toBe($start);
});

it('disables reuse above the readable item limit and without a perimeter', function (): void {
    $seed = graphRevisionSeed();
    $perimeter = app(BrainRequestScopeService::class)->forScope($seed['principal'], ScopeTypeEnum::Organisation, $seed['org']->id);

    expect(app(GraphRevisionService::class)->revision($perimeter, GraphRevisionService::REUSE_ITEM_LIMIT + 1))->toBeNull()
        ->and(app(GraphRevisionService::class)->revision($perimeter, GraphRevisionService::REUSE_ITEM_LIMIT))->toBeString();

    $stranger = User::factory()->create();
    $this->withoutMiddleware(ThrottleRequests::class)->actingAs($stranger)
        ->getJson(route('graph.revision', ['scope' => $seed['org']->id]))->assertNotFound();
});

it('answers the revision check in a fixed number of queries however many items there are', function (): void {
    $seed = graphRevisionSeed();
    readGraphRevision($seed['user'], $seed['org']->id);
    $queries = static function () use ($seed): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        readGraphRevision($seed['user'], $seed['org']->id);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $few = $queries();
    Item::factory()->count(60)->sequence(fn ($sequence): array => ['path' => "notes/many-{$sequence->index}.md"])
        ->create(['organisation_id' => $seed['org']->id, 'source_id' => $seed['source']->id]);

    expect($queries())->toBe($few)->and($few)->toBeLessThanOrEqual(25);
});

it('can reapply the graph revision migration after a rollback', function (): void {
    $seed = graphRevisionSeed();
    $migration = require database_path('migrations/2027_01_02_090000_add_graph_revisions_to_organisations.php');
    $migration->down();
    $migration->up();
    $migration->up();

    $before = graphCounter($seed['org']->id, GraphRevisionService::GRAPH_COUNTER);
    $seed['item']->update(['title' => 'After reapply']);
    expect(graphCounter($seed['org']->id, GraphRevisionService::GRAPH_COUNTER))->toBe($before + 1)
        ->and(readGraphRevision($seed['user'], $seed['org']->id))->toBeString();
});
