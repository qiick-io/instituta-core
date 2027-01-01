<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\RefreshClientTypeGroupsAction;
use App\Brain\Data\PerimeterData;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainCallUsageData;
use App\Data\StatsPeriodData;
use App\Enums\BrainActivityMeasureEnum;
use App\Enums\ClientTypeDisplayEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\OffboardingStatusEnum;
use App\Enums\ProposalMaterialisationStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\OffboardingRequest;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonMetricsService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainResponseRollupService;
use App\Services\BrainUsageTotalsService;
use App\Services\Dashboard\BrainActivityMetricsService;
use App\Services\Dashboard\BrainReviewMetricsService;
use App\Services\Dashboard\BrainUsageMetricsService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\LessonEvidenceFixture;

beforeEach(function (): void {
    $this->travelTo('2026-12-22 10:00:00');
    $this->organisation = Organisation::factory()->create();
    $this->company = Company::factory()->for($this->organisation)->create();
    $this->product = Product::factory()->for($this->company)->create();
    $this->source = Source::factory()->create(['organisation_id' => $this->organisation->id]);
});

/** @param array<string, mixed> $grant */
function valuePerimeter(RoleEnum $role = RoleEnum::Owner, array $grant = []): PerimeterData
{
    $viewer = User::factory()->create();
    test()->actingAs($viewer);
    $principal = app(GrantOrganisationAccessAction::class)->execute($viewer, test()->organisation, $role);
    if ($grant === []) {
        return app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, test()->organisation->id);
    }

    return app(BrainRequestScopeService::class)->fromGrant($principal, createBrainGrant([
        'principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => test()->organisation->id,
        'role' => $role, 'max_visibility' => $role === RoleEnum::Owner ? VisibilityEnum::Restricted : VisibilityEnum::Internal,
        ...$grant,
    ]));
}

/** @param array<string, int|string|null> $row */
function valueCalls(array $row): void
{
    app(BrainUsageTotalsService::class)->addCalls([[
        'day' => '2026-12-22', 'bucket' => Str::random(32), 'organisation_id' => test()->organisation->id, 'company_id' => null, 'product_id' => null,
        'operation' => 'context', 'client_type' => 'claude', 'activity_type' => null, 'top_visibility' => 'internal',
        ...BrainUsageTotalsService::NO_CALLS, ...$row,
    ]]);
}

/** @param array<string, mixed> $attributes */
function valueItem(array $attributes = []): Item
{
    return Item::factory()->create([
        'organisation_id' => test()->organisation->id, 'source_id' => test()->source->id, 'area' => 'rules', 'visibility' => VisibilityEnum::Internal, ...$attributes,
    ]);
}

/** @param array<string, int> $hits */
function valueHits(Item $item, string $day, string $sectionKey, array $hits): void
{
    app(BrainUsageTotalsService::class)->addItems([[
        'item_id' => $item->id, 'day' => $day, 'section_key' => $sectionKey, 'organisation_id' => $item->organisation_id,
        ...BrainUsageTotalsService::NO_ITEM_HITS, ...$hits,
    ]]);
}

function valueActivity(PerimeterData $perimeter, int $days = 7, ?string $productId = null, BrainActivityMeasureEnum $measure = BrainActivityMeasureEnum::Served): array
{
    $service = app(BrainActivityMetricsService::class);

    return $service->activity($perimeter, new StatsPeriodData($days), $productId, $measure);
}

/** @return array<string, mixed> */
function valueUnused(PerimeterData $perimeter, ?string $productId = null): array
{
    $service = app(BrainActivityMetricsService::class);

    return $service->unused($perimeter, $productId);
}

it('shows a client label only for three people, and combines the others so none can be subtracted', function (array $people, array $expected): void {
    $displays = RefreshClientTypeGroupsAction::displays($people);
    ksort($displays);

    expect(array_map(static fn (ClientTypeDisplayEnum $display): string => $display->value, $displays))->toBe($expected);
})->with([
    'the last two are combined' => [['claude' => [1, 2, 3, 4, 5], 'codex' => [1, 2, 3, 4], 'cursor' => [1, 2]], ['claude' => 'own', 'codex' => 'small', 'cursor' => 'small']],
    'two small labels with three people' => [['claude' => [1, 2, 3], 'codex' => [4, 5], 'cursor' => [6]], ['claude' => 'own', 'codex' => 'small', 'cursor' => 'small']],
    'the same two people in both small labels' => [['claude' => [1, 2, 3], 'codex' => [1, 2], 'cursor' => [1, 2]], ['claude' => 'hidden', 'codex' => 'hidden', 'cursor' => 'hidden']],
    'one or two people' => [['claude' => [1, 2], 'codex' => [1]], ['claude' => 'hidden', 'codex' => 'hidden']],
    'large labels only' => [['claude' => [1, 2, 3], 'codex' => [1, 2, 3]], ['claude' => 'own', 'codex' => 'own']],
]);

