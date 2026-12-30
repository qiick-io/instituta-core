<?php

declare(strict_types=1);

use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainRequestScopeService;
use App\Services\ProposalQueryService;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('matches listing visibility when checking a notification for one proposal', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This parity test exercises the MySQL proposal plan.');
    }

    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create(['inherits_from_parent' => true]);
    $principal = Principal::factory()->for($organisation)->create();
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $product->id,
        'areas' => ['rules'],
        'path_prefixes' => ['rules/'],
    ]);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    $source = Source::factory()->for($organisation)->create();
    Item::factory()->for($source)->restricted()->create(['path' => 'rules/private.md']);
    $proposals = Proposal::factory()->for($organisation)->for($source)
        ->state(['scope_id' => $organisation->id])
        ->createMany([
            ['path' => 'rules/visible.md'],
            ['path' => 'rules/private.md'],
            ['path' => 'rules/design.md', 'area' => 'design'],
            ['path' => 'notes/outside.md'],
        ]);
    $proposals->push(Proposal::factory()->create(['path' => 'rules/foreign.md']));

    $access = app(BrainPerimeterQueryService::class);
    app(BrainPerimeterActorResolverService::class)->forRecipient($principal->user, function () use ($access, $perimeter, $proposals): void {
        $listed = $access->restrict(Proposal::query(), $perimeter)->pluck('id')->all();
        $visible = $proposals->filter(fn (Proposal $proposal): bool => $access->canReadProposal($perimeter, $proposal))->modelKeys();

        expect($visible)->toBe([$proposals->first()->id])->toBe($listed);
    });
});

it('avoids building the overlap perimeter when there is no other open proposal for the same item', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL overlap plan.');
    }

    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
    ]);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    $proposal = Proposal::factory()->for($organisation)->create(['scope_id' => $organisation->id]);

    DB::connection()->flushQueryLog();
    DB::connection()->enableQueryLog();
    try {
        expect(app(ProposalQueryService::class)->overlappingOpenProposalIds($perimeter, $proposal))->toBe([]);
        $queries = collect(DB::connection()->getQueryLog())->pluck('query')
            ->filter(fn (string $sql): bool => str_contains($sql, 'from `proposals`'))->values();
        expect($queries)->toHaveCount(1)
            // One indexed read of the item's own proposals, without the access views.
            ->and($queries->first())->toStartWith('select `id` from `proposals` where')->not->toContain('brain_');
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
    }
});

it('reads one ordered page of proposals without sorting the rest or loading bodies', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL proposal plan.');
    }

    $organisation = Organisation::factory()->create();
    $principal = Principal::factory()->for($organisation)->create();
    $grant = createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
    ], isOwner: true);
    $perimeter = app(BrainRequestScopeService::class)->fromGrant($principal, $grant);
    $first = Proposal::factory()->for($organisation)->create(['scope_id' => $organisation->id]);
    $newest = now()->startOfSecond();
    $company = Company::factory()->for($organisation)->create();
    $product = Product::factory()->for($company)->create();
    $productProposal = Proposal::factory()->for($organisation)->create([
        'company_id' => $company->id, 'product_id' => $product->id,
        'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $product->id,
        'created_at' => $newest->copy()->addMinutes(601),
    ]);
    // Decided proposals and a long open list make the ordered index the cheaper plan, as on a used instance.
    $rows = array_map(fn (int $age): array => [
        ...$first->getRawOriginal(), 'id' => (string) Str::uuid(), 'path' => "notes/{$age}.md",
        'status' => $age < 300 ? ProposalStatusEnum::Open->value : ProposalStatusEnum::Rejected->value,
        'created_at' => $newest->copy()->addMinutes(600 - $age),
    ], range(0, 599));
    Proposal::query()->insert($rows);
    DB::statement('ANALYZE TABLE proposals');
    $sortedRows = fn (): int => (int) DB::selectOne("SHOW SESSION STATUS LIKE 'Sort_rows'")->Value;

    app(BrainPerimeterActorResolverService::class)->forRecipient($principal->user, function () use ($perimeter, $productProposal, $rows, $sortedRows): void {
        $service = app(ProposalQueryService::class);
        $service->listForUi($perimeter, ProposalStatusEnum::Open);
        $sortedBefore = $sortedRows();
        DB::enableQueryLog();
        $page = $service->listForUi($perimeter, ProposalStatusEnum::Open);
        $listQueries = collect(DB::getRawQueryLog())->pluck('raw_query')
            ->filter(fn (string $sql): bool => str_contains($sql, 'order by `created_at` desc'))->values();
        DB::disableQueryLog();

        expect(array_column($page->items(), 'id'))->toBe([$productProposal->id, ...array_column(array_slice($rows, 0, 19), 'id')])
            ->and($page->hasMorePages())->toBeTrue()
            // The organisation's own proposals, and the proposals of its products.
            ->and($listQueries)->toHaveCount(2)
            ->and($listQueries->first())->not->toContain('`body`')
            // The grant lookup sorts a handful of rows. The proposals add none.
            ->and($sortedRows() - $sortedBefore)->toBeLessThan(25)
            ->and(json_encode(DB::select('EXPLAIN '.$listQueries->first())))->toContain('proposals_review_page_index');

        // A deep page starts at its position instead of reading every page before it.
        $position = new Cursor(['created_at' => $rows[274]['created_at']->toIso8601String(), 'id' => $rows[274]['id']]);
        CursorPaginator::currentCursorResolver(static fn (): Cursor => $position);
        $readRows = fn (): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"))->sum('Value');
        try {
            $before = $readRows();
            $deepIds = array_column($service->listForUi($perimeter, ProposalStatusEnum::Open)->items(), 'id');
            $deepRows = $readRows() - $before;
        } finally {
            CursorPaginator::currentCursorResolver(static fn (): ?Cursor => null);
        }
        $before = $readRows();
        $service->listForUi($perimeter, ProposalStatusEnum::Open);

        expect($deepIds)->toBe(array_column(array_slice($rows, 275, 20), 'id'))
            ->and($deepRows)->toBeLessThanOrEqual((int) (1.5 * ($readRows() - $before)));
    });
});
