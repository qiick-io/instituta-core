<?php

declare(strict_types=1);

use App\Actions\RewriteSourceScopeAction;
use App\Jobs\RewriteSourceScopeJob;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemRevision;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Source;
use App\Services\SourceSyncService;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Activitylog\Models\Activity;

it('keeps the original scope until a late committed row is recovered on MySQL', function (string $rowKind): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression needs two MySQL connections with independent commits.');
    }

    $source = Source::factory()->create();
    $destination = Company::factory()->client()->create(['organisation_id' => $source->organisation_id]);
    $rewriteId = Str::uuid7()->toString();
    $source->forceFill(['scope_rewrite_id' => $rewriteId, 'scope_rewrite_company_id' => $destination->id])->save();
    $oldScope = ['organisation_id' => $source->organisation_id, 'company_id' => null, 'product_id' => null];
    $newScope = [...$oldScope, 'company_id' => $destination->id];
    $item = Item::factory()->create([...$oldScope, 'source_id' => $source->id]);

    $writerConnection = 'scope_move_writer';
    config(['database.connections.'.$writerConnection => config('database.connections.mysql')]);
    $lateRecord = null;
    // Let another writer commit after the scan but before the mover acquires its cutover locks.
    DB::connection()->beforeExecuting(function (string $sql) use ($writerConnection, $source, $item, $oldScope, $newScope, $rowKind, &$lateRecord): void {
        if ($lateRecord !== null || ! str_contains($sql, 'from `organisations`') || ! str_ends_with($sql, 'for update')) {
            return;
        }

        $lateRecord = DB::usingConnection($writerConnection, fn () => DB::transaction(function () use ($source, $item, $oldScope, $newScope, $rowKind): Item|ItemRevision|ItemSection {
            Organisation::query()->lockForUpdate()->findOrFail($source->organisation_id);
            Source::query()->lockForUpdate()->findOrFail($source->id);
            $this->assertDatabaseHas('items', ['id' => $item->id, ...$newScope]);

            return match ($rowKind) {
                'item' => Item::factory()->create([...$oldScope, 'source_id' => $source->id]),
                'section' => ItemSection::factory()->create([...$oldScope, 'item_id' => $item->id]),
                'revision' => ItemRevision::query()->create([
                    ...Arr::only($item->getAttributes(), ['source_id', 'stable_key', 'path', 'area', 'visibility', 'type']),
                    ...$oldScope, 'item_id' => $item->id, 'created_at' => now(),
                    'revision_hash' => hash('sha256', $item->id),
                    'metadata' => ['item' => $oldScope, 'sections' => [], 'tables' => [], 'links' => []],
                ]),
            };
        }));
    });

    $move = (new RewriteSourceScopeJob($source->id, $rewriteId))->withFakeQueueInteractions();
    $sync = app(SourceSyncService::class);
    $rewrite = app(RewriteSourceScopeAction::class);
    try {
        $move->handle($sync, $rewrite);
        expect($lateRecord)->not->toBeNull()
            ->and($source->refresh()->scope_rewrite_id)->toBe($rewriteId)
            ->and($source->company_id)->toBeNull()
            ->and(Activity::query()->where('event', 'source.moved')->exists())->toBeFalse();
        $move->assertReleased(60);
        $this->assertDatabaseHas($lateRecord->getTable(), ['id' => $lateRecord->id, ...$oldScope]);

        $retry = (new RewriteSourceScopeJob($source->id, $rewriteId))->withFakeQueueInteractions();
        $retry->handle($sync, $rewrite);
        $retry->assertNotReleased();
        $this->assertDatabaseHas($lateRecord->getTable(), ['id' => $lateRecord->id, ...$newScope]);
        expect($source->refresh()->scope_rewrite_id)->toBeNull()
            ->and($source->company_id)->toBe($destination->id)
            ->and(Activity::query()->where('event', 'source.moved')->count())->toBe(1);
        if ($lateRecord instanceof ItemRevision) {
            expect($lateRecord->refresh()->metadata['item'])->toMatchArray($newScope);
        }
    } finally {
        DB::purge($writerConnection);
    }
})->with(['item', 'revision', 'section']);