it('counts an agent as its owner and stores only the decision', function (): void {
    $call = fn (Principal $principal, string $client, string $calledAt = '2026-12-21 10:00:00') => ContractCall::factory()->create([
        'principal_id' => $principal->id, 'organisation_id' => $this->organisation->id, 'scope_id' => $this->organisation->id,
        'tool_or_endpoint' => 'instituta_context', 'client_type' => $client, 'called_at' => $calledAt, 'rolled_up_at' => now(),
    ]);
    $people = Principal::factory()->count(3)->sequence(fn (): array => ['user_id' => User::factory()])->create(['organisation_id' => $this->organisation->id]);
    $people->each(fn (Principal $person) => $call($person, 'claude'));
    // Two people, one of them also through an agent, and one who left this client long ago.
    $agent = Principal::factory()->create(['organisation_id' => $this->organisation->id, 'type' => 'agent', 'user_id' => null, 'owner_principal_id' => $people[0]->id]);
    $call($people[0], 'codex');
    $call($people[1], 'codex');
    $call($agent, 'codex');
    $call($people[2], 'codex', '2026-11-01 10:00:00');

    $this->artisan('instituta:roll-up-brain-stats')->assertSuccessful();

    expect(DB::table('brain_client_type_groups')->pluck('display', 'client_type')->all())->toEqual(['claude' => 'hidden', 'codex' => 'hidden'])
        ->and(Schema::getColumnListing('brain_client_type_groups'))->toEqualCanonicalizing(['organisation_id', 'client_type', 'display', 'day']);

    // The decision is taken once a day.
    $call($people[2], 'codex');
    app(RefreshClientTypeGroupsAction::class)->execute();
    expect(DB::table('brain_client_type_groups')->where('client_type', 'codex')->value('display'))->toBe('hidden');
    $this->travelTo('2026-12-23 01:00:00');
    app(RefreshClientTypeGroupsAction::class)->execute();
    expect(DB::table('brain_client_type_groups')->pluck('display')->all())->toBe(['own', 'own']);
});

it('compares periods only when both were measured and shows a rate from twenty tasks', function (): void {
    $usage = fn (int $days = 7): array => app(BrainUsageMetricsService::class)->usage(valuePerimeter(), new StatsPeriodData($days), null);
    valueCalls(['day' => '2026-12-16', 'calls' => 10, 'tasks' => 19, 'governing_calls' => 5, 'evidence_calls' => 3, 'empty_calls' => 2]);
    valueCalls(['day' => '2026-12-15', 'calls' => 4, 'tasks' => 20, 'governing_calls' => 1, 'evidence_calls' => 3]);
    valueCalls(['operation' => 'search', 'calls' => 6]);

    $first = $usage();
    expect($first['measured_since'])->toBe('2026-12-15')
        ->and($first['context'])->toBe(['calls' => 10, 'previous' => null, 'tasks' => 19])
        ->and($first['results'])->toBe(['governing' => 5, 'evidence' => 3, 'empty' => 2, 'share' => null, 'previous_share' => null])
        ->and(array_column($first['rows']['context'], 'none', 'date'))->toMatchArray(['2026-12-16' => 10, '2026-12-22' => 0])
        ->and(array_column($first['rows']['search'], 'none', 'date')['2026-12-22'])->toBe(6);

    // The previous seven days start on 9 December.
    valueCalls(['day' => '2026-12-09', 'operation' => 'read', 'calls' => 1]);
    valueCalls(['calls' => 1, 'tasks' => 1, 'governing_calls' => 1]);
    $second = $usage();
    expect($second['context']['previous'])->toBe(4)
        ->and($second['results']['share'])->toBe(54.5)
        ->and($second['results']['previous_share'])->toBe(25.0)
        // Days before measuring started are missing, not zero.
        ->and($usage(30)['rows']['context'][0]['date'])->toBe('2026-12-09');
});

it('folds a sixth product into the others without changing the total', function (): void {
    foreach (range(1, 6) as $position) {
        $product = Product::factory()->for($this->company)->create();
        valueCalls(['company_id' => $this->company->id, 'product_id' => $product->id, 'calls' => $position]);
    }

    $usage = app(BrainUsageMetricsService::class)->usage(valuePerimeter(), new StatsPeriodData(7), null);
    $today = array_find($usage['rows']['context'], static fn (array $row): bool => $row['date'] === '2026-12-22');

    expect($usage['series'])->toHaveCount(5)
        ->and($usage['series'][4])->toBe(['key' => 'other', 'label' => null])
        ->and($today['other'])->toBe(3)
        ->and(array_sum(array_diff_key($today, ['date' => ''])))->toBe(21);
});

