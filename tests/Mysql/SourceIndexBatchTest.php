<?php

declare(strict_types=1);

use App\Models\Source;
use App\Services\LocalSourceSnapshotService;
use App\Services\SourceSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

it('keeps projected section statements and vault revision transactions small on MySQL', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression requires the MySQL keyword projection.');
    }

    $workspace = storage_path('framework/testing/sync-batch-'.Str::uuid7());
    File::ensureDirectoryExists($workspace);
    config(['instituta.ingest.local_source_roots' => [$workspace]]);
    $source = Source::factory()->create(['local_path' => realpath($workspace), 'path' => null]);

    try {
        for ($document = 1; $document <= 7; $document++) {
            $markdown = "---\ntitle: Workshop {$document}\n---\n";
            foreach (range(1, $document === 1 ? 25 : 1) as $section) {
                $markdown .= "\n## Step {$section}\n\nCheck the calibration.\n";
            }

            File::put($workspace.'/workshop-'.$document.'.md', $markdown);
        }

        DB::connection()->enableQueryLog();
        $report = app(SourceSyncService::class)->sync($source);
        $queries = collect(DB::connection()->getQueryLog());
    } finally {
        DB::connection()->disableQueryLog();
        DB::connection()->flushQueryLog();
        app(LocalSourceSnapshotService::class)->forget($source->id);
        File::deleteDirectory($workspace);
    }

    $projection = $queries->filter(fn (array $query): bool => str_starts_with($query['query'], 'insert into `mysql_keyword_sections`'));
    $memberships = $queries->filter(fn (array $query): bool => str_starts_with($query['query'], 'insert into `vault_version_items`'));

    expect($report)->toMatchArray(['items_upserted' => 7, 'sections_upserted' => 31])
        ->and($projection->max(fn (array $query): int => count($query['bindings'])))->toBe(80)
        ->and($memberships->map(fn (array $query): int => count($query['bindings']))->values()->all())->toBe([15, 6])
        ->and(DB::table('mysql_keyword_sections')->count())->toBe(31);
});
