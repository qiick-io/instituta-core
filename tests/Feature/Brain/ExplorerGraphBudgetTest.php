<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Source;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * @return array{user: User, source: Source, organisation: Organisation}
 */
function explorerGraphBudgetSeed(int $itemCount): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create(['name' => 'Budget Org']);
    $principal = Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
    ]);

    Item::factory()->count($itemCount)->sequence(fn ($sequence): array => [
        'path' => 'notes/item-'.str_pad((string) $sequence->index, 3, '0', STR_PAD_LEFT).'.md',
        'stable_key' => 'notes/item-'.$sequence->index,
        'title' => 'Item '.$sequence->index,
    ])->create([
        'organisation_id' => $organisation->id,
        'source_id' => $source->id,
        'area' => 'notes',
        'visibility' => VisibilityEnum::Internal,
    ]);

    return compact('user', 'source', 'organisation');
}

/**
 * @param  list<array{query: string, bindings: array<int, mixed>}>  $queries
 * @return list<array{query: string, bindings: array<int, mixed>}>
 */
function itemReads(array $queries): array
{
    return array_values(array_filter(
        $queries,
        static function (array $entry): bool {
            if (preg_match('/^\s*select\b/i', $entry['query']) !== 1) {
                return false;
            }

            if (preg_match('/\bfrom\s+\(\s*select\s+\*\s+from\s+"?([a-z0-9_]+)"?/i', $entry['query'], $nested) === 1) {
                return in_array($nested[1], ['items', 'brain_scoped_items'], true);
            }

            return preg_match('/\bfrom\s+"?(items|brain_scoped_items)"?/i', $entry['query']) === 1;
        },
    ));
}

/**
 * @param  list<array{query: string, bindings: array<int, mixed>}>  $itemReads
 */
function unboundedItemCollectionReads(array $itemReads): array
{
    return array_values(array_filter(
        $itemReads,
        static function (array $entry): bool {
            $sql = strtolower($entry['query']);

            if (str_starts_with(ltrim($sql), 'select count(') || str_contains($sql, 'select exists(')) {
                return false;
            }

            $outerSelect = strstr($sql, ' from ', true) ?: $sql;
            $isItemRowRead = str_contains($outerSelect, 'select *')
                || str_contains($outerSelect, '"title"')
                || str_contains($outerSelect, '`title`')
                || str_contains($outerSelect, '"stable_key"')
                || str_contains($outerSelect, '`stable_key`')
                || str_contains($outerSelect, '"path"')
                || str_contains($outerSelect, '`path`');

            if (! $isItemRowRead) {
                return false;
            }

            return preg_match('/\blimit\s+(\d+|\?)\s*$/', $sql) !== 1;
        },
    ));
}

it('keeps explorer and graph reads inside a query and row budget', function (): void {
    $seed = explorerGraphBudgetSeed(40);
    $connection = DB::connection();
    $connection->enableQueryLog();

    try {
        $this->actingAs($seed['user'])->get(route('explorer.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('nodes', 1)->where('total', 40)->where('nodes.0.children', []));
        $explorerQueries = $connection->getQueryLog();
        $connection->flushQueryLog();

        $this->actingAs($seed['user'])->get(route('graph'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('nodes', 40)->where('nodeTotal', 40));
        $graphQueries = $connection->getQueryLog();
        $connection->flushQueryLog();

        $this->actingAs($seed['user'])
            ->getJson(route('explorer.children', [
                'source_id' => $seed['source']->id,
                'folder' => 'notes',
            ]))
            ->assertOk()
            ->assertJsonCount(40, 'children');
        $childrenQueries = $connection->getQueryLog();
        $connection->flushQueryLog();

        Item::factory()->count(200)->sequence(fn ($sequence): array => [
            'path' => 'notes/extra-'.str_pad((string) $sequence->index, 3, '0', STR_PAD_LEFT).'.md',
            'stable_key' => 'notes/extra-'.$sequence->index,
            'title' => 'Extra '.$sequence->index,
        ])->create([
            'organisation_id' => $seed['organisation']->id,
            'source_id' => $seed['source']->id,
            'area' => 'notes',
            'visibility' => VisibilityEnum::Internal,
        ]);

        $this->actingAs($seed['user'])->get(route('explorer.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('nodes', 1)->where('total', 240)->where('nodes.0.children', []));
        $grownExplorerQueries = $connection->getQueryLog();
        $connection->flushQueryLog();

        $graphPage = $this->actingAs($seed['user'])->get(route('graph'))->assertOk();
        $grownGraphQueries = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $explorerItemReads = itemReads($explorerQueries);
    $graphItemReads = itemReads($graphQueries);
    $childrenItemReads = itemReads($childrenQueries);

    expect($explorerItemReads)->not->toBeEmpty()
        ->and($graphItemReads)->not->toBeEmpty()
        ->and($childrenItemReads)->not->toBeEmpty()
        ->and(unboundedItemCollectionReads($explorerItemReads))->toBeEmpty()
        ->and(unboundedItemCollectionReads($graphItemReads))->toBeEmpty()
        ->and(count($explorerItemReads))->toBe(count(itemReads($grownExplorerQueries)))
        ->and(count($graphItemReads))->toBe(count(itemReads($grownGraphQueries)))
        ->and(count($childrenItemReads))->toBeLessThan(8);

    $graphPage->assertInertia(fn ($page) => $page->has('nodes', 200)->where('nodeTotal', 240));
});