it('limits call numbers to the visibility, the products and the whole scope of the viewer', function (): void {
    valueCalls(['calls' => 1]);
    valueCalls(['calls' => 10, 'top_visibility' => 'restricted']);
    valueCalls(['calls' => 100, 'top_visibility' => null]);
    // From before the history: nobody knows what it returned.
    valueCalls(['calls' => 1000, 'top_visibility' => null, 'client_type' => null]);
    valueCalls(['calls' => 10000, 'company_id' => $this->company->id, 'product_id' => $this->product->id]);
    $other = Organisation::factory()->create();
    valueCalls(['calls' => 100000, 'organisation_id' => $other->id]);
    $calls = fn (PerimeterData $perimeter, ?string $productId = null): ?int => app(BrainUsageMetricsService::class)
        ->usage($perimeter, new StatsPeriodData(7), $productId)['context']['calls'] ?? null;

    expect($calls(valuePerimeter()))->toBe(11111)
        ->and($calls(valuePerimeter(), $this->product->id))->toBe(10000)
        ->and($calls(valuePerimeter(RoleEnum::Member)))->toBe(10101)
        ->and($calls(valuePerimeter(grant: ['scope_type' => ScopeTypeEnum::Product, 'scope_id' => $this->product->id])))->toBe(10000)
        ->and($calls(valuePerimeter(RoleEnum::Member, ['areas' => ['rules']])))->toBeNull();
});

it('breaks calls down by client only for a viewer of the whole organisation and only for checked labels', function (): void {
    foreach (['claude' => 50, 'codex' => 3, 'cursor' => 2] as $client => $calls) {
        valueCalls(['client_type' => $client, 'calls' => $calls]);
        DB::table('brain_client_type_groups')->insert([
            'organisation_id' => $this->organisation->id, 'client_type' => $client, 'display' => $client === 'claude' ? 'own' : 'small', 'day' => '2026-12-22',
        ]);
    }
    $types = fn (PerimeterData $perimeter, ?string $productId = null): ?array => app(BrainUsageMetricsService::class)
        ->usage($perimeter, new StatsPeriodData(7), $productId)['client_types'];

    expect($types(valuePerimeter()))->toBe([['key' => 'claude', 'calls' => 50], ['key' => 'small', 'calls' => 5]])
        ->and($types(valuePerimeter(), $this->product->id))->toBeNull()
        ->and($types(valuePerimeter(RoleEnum::Member)))->toBeNull();

    valueCalls(['client_type' => 'gemini', 'calls' => 1]);
    expect($types(valuePerimeter()))->toBeNull();
});

it('hides the breakdown when the combination is incomplete in the period or the decision is stale', function (): void {
    foreach (['claude' => 'own', 'codex' => 'small', 'cursor' => 'small'] as $client => $display) {
        DB::table('brain_client_type_groups')->insert([
            'organisation_id' => $this->organisation->id, 'client_type' => $client, 'display' => $display, 'day' => '2026-12-22',
        ]);
    }
    $types = fn (int $days): ?array => app(BrainUsageMetricsService::class)->usage(valuePerimeter(), new StatsPeriodData($days), null)['client_types'];
    valueCalls(['client_type' => 'claude', 'calls' => 9]);
    expect($types(7))->toBe([['key' => 'claude', 'calls' => 9]]);

    // Cursor was used only before this week, so "Small groups" would be Codex alone.
    valueCalls(['client_type' => 'codex', 'calls' => 3]);
    valueCalls(['client_type' => 'cursor', 'calls' => 2, 'day' => '2026-12-10']);
    expect($types(7))->toBeNull()
        ->and($types(14))->toBe([['key' => 'claude', 'calls' => 9], ['key' => 'small', 'calls' => 5]]);

    $this->travelTo('2026-12-23 00:10:00');
    expect($types(14))->toBeNull();
});

it('approves a label only with people whose calls are in the totals', function (): void {
    $people = Principal::factory()->count(3)->sequence(fn (): array => ['user_id' => User::factory()])->create(['organisation_id' => $this->organisation->id]);
    $call = fn (int $person, array $attributes = []) => ContractCall::factory()->create([
        'principal_id' => $people[$person]->id, 'organisation_id' => $this->organisation->id, 'scope_id' => $this->organisation->id,
        'tool_or_endpoint' => 'instituta_get', 'client_type' => 'claude', 'sections' => [], 'called_at' => '2026-12-21 10:00:00', ...$attributes,
    ]);
    $decide = function (): ?string {
        DB::table('brain_client_type_groups')->delete();
        $this->artisan('instituta:roll-up-brain-stats')->assertSuccessful();

        return DB::table('brain_client_type_groups')->value('display');
    };
    $call(0);
    $call(1);
    // Never in the totals: a read that found nothing, and calls for an erased client.
    $call(2, ['sections' => null]);
    $erased = Company::factory()->for($this->organisation)->create();
    OffboardingRequest::factory()->create(['company_id' => $erased->id, 'status' => OffboardingStatusEnum::Erased]);
    $call(2, ['company_id' => $erased->id]);
    $call(2, ['target_product_id' => Product::factory()->for($erased)->create()->id]);
    expect($decide())->toBe('hidden')
        ->and((int) DB::table('brain_call_days')->sum('calls'))->toBe(2);

    $call(2);
    expect($decide())->toBe('own');
});

