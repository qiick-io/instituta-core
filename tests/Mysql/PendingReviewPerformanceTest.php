<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const PENDING_OPEN_RECORDS = 20_000;

/** Finding that the scope has no lesson reads each open entry. The checks stop after a fixed number of records. */
const PENDING_ROW_BUDGET = 2 * PENDING_OPEN_RECORDS + 100_000;

/** The start window plus the last statement, with room for a slower runner. The rows decide. */
const PENDING_BUDGET_SECONDS = 4.0;

it('counts what is pending within a cold budget, however many records are hidden', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    $organisation = Organisation::factory()->create();
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    [$owner, $limited] = User::factory()->count(2)->create()->all();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    app(GrantOrganisationAccessAction::class)->execute($limited, $organisation, RoleEnum::Owner, VisibilityEnum::Internal);
    $source = app(ProvisionNativeSourceAction::class)->execute($product, $owner);
    $item = Item::factory()->create(['source_id' => $source->id, 'company_id' => $product->company_id, 'product_id' => $product->id, 'path' => 'help/topic.md']);
    $scope = ['organisation_id' => $organisation->id, 'company_id' => $product->company_id, 'product_id' => $product->id, 'scope_type' => 'product', 'scope_id' => $product->id];
    $proposal = Proposal::factory()->make([...$scope, 'source_id' => $source->id, 'stable_key' => $item->stable_key, 'path' => $item->path, 'action' => 'update', 'area' => null, 'proposed_by_principal_id' => $principal->id])->getAttributes();
    $gap = [...$scope, 'kind' => 'missing', 'status' => 'open', 'summary' => 'Gap', 'reported_by_principal_id' => $principal->id,
        'related' => json_encode([['item' => $item->id, 'stable_key' => $item->stable_key, 'path' => $item->path, 'title' => $item->title, 'anchor' => null]], JSON_THROW_ON_ERROR)];
    foreach (Collection::range(1, PENDING_OPEN_RECORDS)->chunk(1000) as $numbers) {
        $rows = static fn (array $template): array => $numbers->map(static fn (int $number): array => [
            ...$template, 'id' => (string) Str::uuid7(), 'created_at' => now()->subSeconds($number), 'updated_at' => now(),
        ])->values()->all();
        DB::table('proposals')->insert($rows($proposal));
        DB::table('gap_reports')->insert($rows($gap));
    }
    DB::statement('ANALYZE TABLE proposals, gap_reports, items');

    $key = static fn (User $creator, VisibilityEnum $visibility = VisibilityEnum::Restricted): string => app(CreateApiKeyAction::class)->execute(
        principal: $principal, name: 'agent', scopeType: ScopeTypeEnum::Product, scopeId: $product->id, role: RoleEnum::Owner,
        maxVisibility: $visibility, scopes: ['brain:read', 'brain-review:read'], createdBy: $creator,
    )['plain'];
    config(['instituta.mcp.enabled' => true]);
    [$both, $partly, $narrow] = [$key($owner), $key($limited), $key($owner, VisibilityEnum::Internal)];
    $rows = static fn (): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"))->sum('Value');
    $call = fn (string $plain): mixed => $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'instituta_context', 'arguments' => ['q' => 'topic']]],
        ['Authorization' => 'Bearer '.$plain, 'Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.structuredContent');

    foreach ([
        'all visible' => [VisibilityEnum::Internal, $both, ['proposals' => '20+', 'lessons' => '0', 'gaps' => '20+']],
        'all hidden from the key' => [VisibilityEnum::Restricted, $narrow, null],
        // Every record is open to the key and hidden from its creator: the count never reaches its limit.
        'all hidden from the creator' => [VisibilityEnum::Restricted, $partly, null],
    ] as $case => [$visibility, $plain, $expected]) {
        DB::table('items')->where('id', $item->id)->update(['visibility' => $visibility->value]);
        // Nothing is kept between calls, so every try is cold. A busy machine gets three.
        foreach (range(1, 3) as $try) {
            [$before, $started] = [$rows(), hrtime(true)];
            $context = $call($plain);
            [$read, $seconds] = [$rows() - $before, (hrtime(true) - $started) / 1e9];
            if ($seconds < PENDING_BUDGET_SECONDS) {
                break;
            }
        }

        expect(isset($context['pending_review']) ? array_intersect_key($context['pending_review'], $expected ?? $context['pending_review']) : null)->toBe($expected, $case)
            ->and($read)->toBeLessThan(PENDING_ROW_BUDGET, $case)->and($seconds)->toBeLessThan(PENDING_BUDGET_SECONDS, $case);
    }
});
