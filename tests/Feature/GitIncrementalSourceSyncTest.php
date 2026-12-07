<?php

declare(strict_types=1);

use App\Brain\Enums\TrustLevelEnum;
use App\Enums\SourceProviderEnum;
use App\Jobs\EmbedItemSectionJob;
use App\Jobs\SyncSourceJob;
use App\Models\Item;
use App\Models\ItemLink;
use App\Models\Source;
use App\Models\VaultVersion;
use App\Services\SourceSyncService;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;

/**
 * Exercise the production Git entry point with recorded tree and ancestry responses
 * and a checkout that contains only the fixture commit's files.
 *
 * @param  array<string, array<string, string>>  $commits
 * @param  array<string, string>  $parents
 */
function fakeIncrementalGitCheckout(Source $source, array $commits, array $parents, string &$head): string
{
    config(['instituta.ingest.git_allowed_hosts' => 'example.test:443']);
    $resolver = Mockery::mock(HostResolverContract::class);
    $resolver->shouldReceive('resolve')->with('example.test')->andReturn(['8.8.8.8']);
    app()->instance(HostResolverContract::class, $resolver);
    app()->forgetInstance(RemoteUrlGuard::class);

    $mirror = storage_path('app/instituta/sources/'.$source->id);
    File::ensureDirectoryExists($mirror.'/.git');

    Process::fake(function (PendingProcess $process) use ($commits, $parents, &$head, $mirror) {
        $command = (array) $process->command;
        if (in_array('ls-tree', $command, true)) {
            $entries = '';
            foreach ($commits[last($command)] as $path => $contents) {
                $sha = sha1('blob '.strlen($contents)."\0".$contents);
                $size = in_array('-l', $command, true) ? ' '.strlen($contents) : '';
                $entries .= sprintf("100644 blob %s%s\t%s\0", $sha, $size, $path);
            }

            return Process::result(output: $entries);
        }

        if (in_array('merge-base', $command, true)) {
            $previous = $command[count($command) - 2];

            return ($parents[$head] ?? null) === $previous
                ? Process::result(output: $previous."\n")
                : Process::result(exitCode: 1);
        }

        if (in_array('checkout', $command, true)) {
            foreach (File::allFiles($mirror) as $file) {
                File::delete($file->getPathname());
            }

            foreach (File::directories($mirror) as $directory) {
                if (basename($directory) !== '.git') {
                    File::deleteDirectory($directory);
                }
            }

            foreach ($commits[$head] as $path => $contents) {
                File::ensureDirectoryExists(dirname($mirror.'/'.$path));
                File::put($mirror.'/'.$path, $contents);
            }
        }

        return Process::result(output: match (true) {
            in_array('help', $command, true) => "http.curloptResolve\n",
            in_array('remote.origin.url', $command, true) => "https://example.test:443/brain.git\n",
            in_array('rev-parse', $command, true) => $head."\n",
            default => '',
        });
    });

    return $mirror;
}