it('groups heatmap rows in index order for the selected item page', function (): void {
    valueHits(valueItem(['title' => 'Visible usage']), '2026-12-22', '', ['read_hits' => 1]);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = str_replace(['`', '"'], '', $query->sql);
    });
    valueActivity(valuePerimeter());

    $itemDays = array_find($statements, fn (string $sql): bool => str_ends_with($sql, 'group by day, item_id'));
    expect($itemDays)->toContain('from brain_item_days', 'item_id in')
        ->and(array_any($statements, fn (string $sql): bool => str_contains($sql, 'order by total desc, item_id asc limit 200')))->toBeTrue();
});

it('adds up what was served by area, item and section', function (): void {
    $item = valueItem(['title' => 'Refund handling']);
    ItemSection::factory()->for($item)->create(['anchor' => 'window', 'heading' => 'Refund window']);
    $key = BrainCallUsageData::sectionKey($item->id, 'window');
    valueHits($item, '2026-12-08', '', ['search_hits' => 1]);
    valueHits($item, '2026-12-15', $key, ['context_hits' => 4]);
    valueHits($item, '2026-12-20', $key, ['context_hits' => 1, 'read_hits' => 1, 'search_hits' => 9]);
    valueHits($item, '2026-12-22', $key, ['read_hits' => 1]);
    valueHits($item, '2026-12-22', '', ['read_hits' => 1, 'lesson_deliveries' => 2]);
    // Renamed since: its hits stay in the item and it has no heading to show.
    valueHits($item, '2026-12-22', 'old', ['context_hits' => 1]);

    $activity = valueActivity(valuePerimeter());
    $area = $activity['areas'][0];
    expect($activity)->toMatchArray(['measured_since' => '2026-12-08', 'first_measured' => 0, 'items_total' => 1, 'items_shown' => 1])
        ->and($activity['days'])->toBe(['2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22'])
        ->and([$area['area'], $area['total'], (array) $area['counts']])->toBe(['rules', 5, [4 => 2, 6 => 3]])
        ->and([$area['items'][0]['title'], $area['items'][0]['total'], $area['items'][0]['previous']])->toBe(['Refund handling', 5, 4])
        ->and((array) $area['items'][0]['counts'])->toBe([4 => 2, 6 => 3])
        ->and($area['items'][0]['sections'][0]['heading'])->toBe('Refund window')
        ->and((array) $area['items'][0]['sections'][0]['counts'])->toBe([4 => 2, 6 => 1])
        ->and($activity['top_sections'])->toBe([[
            'item_id' => $item->id, 'item' => 'Refund handling', 'heading' => 'Refund window', 'area' => 'rules', 'total' => 3, 'last_used_on' => '2026-12-22',
        ]])
        ->and(valueActivity(valuePerimeter(), measure: BrainActivityMeasureEnum::Search)['areas'][0]['total'])->toBe(9)
        ->and(valueActivity(valuePerimeter(), measure: BrainActivityMeasureEnum::Lessons)['areas'][0]['total'])->toBe(2)
        ->and(valueActivity(valuePerimeter(), 30))->toMatchArray(['first_measured' => 15])
        ->and(valueActivity(valuePerimeter(), 30)['areas'][0]['items'][0]['previous'])->toBeNull();
});

it('leaves no trace of an item the viewer cannot open, from the next request on', function (): void {
    $open = valueItem();
    $hidden = valueItem(['area' => 'finance']);
    valueHits($open, '2026-12-22', '', ['read_hits' => 1]);
    valueHits($hidden, '2026-12-21', '', ['read_hits' => 500]);
    $member = valuePerimeter(RoleEnum::Member);
    expect(valueActivity($member)['areas'])->toHaveCount(2);

    $hidden->forceFill(['visibility' => VisibilityEnum::Restricted])->save();
    $this->app->forgetScopedInstances();

    $activity = valueActivity($member);
    expect(array_column($activity['areas'], 'area'))->toBe(['rules'])
        ->and($activity['items_total'])->toBe(1)
        ->and(json_encode($activity))->not->toContain($hidden->id, 'finance', '500')
        ->and(valueActivity(valuePerimeter())['items_total'])->toBe(2);
});

