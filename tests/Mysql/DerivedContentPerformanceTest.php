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
use App\Services\Authorization\BrainResourceRegistryService;
use App\Services\BrainRequestScopeService;
use App\Services\ItemReferenceService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

const DERIVED_DEPENDENCIES = 50_000;

/** What the rule adds to a list. Following every dependency added over five seconds and 40 MiB. */
const DERIVED_LIST_BUDGET_SECONDS = 1.5;

const DERIVED_RECORD_BUDGET_SECONDS = 0.5;

const DERIVED_MEMORY_BUDGET_BYTES = 16 * 1024 * 1024;

/** The best of three runs, so a busy machine does not decide the result. @param Closure(): mixed $read */
function derivedSeconds(Closure $read): float
{
    return min(array_map(static function () use ($read): float {
        $started = hrtime(true);
        $read();

        return (hrtime(true) - $started) / 1e9;
    }, range(1, 3)));
}

it('keeps reads within time and memory at fifty thousand dependencies', function (string $evidence): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create();
    $perimeters = collect([
        'unlimited' => ['max_visibility' => VisibilityEnum::Restricted],
        'capped' => ['max_visibility' => VisibilityEnum::Internal],
        'narrow' => ['max_visibility' => VisibilityEnum::Restricted, 'areas' => ['inbox']],
    ])->map(function (array $limits) use ($organisation): array {
        $principal = Principal::factory()->for($organisation)->create();
        createBrainGrant(['principal_id' => $principal->id, 'scope_id' => $organisation->id, 'role' => RoleEnum::Owner, ...$limits]);

        return [$principal->user, app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $organisation->id)];
    });

    $template = Item::factory()->for($source)->make(['organisation_id' => $organisation->id, 'area' => 'inbox'])->getAttributes();
    $row = static fn (string $id, string $path, string $area = 'inbox'): array => [...$template, 'id' => $id, 'path' => $path, 'stable_key' => $path, 'area' => $area, 'created_at' => now(), 'updated_at' => now()];
    $edges = [];
    foreach (Collection::range(1, DERIVED_DEPENDENCIES)->chunk(1000) as $numbers) {
        $chunk = $numbers->map(static fn (int $number): array => ['number' => $number, 'derived' => (string) Str::uuid7(), 'cited' => (string) Str::uuid7()])->values()->all();
        $edges = [...$edges, ...$chunk];
        DB::table('items')->insert(array_map(static fn (array $edge): array => $row($edge['derived'], "derived/{$edge['number']}.md"), $chunk));
        DB::table('evidence_dependencies')->insert(array_map(static fn (array $edge): array => [
            'id' => (string) Str::uuid7(), 'organisation_id' => $organisation->id, 'derived_item_id' => $edge['derived'], 'cited_item_id' => $edge['cited'],
        ], $chunk));
        if ($evidence === 'live') {
            DB::table('items')->insert(array_map(static fn (array $edge): array => $row($edge['cited'], "cited/{$edge['number']}.md", 'finance'), $chunk));
        } else {
            // The source is gone, and its last revision still says who could read it.
            DB::table('item_revisions')->insert(array_map(static fn (array $edge): array => [
                'id' => (string) Str::uuid7(), 'item_id' => $edge['cited'], 'source_id' => $source->id, 'organisation_id' => $organisation->id,
                'stable_key' => 'gone/'.$edge['number'], 'path' => "gone/{$edge['number']}.md", 'area' => 'finance', 'visibility' => 'internal',
                'trust_level' => 'untrusted', 'revision_hash' => str_repeat('a', 64), 'type' => 'note', 'metadata' => '{}', 'created_at' => now(),
            ], $chunk));
        }
    }
    $ordinary = Item::factory()->for($source)->create(['organisation_id' => $organisation->id, 'area' => 'inbox', 'path' => 'ordinary.md']);
    $proposal = Proposal::factory()->for($organisation)->for($source)->create(['scope_id' => $organisation->id, 'path' => $ordinary->path, 'area' => 'inbox']);
    DB::statement('ANALYZE TABLE items, item_revisions, evidence_dependencies, resource_grants');

    $access = app(BrainPerimeterQueryService::class);
    $references = app(ItemReferenceService::class);
    $measured = [];
    foreach ($perimeters as $name => [$user, $perimeter]) {
        app(BrainPerimeterActorResolverService::class)->forRecipient($user, function () use ($access, $references, $perimeter, $name, $edges, $proposal, &$measured): void {
            $canReadEvidence = $name !== 'narrow';
            $lists = fn (string $path): bool => $access->restrict(Item::query(), $perimeter)->where('path', $path)->exists();
            // What the same lists cost without the rule.
            $unruled = fn (Model $model): QueryBuilder => (fn (): QueryBuilder => $this->eligible($model, $perimeter, BrainResourceRegistryService::READ, false, shouldHideDerived: false))->call($access);
            $measured[$name]['base'] = [
                'list' => derivedSeconds(fn () => $unruled(new Item)->orderByDesc('items.id')->limit(25)->get(['items.id'])),
                'count' => derivedSeconds(fn () => $unruled(new Item)->count()),
                'proposals' => derivedSeconds(fn () => $unruled(new Proposal)->pluck('proposals.id')),
            ];
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $measured[$name]['list'] = derivedSeconds(fn () => $access->restrict(Item::query(), $perimeter)->orderByDesc('id')->limit(25)->get(['id']));
            $measured[$name]['count'] = derivedSeconds(fn () => $access->restrict(Item::query(), $perimeter)->count());
            $measured[$name]['proposals'] = derivedSeconds(fn () => expect($access->restrict(Proposal::query(), $perimeter)->pluck('id')->all())->toBe([$proposal->id]));
            expect(memory_get_peak_usage() - $memory)->toBeLessThan(DERIVED_MEMORY_BUDGET_BYTES);

            // Lists evaluate the newest dependencies and leave older text out.
            expect($lists('derived/'.DERIVED_DEPENDENCIES.'.md'))->toBe($canReadEvidence)
                ->and($lists('derived/1.md'))->toBeFalse()
                ->and($lists('ordinary.md'))->toBeTrue();

            // A named read is exact whatever the age of the text.
            foreach (['derived/1.md' => $canReadEvidence, $edges[0]['derived'] => $canReadEvidence, strtoupper($edges[0]['derived']) => $canReadEvidence, 'ordinary.md' => true, 'missing.md' => false, (string) Str::uuid7() => false] as $reference => $isFound) {
                $measured[$name]['read '.$reference] = derivedSeconds(fn () => expect($references->named($perimeter, $reference)->exists())->toBe($isFound));
            }
            expect($access->canReadProposal($perimeter, $proposal))->toBeTrue();
        });
    }

    foreach ($measured as $times) {
        foreach (Arr::except($times, 'base') as $check => $seconds) {
            $isRead = str_starts_with($check, 'read ');
            expect($seconds - ($isRead ? 0 : $times['base'][$check]))->toBeLessThan($isRead ? DERIVED_RECORD_BUDGET_SECONDS : DERIVED_LIST_BUDGET_SECONDS, $check);
        }
    }
})->with(['live', 'deleted']);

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
