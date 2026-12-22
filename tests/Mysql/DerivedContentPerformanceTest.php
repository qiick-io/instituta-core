<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Proposal;
use App\Models\Source;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\Authorization\BrainPerimeterQueryService;
use App\Services\BrainRequestScopeService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const DERIVED_EDGES = 10_000;

/** Each check, not the whole request. The previous implementation took over ten seconds. */
const DERIVED_LIST_BUDGET_SECONDS = 3.0;

const DERIVED_RECORD_BUDGET_SECONDS = 1.5;

/** The best of three runs, so a busy machine does not decide the result. @param Closure(): mixed $read */
function derivedSeconds(Closure $read): float
{
    return min(array_map(static function () use ($read): float {
        $started = hrtime(true);
        $read();

        return (hrtime(true) - $started) / 1e9;
    }, range(1, 3)));
}

it('checks ten thousand dependencies within the time budget', function (string $shape): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create();
    $principals = collect(['wide' => [], 'narrow' => ['inbox']])->map(function (array $areas) use ($organisation): Principal {
        $principal = Principal::factory()->for($organisation)->create();
        createBrainGrant(['principal_id' => $principal->id, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, 'max_visibility' => VisibilityEnum::Restricted, 'areas' => $areas]);

        return $principal;
    });

    // Item 0 is the finance source. The others are in the inbox.
    $template = Item::factory()->for($source)->make(['organisation_id' => $organisation->id])->getAttributes();
    $ids = array_map(static fn (): string => (string) Str::uuid7(), range(0, DERIVED_EDGES));
    foreach (array_chunk($ids, 1000, true) as $chunk) {
        DB::table('items')->insert(array_map(static fn (int $number, string $id): array => [...$template, 'id' => $id, 'path' => "notes/{$number}.md",
            'stable_key' => "notes/{$number}", 'area' => $number === 0 ? 'finance' : 'inbox', 'created_at' => now(), 'updated_at' => now()], array_keys($chunk), $chunk));
    }
    // chain: each item cites the previous one. star: all cite item 0. pairs: each cites its own
    // source, and none is hidden. erased: each cites a source that left no revision. deleted: it left one.
    $edges = Collection::range(1, DERIVED_EDGES)->map(static fn (int $number): array => [
        'id' => (string) Str::uuid7(), 'organisation_id' => $organisation->id, 'derived_item_id' => $ids[$number],
        'cited_item_id' => match ($shape) {
            'chain' => $ids[$number - 1], 'star' => $ids[0], 'pairs' => $ids[$number % DERIVED_EDGES + 1], 'erased', 'deleted' => (string) Str::uuid7(),
        },
    ]);
    $edges->shuffle(753)->chunk(1000)->each(static fn (Collection $chunk) => DB::table('evidence_dependencies')->insert($chunk->values()->all()));
    if ($shape === 'deleted') {
        // The sources are gone, and their last revisions still say who could read them.
        $edges->chunk(1000)->each(static fn (Collection $chunk) => DB::table('item_revisions')->insert($chunk->map(static fn (array $edge): array => [
            'id' => (string) Str::uuid7(), 'item_id' => $edge['cited_item_id'], 'source_id' => $source->id, 'organisation_id' => $organisation->id,
            'stable_key' => $edge['cited_item_id'], 'path' => 'gone/'.$edge['cited_item_id'].'.md', 'area' => 'finance', 'visibility' => 'internal',
            'trust_level' => 'untrusted', 'revision_hash' => str_repeat('a', 64), 'type' => 'note', 'metadata' => '{}', 'created_at' => now(),
        ])->values()->all()));
    }
    $ordinary = Item::factory()->for($source)->create(['organisation_id' => $organisation->id, 'area' => 'inbox']);
    $proposal = Proposal::factory()->for($organisation)->for($source)->create(['scope_id' => $organisation->id, 'path' => $ordinary->path, 'area' => 'inbox']);
    DB::statement('ANALYZE TABLE items, item_revisions, evidence_dependencies, resource_grants');

    $perimeters = app(BrainPerimeterQueryService::class);
    $measured = [];
    foreach ($principals as $name => $principal) {
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id);
        app(BrainPerimeterActorResolverService::class)->forRecipient($principal->user, function () use ($perimeters, $perimeter, $name, $shape, $ids, $ordinary, $proposal, &$measured): void {
            $isHidden = $name === 'narrow' && $shape !== 'pairs';
            $count = null;
            $measured[$name]['list'] = derivedSeconds(function () use ($perimeters, $perimeter, &$count): void {
                $count = $perimeters->restrict(Item::query(), $perimeter)->count();
            });
            expect($count)->toBe(($isHidden ? 1 : DERIVED_EDGES + 1) + ($name === 'wide' ? 1 : 0));

            $found = null;
            $measured[$name]['derived record'] = derivedSeconds(function () use ($perimeters, $perimeter, $ids, &$found): void {
                $found = $perimeters->restrict(Item::query(), $perimeter, recordIds: [$ids[DERIVED_EDGES]])->exists();
            });
            expect($found)->toBe(! $isHidden)
                // MySQL matches a UUID in any case, so the graph must as well.
                ->and($perimeters->restrict(Item::query(), $perimeter, recordIds: [strtoupper($ids[1])])->exists())->toBe(! $isHidden);

            $measured[$name]['ordinary record'] = derivedSeconds(fn () => expect($perimeters->restrict(Item::query(), $perimeter, recordIds: [$ordinary->id])->exists())->toBeTrue());
            $measured[$name]['proposals'] = derivedSeconds(fn () => expect($perimeters->restrict(Proposal::query(), $perimeter)->pluck('id')->all())->toBe([$proposal->id]));
            expect($perimeters->canReadProposal($perimeter, $proposal))->toBeTrue();
        });
    }

    foreach ($measured as $times) {
        expect($times['list'])->toBeLessThan(DERIVED_LIST_BUDGET_SECONDS)
            ->and($times['proposals'])->toBeLessThan(DERIVED_LIST_BUDGET_SECONDS)
            ->and($times['derived record'])->toBeLessThan(DERIVED_RECORD_BUDGET_SECONDS)
            ->and($times['ordinary record'])->toBeLessThan(DERIVED_RECORD_BUDGET_SECONDS);
    }
})->with(['chain', 'star', 'pairs', 'erased', 'deleted']);

it('binds more hidden items than MySQL allows placeholders', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('The placeholder limit is a MySQL one.');
    }

    $perimeters = app(BrainPerimeterQueryService::class);
    $rows = DB::table('items');
    $item = Item::factory()->create();
    $ids = array_map(static fn (): string => (string) Str::uuid7(), range(1, 70_000));
    (fn () => $this->whereListed($rows, 'items.id', [...$ids, $item->id], isExcluded: true))->call($perimeters);
    expect($rows->count())->toBe(0);
});