it('gives a guest the same answer whether or not hidden items were used', function (ScopeTypeEnum $scopeType): void {
    $guest = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($guest, $this->organisation, RoleEnum::Guest);
    $scopeId = $scopeType === ScopeTypeEnum::Organisation ? $this->organisation->id : $this->company->id;
    if ($scopeType === ScopeTypeEnum::Company) {
        createBrainGrant(['principal_id' => $principal->id, 'scope_type' => $scopeType, 'scope_id' => $scopeId, 'role' => RoleEnum::Guest, 'max_visibility' => VisibilityEnum::Public]);
    }
    $this->actingAs($guest);
    $ofCompany = ['company_id' => $this->company->id, 'product_id' => $this->product->id, 'visibility' => VisibilityEnum::Public];
    $answers = function () use ($principal, $scopeType, $scopeId): string {
        $this->app->forgetScopedInstances();
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, $scopeType, $scopeId);

        return json_encode([
            array_map(fn (BrainActivityMeasureEnum $measure): array => [valueActivity($perimeter, 7, null, $measure), valueActivity($perimeter, 30, $this->product->id, $measure)], BrainActivityMeasureEnum::cases()),
            valueUnused($perimeter), valueUnused($perimeter, $this->product->id),
        ], JSON_THROW_ON_ERROR);
    };
    $all = ['context_hits' => 1, 'search_hits' => 1, 'read_hits' => 1, 'lesson_deliveries' => 1];

    // Nothing the guest can open was used yet: hidden use does not even start the clock.
    $nothing = $answers();
    $hidden = valueItem([...$ofCompany, 'visibility' => VisibilityEnum::Restricted]);
    valueHits($hidden, '2026-06-01', '', $all);
    expect($answers())->toBe($nothing);

    $open = valueItem($ofCompany);
    valueHits($open, '2026-12-18', '', $all);
    $withHidden = $answers();
    expect($withHidden)->toContain('"measured_since":"2026-12-18"')->not->toContain('2026-06-01');
    DB::table('brain_item_days')->where('item_id', $hidden->id)->delete();
    expect($answers())->toBe($withHidden);

    // Revoked from the next request on, past days included.
    $revoked = valueItem($ofCompany);
    valueHits($revoked, '2026-08-01', '', $all);
    expect($answers())->toContain('"measured_since":"2026-08-01"');
    $revoked->forceFill(['visibility' => VisibilityEnum::Restricted])->save();
    expect($answers())->toBe($withHidden);
})->with([ScopeTypeEnum::Organisation, ScopeTypeEnum::Company]);

it('finds the first visible use behind more hidden rows than one page', function (): void {
    $hidden = valueItem(['visibility' => VisibilityEnum::Restricted]);
    $row = ['item_id' => $hidden->id, 'day' => '2026-12-01', 'organisation_id' => $this->organisation->id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'read_hits' => 1];
    app(BrainUsageTotalsService::class)->addItems(array_map(static fn (int $key): array => [...$row, 'section_key' => (string) $key], range(1, 2001)));
    $open = valueItem();
    valueHits($open, '2026-12-03', '', ['read_hits' => 1]);

    expect(valueActivity(valuePerimeter(RoleEnum::Member))['measured_since'])->toBe('2026-12-03');
});

it('filters activity by product', function (): void {
    $ofProduct = valueItem(['company_id' => $this->company->id, 'product_id' => $this->product->id]);
    foreach ([$ofProduct, valueItem()] as $item) {
        valueHits($item, '2026-12-22', '', ['read_hits' => 1]);
    }

    expect(valueActivity(valuePerimeter(), productId: $this->product->id)['items_total'])->toBe(1);
});

it('lists unused items only after ninety measured days, and never a new one', function (): void {
    $this->travelTo('2026-09-01 10:00:00');
    [$used, $unused, $usedBefore] = [valueItem(), valueItem(['title' => 'Forgotten']), valueItem(['title' => 'Quiet'])];
    $this->travelTo('2026-12-22 10:00:00');
    valueItem(['title' => 'New']);
    valueItem(['title' => 'Secret', 'visibility' => VisibilityEnum::Restricted])->forceFill(['created_at' => '2026-09-01'])->save();
    $list = fn (): array => valueUnused(valuePerimeter(RoleEnum::Member));

    valueHits($used, '2026-12-01', '', ['search_hits' => 1]);
    expect($list())->toBe(['measured_since' => '2026-12-01', 'total' => 0, 'items' => null]);

    valueHits($usedBefore, '2026-09-22', '', ['read_hits' => 1]);
    expect($list()['total'])->toBe(2)
        ->and(array_column($list()['items'], 'title'))->toBe(['Forgotten', 'Quiet']);
});

it('tells a decided gap from a fixed one', function (): void {
    $gap = fn (array $attributes) => GapReport::query()->forceCreate([
        'summary' => 'private words', 'reported_by_principal_id' => Principal::factory()->create(['organisation_id' => $this->organisation->id])->id,
        'status' => GapReportStatusEnum::Open, 'organisation_id' => $this->organisation->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id,
        'kind' => GapReportKindEnum::Contradiction, 'related' => null, 'question' => 'private words', ...$attributes,
    ]);
    $proposal = fn (array $attributes): string => Proposal::factory()->create(['organisation_id' => $this->organisation->id, 'scope_id' => $this->organisation->id, ...$attributes])->id;
    $gap(['created_at' => '2026-12-22 08:00:00']);
    $gap(['created_at' => '2026-12-20 08:00:00', 'status' => GapReportStatusEnum::Dismissed, 'decided_at' => '2026-12-20 10:00:00']);
    $gap(['created_at' => '2026-12-20 08:00:00', 'status' => GapReportStatusEnum::Answered, 'decided_at' => '2026-12-20 11:00:00']);
    // Its proposal is still open: decided, not fixed.
    $gap(['created_at' => '2026-12-20 08:00:00', 'status' => GapReportStatusEnum::Converted, 'decided_at' => '2026-12-20 12:00:00', 'proposal_id' => $proposal([])]);
    // Found and decided before the period, live in it.
    $gap(['created_at' => '2026-12-01 10:00:00', 'status' => GapReportStatusEnum::Converted, 'decided_at' => '2026-12-02 10:00:00', 'proposal_id' => $proposal([
        'status' => ProposalStatusEnum::Accepted, 'materialisation_status' => ProposalMaterialisationStatusEnum::Merged, 'decided_at' => '2026-12-03', 'merged_at' => '2026-12-21 10:00:00',
    ])]);

    $service = app(BrainReviewMetricsService::class);
    $gaps = $service->gaps(valuePerimeter(), new StatsPeriodData(7), null);
    expect($gaps['open'])->toBe(1)
        ->and(array_column($gaps['kinds'], null, 'kind')['contradiction'])->toBe([
            'kind' => 'contradiction', 'open' => 1, 'found' => 4, 'dismissed' => 1, 'answered' => 1, 'fixed' => 1, 'decision_hours' => 3.0, 'fix_hours' => 480.0,
        ])
        ->and(array_column($gaps['kinds'], null, 'kind')['missing']['decision_hours'])->toBeNull()
        ->and($service->gaps(valuePerimeter(RoleEnum::Member), new StatsPeriodData(7), null))->toBeNull();
});