it('reads only affected Git inputs and preserves or updates the correct published revisions', function (): void {
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => 'docs']);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $rewritten = str_repeat('c', 40);
    $head = $first;
    $original = [
        'docs/instituta.json' => '{"default_visibility":"public","trust_level":"reference"}',
        'docs/edited.md' => "# Edited\n\n## Change\n\nFirst.\n\n## Keep\n\nSame.",
        'docs/renamed.md' => "# Moved\n\nThe same content.",
        'docs/deleted.md' => "# Deleted\n\nThis will be removed.",
        'docs/links.md' => "# Links\n\n[old](renamed.md) [removed](deleted.md) [[New Target]]",
        'docs/untouched.md' => "# Untouched\n\n[keep](edited.md)",
        'outside.md' => "# Out of scope\n",
    ];
    $updated = array_diff_key($original, ['docs/renamed.md' => true, 'docs/deleted.md' => true]);
    $updated['docs/edited.md'] = str_replace('First.', 'Second.', $original['docs/edited.md']);
    $updated['docs/moved.md'] = $original['docs/renamed.md'];
    $updated['docs/new.md'] = "# New Target\n\nAvailable.";
    $forcedHistory = array_diff_key($updated, ['docs/new.md' => true]);
    $forcedHistory['docs/edited.md'] = str_replace('Second.', 'Third.', $updated['docs/edited.md']);
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated, $rewritten => $forcedHistory], [$second => $first], $head);
    $sync = app(SourceSyncService::class);
    config(['ai.embeddings.enabled' => true]);

    try {
        Queue::fake([EmbedItemSectionJob::class]);
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 6, 'items_upserted' => 5]);
        $items = Item::query()->where('source_id', $source->id)->get()->keyBy('path');
        expect($items['edited.md']->git_blob_sha)->toBe(sha1('blob '.strlen($original['docs/edited.md'])."\0".$original['docs/edited.md']));
        $links = ItemLink::query()->where('from_item_id', $items['links.md']->id)->get()->keyBy('target');
        $unrelated = ItemLink::query()->where('from_item_id', $items['untouched.md']->id)->sole();
        $revision = static fn (string $itemId): string => DB::table('vault_version_items')
            ->where('vault_version_id', VaultVersion::query()->where('organisation_id', $source->organisation_id)->orderByDesc('sequence')->whereNotNull('sequence')->firstOrFail()->id)
            ->where('item_id', $itemId)->value('item_revision_id');
        $untouchedRevision = $revision($items['untouched.md']->id);
        $priorLinkRevision = $revision($items['links.md']->id);
        $unchangedSection = $items['edited.md']->sections()->where('heading', 'Keep')->sole();

        Queue::fake([EmbedItemSectionJob::class]);
        $head = $second;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 3, 'items_upserted' => 3, 'issues' => []]);
        expect($items['renamed.md']->fresh()->path)->toBe('moved.md')
            ->and($items['renamed.md']->fresh()->visibility->value)->toBe('public')
            ->and($items['deleted.md']->fresh())->toBeNull()
            ->and($links['renamed.md']->fresh()->to_item_id)->toBe($items['renamed.md']->id)
            ->and($links['deleted.md']->fresh()->to_item_id)->toBeNull()
            ->and($links['New Target']->fresh()->to_item_id)->toBe(Item::query()->where('source_id', $source->id)->where('path', 'new.md')->sole()->id)
            ->and($unrelated->fresh()->getAttributes())->toBe($unrelated->getAttributes())
            ->and($revision($items['untouched.md']->id))->toBe($untouchedRevision)
            ->and($revision($items['links.md']->id))->not->toBe($priorLinkRevision);
        Queue::assertNotPushed(EmbedItemSectionJob::class, fn (EmbedItemSectionJob $job): bool => $job->itemSectionId === $unchangedSection->id);
        Queue::assertPushed(EmbedItemSectionJob::class, 2);

        $head = $rewritten;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 1, 'items_upserted' => 1])
            ->and($source->fresh()->last_synced_commit)->toBe($rewritten)
            ->and($links['New Target']->fresh()->to_item_id)->toBeNull()
            ->and($revision($items['untouched.md']->id))->toBe($untouchedRevision)
            ->and(Item::query()->where('source_id', $source->id)->count())->toBe(4);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('reindexes all items from a modified registry and screens an asset when only its sidecar changes', function (): void {
    Storage::fake('local');
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => 'docs']);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $third = str_repeat('c', 40);
    $head = $first;
    $logo = '<svg xmlns="http://www.w3.org/2000/svg" width="2" height="2"></svg>';
    $original = [
        'docs/registry.json' => '{"items":[{"name":"keep"},{"name":"drop"}]}',
        'docs/logo.svg' => $logo,
        'docs/logo.svg.meta.yml' => 'title: Original',
        'docs/stable.md' => '# Stable',
    ];
    $updated = [
        'docs/registry.json' => '{"items":[{"name":"keep"}]}',
        'docs/logo.svg.meta.yml' => 'title: coordinator@fixture.localhost',
        'docs/credential.md' => "# Example configuration\n\nDB_PASSWORD=synthetic-local-password",
    ] + $original;
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated, $third => []], [$second => $first, $third => $second], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect($sync->sync($source))->toMatchArray(['files_read' => 4, 'items_upserted' => 5]);
        $head = $second;
        $report = $sync->sync($source);
        expect($report)->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 4, 'items_upserted' => 2])
            ->and(array_column($report['skipped'], 'reason'))->toContain('secret_pii:email_address', 'secret_pii:env_assignment')
            ->and(Item::query()->where('source_id', $source->id)->orderBy('path')->pluck('path')->all())->toBe(['registry.json', 'registry/keep', 'stable.md']);

        $consent = Str::uuid7()->toString();
        $source->forceFill(['personal_data_consent_id' => $consent])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 5, 'items_upserted' => 4])
            ->and(Item::query()->where('source_id', $source->id)->where('path', 'logo.svg')->sole()->personal_data_consent_id)->toBe($consent);

        $head = $third;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'incremental', 'files_read' => 0, 'items_upserted' => 0, 'issues' => []])
            ->and(Item::query()->where('source_id', $source->id)->count())->toBe(0);
    } finally {
        File::deleteDirectory($mirror);
    }
});

it('re-screens unchanged Git blobs when the index settings or manifest change or a full sync is requested', function (): void {
    Queue::fake();
    $source = Source::factory()->create(['provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test/brain.git', 'path' => null]);
    $first = str_repeat('a', 40);
    $second = str_repeat('b', 40);
    $head = $first;
    $original = [
        'instituta.json' => '{"default_visibility":"public","trust_level":"reference"}',
        'version.md' => '# Version',
    ];
    $updated = ['instituta.json' => '{"default_visibility":"internal","trust_level":"authoritative"}'] + $original;
    $mirror = fakeIncrementalGitCheckout($source, [$first => $original, $second => $updated], [$second => $first], $head);
    $sync = app(SourceSyncService::class);

    try {
        expect($sync->sync($source)['files_read'])->toBe(2)
            ->and($sync->sync($source, isForced: false)['files_read'])->toBe(0);
        $source->forceFill(['maximum_trust_level' => TrustLevelEnum::Reference])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2])
            ->and(Item::query()->where('source_id', $source->id)->sole()->trust_level)->toBe(TrustLevelEnum::Reference);

        $report = $source->refresh()->last_sync_report;
        $report['git_index_fingerprint'] = 'old-reader';
        $source->forceFill(['last_sync_report' => $report])->save();
        expect($sync->sync($source, isForced: false))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2]);

        $head = $second;
        expect($sync->sync($source))->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2])
            ->and(Item::query()->where('source_id', $source->id)->sole()->visibility->value)->toBe('internal');

        $this->artisan('instituta:sync', ['source' => $source->id, '--full' => true])->assertSuccessful();
        expect($source->refresh()->last_sync_report)->toMatchArray(['git_sync_mode' => 'full', 'files_read' => 2]);

        $this->artisan('instituta:sync', ['source' => $source->id, '--full' => true, '--queue' => true])->assertSuccessful();
        Queue::assertPushed(SyncSourceJob::class, fn (SyncSourceJob $job): bool => $job->sourceId === $source->id && $job->uniqueId() === $source->id.':rebuild');
    } finally {
        File::deleteDirectory($mirror);
    }
});
