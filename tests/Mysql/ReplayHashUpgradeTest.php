<?php

declare(strict_types=1);

use App\Actions\ForgetIdempotencyKeysAction;
use App\Data\ProposeBrainChangeData;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

afterEach(fn () => migrateAgainAfterwards());

const REPLAY_UPGRADE_DRAFTS = 2_000;

/** A draft is read once by the page of IDs, once with its text and once by its update, which checks the key again. */
const REPLAY_UPGRADE_READS_PER_DRAFT = 8;

it('resumes an interrupted hash upgrade and reads each open draft of an active key once', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Only MySQL commits each schema step on its own.');
    }

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create(['provider' => SourceProviderEnum::Native]);
    $active = ApiKey::factory()->create();
    $template = Proposal::factory()->for($organisation)->for($source)->make(['scope_id' => $organisation->id, 'area' => 'inbox', 'title' => 'Café',
        'action' => ProposalActionEnum::Create, 'status' => ProposalStatusEnum::Open, 'api_key_id' => $active->id, 'body' => str_repeat('Text "1"/é ', 500)])->getAttributes();
    $row = static fn (string $path, array $overrides = []): array => [...$template, 'id' => (string) Str::uuid7(), 'stable_key' => $path, 'path' => $path,
        'frontmatter_changes' => json_encode(['type' => 'rule', 'severity' => 'low']), 'created_at' => now(), 'updated_at' => now(), ...$overrides];
    foreach (Collection::range(1, REPLAY_UPGRADE_DRAFTS)->chunk(500) as $numbers) {
        DB::table('proposals')->insert($numbers->map(static fn (int $number): array => $row("open/{$number}.md"))->values()->all());
    }
    $skipped = [
        $row('skip/revoked.md', ['api_key_id' => ApiKey::factory()->create(['revoked_at' => now()])->id]),
        $row('skip/expired.md', ['api_key_id' => ApiKey::factory()->create(['expires_at' => now()->subMinute()])->id]),
        $row('skip/rejected.md', ['status' => ProposalStatusEnum::Rejected->value]),
        $row('skip/git.md', ['source_id' => Source::factory()->for($organisation)->create()->id]),
    ];
    DB::table('proposals')->insert($skipped);
    DB::statement('ANALYZE TABLE proposals, sources, api_keys');
    $hashed = static fn (): int => DB::table('proposals')->whereNotNull('replay_hash')->count();
    $migration = require database_path('migrations/2026_12_22_210000_add_replay_hash_to_proposals.php');
    $migration->down();

    // The process stops in the third batch, after MySQL committed the column, the index and two batches.
    $isInterrupted = false;
    $updates = 0;
    DB::listen(static function (QueryExecuted $query) use (&$isInterrupted, &$updates): void {
        if (! $isInterrupted && str_starts_with($query->sql, 'update `proposals`') && ++$updates === 120) {
            $isInterrupted = true;
            throw new RuntimeException('Interrupted.');
        }
    });
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'Interrupted.')->and($hashed())->toBe(100);

    // Or it stopped between the two schema steps.
    Schema::table('proposals', static fn (Blueprint $table) => $table->dropIndex('proposals_replay_index'));
    $status = static fn (string $name): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE '{$name}'"))->sum('Value');
    [$reads, $sorted] = [$status('Handler_read%'), $status('Sort_rows')];
    $migration->up();
    [$reads, $sorted] = [$status('Handler_read%') - $reads, $status('Sort_rows') - $sorted];

    $expected = static fn (string $path): string => (new ProposeBrainChangeData(ProposalActionEnum::Create, '', 'Café', $path, 'inbox', $template['body'], $source->id, type: 'rule', severity: 'low'))->replayHash();
    expect(Schema::hasIndex('proposals', 'proposals_replay_index'))->toBeTrue()
        ->and($hashed())->toBe(REPLAY_UPGRADE_DRAFTS)
        ->and(DB::table('proposals')->whereIn('id', array_column($skipped, 'id'))->whereNotNull('replay_hash')->exists())->toBeFalse()
        ->and(DB::table('proposals')->where('path', 'open/1.md')->value('replay_hash'))->toBe($expected('open/1.md'))
        ->and(DB::table('proposals')->where('path', 'open/'.REPLAY_UPGRADE_DRAFTS.'.md')->value('replay_hash'))->toBe($expected('open/'.REPLAY_UPGRADE_DRAFTS.'.md'))
        ->and($reads)->toBeLessThan(REPLAY_UPGRADE_READS_PER_DRAFT * REPLAY_UPGRADE_DRAFTS)
        // Only the schema lookups sort: the drafts come in key order.
        ->and($sorted)->toBeLessThan(intdiv(REPLAY_UPGRADE_DRAFTS, 10));
});

it('clears the hash of a draft the previous release decided and reads no open draft for it', function (ProposalStatusEnum $decision): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This regression exercises the MySQL sweep plan.');
    }

    $organisation = Organisation::factory()->create();
    $source = Source::factory()->for($organisation)->create(['provider' => SourceProviderEnum::Native]);
    $template = Proposal::factory()->for($organisation)->for($source)->make(['scope_id' => $organisation->id, 'action' => ProposalActionEnum::Create,
        'status' => ProposalStatusEnum::Open, 'api_key_id' => ApiKey::factory()->create()->id, 'replay_hash' => str_repeat('a', 64)])->getAttributes();
    $ids = [];
    foreach (range(1, REPLAY_UPGRADE_DRAFTS) as $number) {
        $ids[] = (string) Str::uuid7();
    }
    foreach (array_chunk($ids, 500) as $chunk) {
        DB::table('proposals')->insert(array_map(static fn (string $id): array => [...$template, 'id' => $id, 'stable_key' => $id, 'path' => $id.'.md',
            'created_at' => now()->subDay(), 'updated_at' => now()->subDay()], $chunk));
    }
    // The previous release clears the text and leaves the column it does not know. The key stays active.
    DB::table('proposals')->where('id', $ids[0])->update(['status' => $decision->value, 'body' => null]);
    DB::statement('ANALYZE TABLE proposals, api_keys');
    $before = DB::table('proposals')->where('id', $ids[0])->first();

    app(ForgetIdempotencyKeysAction::class)->forgetUnusableReplays();
    $after = DB::table('proposals')->where('id', $ids[0])->first();
    expect($after->replay_hash)->toBeNull()->and($after->updated_at)->toBe($before->updated_at)
        ->and(DB::table('proposals')->where('status', 'open')->whereNotNull('replay_hash')->count())->toBe(REPLAY_UPGRADE_DRAFTS - 1);

    // With nothing left to clear, the sweep that runs every minute reads next to nothing.
    $reads = static fn (): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE 'Handler_read%'"))->sum('Value');
    $started = $reads();
    app(ForgetIdempotencyKeysAction::class)->forgetUnusableReplays();
    expect($reads() - $started)->toBeLessThan(intdiv(REPLAY_UPGRADE_DRAFTS, 10));
})->with(['published' => ProposalStatusEnum::Accepted, 'rejected or withdrawn' => ProposalStatusEnum::Rejected]);