it('measures the queue and shows a rejection rate from twenty decisions', function (): void {
    $proposal = fn (array $attributes) => Proposal::factory()->create([
        'organisation_id' => $this->organisation->id, 'scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, ...$attributes,
    ]);
    $proposal(['created_at' => '2026-12-17 10:00:00']);
    foreach (range(1, 19) as $position) {
        $proposal(['status' => $position <= 5 ? ProposalStatusEnum::Rejected : ProposalStatusEnum::Accepted, 'created_at' => '2026-12-20 08:00:00', 'decided_at' => '2026-12-20 09:00:00']);
    }
    // No review: not in the denominator.
    $proposal(['status' => ProposalStatusEnum::Accepted, 'publication_method' => 'direct', 'decided_at' => '2026-12-20 09:00:00']);
    $change = fn (): array => app(BrainReviewMetricsService::class)->reviews(valuePerimeter(), new StatsPeriodData(7), null)['kinds'][0];

    expect($change())->toBe([
        'kind' => 'change', 'open' => 1, 'median_age_hours' => 120.0, 'oldest_age_hours' => 120.0,
        'decided' => 19, 'rejected' => 5, 'rejection_rate' => null, 'decision_hours' => 1.0,
    ]);
    $proposal(['status' => ProposalStatusEnum::Accepted, 'created_at' => '2026-12-20 08:00:00', 'decided_at' => '2026-12-20 09:00:00']);
    expect($change()['rejection_rate'])->toBe(25.0)
        ->and(app(BrainReviewMetricsService::class)->reviews(valuePerimeter(RoleEnum::Member), new StatsPeriodData(7), null))->toBeNull();
});

it('gives each lesson one state and counts deliveries from the daily totals', function (): void {
    $lesson = function (array $attributes, array $item = []): Item {
        $lessonItem = valueItem(['company_id' => $this->company->id, 'product_id' => $this->product->id, ...$item]);
        (new AgentLesson)->forceFill([
            'id' => (string) Str::uuid(), 'organisation_id' => $this->organisation->id, 'product_id' => $this->product->id, 'source_id' => $this->source->id,
            'proposal_id' => Proposal::factory()->create(['organisation_id' => $this->organisation->id])->id, 'item_id' => $lessonItem->id,
            'activity_type' => 'support', 'outcome_kind' => 'mistake', 'situation' => 's', 'what_happened' => 'w', 'takeaway' => 't',
            'scope' => ['product_id' => $this->product->id], 'expires_at' => '2027-01-22', ...$attributes,
        ])->save();

        return $lessonItem;
    };
    valueHits($lesson([]), '2026-12-22', '', ['lesson_deliveries' => 3]);
    valueHits($lesson(['outcome_kind' => 'success']), '2026-12-22', '', ['lesson_deliveries' => 2]);
    $lesson(['expires_at' => '2026-12-21']);
    $lesson(['expires_at' => '2026-12-01']);
    $lesson(['expires_at' => '2026-12-21', 'suspended_at' => '2026-12-20']);
    valueHits($lesson([], ['visibility' => VisibilityEnum::Restricted]), '2026-12-22', '', ['lesson_deliveries' => 50]);

    expect(app(BrainReviewMetricsService::class)->lessons(valuePerimeter(RoleEnum::Member), new StatsPeriodData(7), null))->toBe([
        ['activity' => 'support', 'active' => 2, 'expired' => 1, 'suspended' => 1, 'mistake_deliveries' => 3, 'success_deliveries' => 2],
    ]);
});

it('bounds each deferred lesson read while checking live origins and approval cases', function (): void {
    $perimeter = valuePerimeter();
    $source = Source::factory()->create([
        'organisation_id' => $this->organisation->id, 'company_id' => $this->company->id, 'product_id' => $this->product->id,
        'provider' => SourceProviderEnum::Native,
    ]);
    $evidence = LessonEvidenceFixture::create($source, 'tasks/evidence.md');
    $caseEvidence = LessonEvidenceFixture::create($source, 'tasks/case-evidence.md');
    $origin = LessonEvidenceFixture::create($source, 'tasks/origin.md');
    $callScope = ['company_id' => $this->company->id, 'product_id' => $this->product->id, 'activity_type' => 'coding'];
    valueCalls([...$callScope, 'calls' => 33, 'tasks' => 33]);
    valueCalls([...$callScope, 'day' => '2026-12-15', 'calls' => 24, 'tasks' => 24]);
    foreach (range(1, 18) as $position) {
        $isSealed = $position <= 6;
        $hasOrigin = $position > 6 && $position <= 12;
        $item = valueItem([
            'source_id' => $source->id, 'company_id' => $this->company->id, 'product_id' => $this->product->id,
            'path' => "agent-lessons/lesson-{$position}.md",
        ]);
        $lesson = (new AgentLesson)->forceFill([
            'id' => (string) Str::uuid(), 'organisation_id' => $this->organisation->id, 'product_id' => $this->product->id, 'source_id' => $source->id,
            'proposal_id' => Proposal::factory()->create(['organisation_id' => $this->organisation->id])->id, 'item_id' => $item->id,
            'activity_type' => 'coding', 'outcome_kind' => 'mistake', 'situation' => 'Situation', 'what_happened' => 'Outcome', 'takeaway' => 'Takeaway',
            'scope' => ['product_id' => $this->product->id], 'expires_at' => now()->addMonth(), 'approved_at' => now()->subDay(),
            'draft_signal' => $hasOrigin ? 'failed_test' : null, 'evidence' => [$evidence],
            'approval_case_digest' => $isSealed ? hash('sha256', json_encode([$origin['item_id'] => [$caseEvidence]], JSON_THROW_ON_ERROR)) : null,
        ]);
        $lesson->save();
        // Lessons 13 to 18 stay visible after the withdrawal and origin removal below.
        if ($position === 18) {
            $sampleLesson = $lesson;
        }

        if ($isSealed || $hasOrigin) {
            DB::table('agent_lesson_occurrences')->insert([
                'lesson_id' => $lesson->id, 'task_item_id' => $origin['item_id'], 'is_origin' => $hasOrigin, 'is_approval_evidence' => $isSealed,
                'evidence' => $isSealed ? json_encode([$caseEvidence], JSON_THROW_ON_ERROR) : null,
            ]);
        }
    }

    DB::table('agent_lesson_outcomes')->insert([
        'lesson_id' => $sampleLesson->id, 'task_item_id' => $caseEvidence['item_id'], 'outcome' => 'helped', 'delivery' => 'delivered_before',
        'recorded_on' => '2026-12-22', 'reason' => 'Shown on the dashboard',
    ]);
    valueHits(Item::query()->findOrFail($sampleLesson->item_id), '2026-12-22', '', ['lesson_deliveries' => 100]);

    $page = Assert::fromTestResponse($this->get(route('dashboard.value', ['period' => 7]))->assertOk());
    $lessonQueries = 0;
    DB::listen(static function (QueryExecuted $query) use (&$lessonQueries): void {
        if (preg_match('/\b(?:agent_lessons|agent_lesson_occurrences|item_revisions|vault_versions|vault_version_items)\b/', $query->sql) === 1) {
            $lessonQueries++;
        }
    });

    $viewer = auth()->user();
    $metricsService = app(AgentLessonMetricsService::class);
    $assertLessonReads = function (int $count) use ($page, &$lessonQueries, $sampleLesson, $perimeter, $viewer, $metricsService): void {
        $lessonQueries = 0;
        $page->reloadOnly('lessons', fn (Assert $partial) => $partial->where('lessons.0.active', $count));
        expect($lessonQueries)->toBeLessThanOrEqual(30);

        $impactLessons = $metricsService->metrics($perimeter, $viewer, new StatsPeriodData(7), test()->product->id, includeOutcomes: true)['lessons'];
        $row = collect($impactLessons)->firstWhere('lesson_id', $sampleLesson->id);
        expect($row)->not->toBeNull()
            ->and($row['outcome_reports']['helped'] ?? [])->not->toBeEmpty()
            ->and($row['outcome_reports']['helped'][0]['task_stable_key'] ?? null)->not->toBeNull();

        $lessonQueries = 0;
        $page->reloadOnly('lessonImpact', fn (Assert $partial) => $partial->has('lessonImpact.lessons', $count)
            ->where('lessonImpact.current.repeat_errors.tasks', 33)
            ->where('lessonImpact.previous.repeat_errors.tasks', 24));
        expect($lessonQueries)->toBeLessThanOrEqual(30);
    };

    $assertLessonReads(18);

    DB::table('item_revisions')->where('id', $caseEvidence['revision_id'])->update(['withdrawn_at' => now()]);
    DB::table('agent_lesson_occurrences')->where('task_item_id', $origin['item_id'])->where('is_origin', true)->delete();
    $assertLessonReads(6);
});

it('serves both tabs from the daily totals without reading a call or naming a person', function (string $route, array $props): void {
    $owner = User::factory()->create(['first_name' => 'Jane', 'last_name' => 'Zebrafish']);
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, RoleEnum::Owner);
    ContractCall::factory()->create([
        'principal_id' => $principal->id, 'organisation_id' => $this->organisation->id, 'scope_id' => $this->organisation->id,
        'tool_or_endpoint' => 'instituta_context', 'client_type' => 'claude', 'sections' => [valueItem()->id => ['']],
        'response_token_estimate' => 42, 'response_has_session' => false, 'response_visibility' => 'internal',
    ]);
    $this->artisan('instituta:roll-up-brain-stats')->assertSuccessful();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $this->actingAs($owner)->get(route($route, ['period' => 30]))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('period', 30)->where('products.0.id', $this->product->id)
            ->loadDeferredProps(function (Assert $deferred) use ($props, $principal): void {
                $deferred->hasAll($props);
                if (in_array('agentResponses', $props, true)) {
                    $deferred->where('agentResponses.days.0.p50_estimated_tokens', 48);
                }
                $payload = json_encode(array_intersect_key($deferred->toArray()['props'], array_flip($props)));
                expect($payload)->not->toContain('Zebrafish', $principal->id);
            }));

    expect(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'contract_calls')))->toBe([]);
})->with([
    'value' => ['dashboard.value', ['usage', 'agentResponses', 'gaps', 'reviews', 'lessons', 'lessonImpact']],
    'activity' => ['dashboard.activity', ['activity', 'unused']],
]);

it('loads bounded percentiles for one million measured calls in their own dashboard group', function (): void {
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, RoleEnum::Owner);
    $rows = [];
    foreach (range(0, 98) as $daysAgo) {
        $day = now('UTC')->subDays($daysAgo)->toDateString();
        foreach (BrainResponseRollupService::TOKEN_BIN_UPPERS as $upper) {
            $rows[] = [
                'day' => $day, 'bucket' => md5($day.'/'.$upper), 'organisation_id' => $this->organisation->id,
                'company_id' => null, 'product_id' => null, 'tool' => 'instituta_context',
                'top_visibility' => 'internal', 'release_label' => null, 'token_bin_upper' => $upper,
                ...BrainUsageTotalsService::NO_RESPONSES, 'calls' => 300,
            ];
        }
    }
    app(BrainUsageTotalsService::class)->addResponses($rows);

    DB::enableQueryLog();
    $this->actingAs($owner)->get(route('dashboard.value', ['period' => 90]))->assertOk()
        ->assertInertia(function (Assert $page): void {
            $page->missing('agentResponses')->loadDeferredProps('usage', fn (Assert $usage) => $usage->has('usage')->missing('agentResponses'));
            expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))->not->toContain('brain_response_days', 'contract_calls');

            DB::flushQueryLog();
            $page->loadDeferredProps('agent-responses', fn (Assert $responses) => $responses
                ->missing('usage')->missing('reviews')
                ->has('agentResponses.days', 97)
                ->where('agentResponses.days.0.day', '2026-09-17')
                ->where('agentResponses.days.0.calls', 10800)
                ->where('agentResponses.days.0.p50_estimated_tokens', 2048)
                ->where('agentResponses.days.0.p95_estimated_tokens', 786432));

            $queries = collect(DB::getQueryLog())->pluck('query');
            expect($queries->implode(' '))->not->toContain('contract_calls')
                ->and($queries->filter(fn (string $sql): bool => str_contains($sql, 'brain_response_days')))->toHaveCount(2)
                ->and($queries->count())->toBeLessThanOrEqual(75);
        });
    DB::disableQueryLog();
});

it('answers an unknown and an invisible product alike and falls back on unknown filters', function (): void {
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $this->organisation, RoleEnum::Owner);
    $invisible = Product::factory()->create();
    $this->actingAs($owner);

    foreach (['dashboard.value', 'dashboard.activity'] as $route) {
        $this->get(route($route, ['product' => $invisible->id]))->assertNotFound();
        $this->get(route($route, ['product' => (string) Str::uuid()]))->assertNotFound();
        $this->get(route($route, ['period' => 12, 'measure' => 'score']))->assertInertia(fn (Assert $page) => $page->where('period', 14)->etc());
    }
    $this->actingAs(User::factory()->create())->get(route('dashboard.value'))
        ->assertInertia(fn (Assert $page) => $page->where('hasPerimeter', false)->missing('usage'));
});

it('indexes what the tabs read', function (string $table, array $columns): void {
    expect(collect(Schema::getIndexes($table))->pluck('columns')->all())->toContain($columns);
})->with([
    ['proposals', ['scope_type', 'scope_id', 'decided_at']],
    ['gap_reports', ['scope_type', 'scope_id', 'decided_at']],
    ['brain_item_days', ['organisation_id', 'day', 'item_id', 'context_hits', 'search_hits', 'read_hits', 'lesson_deliveries']],
]);
