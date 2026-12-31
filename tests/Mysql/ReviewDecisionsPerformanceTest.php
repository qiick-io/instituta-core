<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\ValidatePreparedGapDecisionsAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\ProposalActionEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Jobs\PrepareGapReviewDecisionsJob;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\ApiKey;
use App\Models\Item;
use App\Models\ItemSection;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\Source;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../Support/gap-review-helpers.php';

const REVIEW_OPEN_PROPOSALS = 50_000;

/** Whole calls, with authentication and audit. The row budgets do not depend on the machine. */
const REVIEW_READ_BUDGET_SECONDS = 4.0;

const REVIEW_CONFIRM_BUDGET_SECONDS = 15.0;

/** A worker job applies at most one chunk, independently of the HTTP request. */
const REVIEW_WORKER_BUDGET_SECONDS = 15.0;

/** Proving access to every open proposal of the scope read sixteen rows for each. Counting lessons passes over each once. */
const REVIEW_CALL_BUDGET_ROWS = 2 * REVIEW_OPEN_PROPOSALS;

/** A page also counts the open proposals for its badge. */
const REVIEW_PAGE_BUDGET_ROWS = 3 * REVIEW_OPEN_PROPOSALS;

const REVIEW_MEMORY_BUDGET_BYTES = 48 * 1024 * 1024;

/** @param Closure(): mixed $call @return array{seconds: float, rows: int, disk: int} The best of three runs, so a busy machine does not decide. */
function reviewCost(Closure $call, int $runs = 3): array
{
    $status = static fn (string $name): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE '{$name}'"))->sum('Value');

    return collect(range(1, $runs))->map(static function () use ($call, $status): array {
        [$rows, $disk, $started] = [$status('Handler_read%'), $status('Created_tmp_disk_tables'), hrtime(true)];
        $call();

        return ['seconds' => (hrtime(true) - $started) / 1e9, 'rows' => $status('Handler_read%') - $rows, 'disk' => $status('Created_tmp_disk_tables') - $disk];
    })->sortBy('seconds')->first();
}

it('reads and confirms reviews within budget beside fifty thousand open proposals', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    Notification::fake();
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $native = app(ProvisionNativeSourceAction::class)->execute($this->organisation, $this->owner);
    $source = Source::factory()->for($this->organisation)->create();
    $this->plain = gapKey();

    $shared = ['scope_type' => ScopeTypeEnum::Organisation, 'scope_id' => $this->organisation->id, 'status' => ProposalStatusEnum::Open, 'proposed_by_principal_id' => $this->principal->id];
    $itemRow = Item::factory()->for($source)->make(['organisation_id' => $this->organisation->id, 'area' => 'inbox', 'visibility' => 'internal'])->getAttributes();
    $sectionRow = ItemSection::factory()->make(['item_id' => null, 'organisation_id' => $this->organisation->id, 'markdown' => '# Note', 'embedding_input_hash' => str_repeat('a', 64)])->getAttributes();
    $proposalRow = Proposal::factory()->for($this->organisation)->for($source)->make([...$shared, 'area' => null, 'action' => ProposalActionEnum::Update, 'body' => '# Changed'])->getAttributes();
    foreach (Collection::range(1, REVIEW_OPEN_PROPOSALS)->chunk(1000) as $numbers) {
        $rows = $numbers->map(static fn (int $number): array => ['id' => (string) Str::uuid7(), 'path' => "bulk/{$number}.md", 'stable_key' => 'bulk-'.$number, 'created_at' => now(), 'updated_at' => now()])->values()->all();
        DB::table('items')->insert(array_map(static fn (array $row): array => [...$itemRow, ...$row], $rows));
        DB::table('item_sections')->insert(array_map(static fn (array $row): array => [...$sectionRow, 'id' => (string) Str::uuid7(), 'item_id' => $row['id']], $rows));
        DB::table('proposals')->insert(array_map(static fn (array $row): array => [...$proposalRow, ...$row, 'id' => (string) Str::uuid7(), 'base_content_hash' => $itemRow['content_hash']], $rows));
    }
    // One item with many rivals: each of its proposals competes with all the others.
    DB::table('proposals')->whereIn('path', array_map(static fn (int $number): string => "bulk/{$number}.md", range(1, 500)))->update(['path' => 'bulk/1.md', 'stable_key' => 'bulk-1']);
    openGap('Something is missing', ['kind' => GapReportKindEnum::Missing]);
    $waiting = Proposal::factory()->for($this->organisation)->for($native)->count(20)->sequence(static fn ($sequence): array => ['path' => "fresh/{$sequence->index}.md"])->create([
        ...$shared, 'area' => 'inbox', 'action' => ProposalActionEnum::Create, 'body' => "# Note\n\nText.", 'client_kind' => 'web', 'frontmatter_changes' => null,
    ]);
    DB::statement('ANALYZE TABLE items, item_sections, proposals, gap_reports, resource_grants');

    // A position half way through the scope, as the tool would return it after many pages.
    $middle = Crypt::encryptString(json_encode([ApiKey::query()->sole()->id, null, $source->id, Proposal::query()->orderBy('id')->skip(25_000)->value('id')], JSON_THROW_ON_ERROR));

    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $costs = [
        'overview' => reviewCost(fn (): array => gapTool('instituta_reviews')),
        'second list' => reviewCost(fn (): array => gapTool('instituta_reviews', ['cursor' => $middle, 'source_id' => $source->id])),
        'risk filter' => reviewCost(fn (): array => gapTool('instituta_reviews', ['risk' => 'low'])),
        'details' => reviewCost(fn (): array => gapTool('instituta_reviews', ['proposal_ids' => $waiting->pluck('id')->all()])),
    ];
    $peak = memory_get_peak_usage() - $memory;

    $prepared = null;
    $costs['prepare'] = reviewCost(function () use ($waiting, &$prepared): void {
        $prepared = gapTool('instituta_review_prepare', ['decisions' => $waiting->map(static fn (Proposal $proposal): array => ['proposal_id' => $proposal->id, 'decision' => 'approve'])->all()]);
    }, 1);

    gapReviewer($this->owner)->refresh();
    $costs['web list page'] = reviewCost(fn (): TestResponse => $this->get(route('review.proposals.index'))->assertOk());
    $costs['web risk page'] = reviewCost(fn (): TestResponse => $this->get(route('review.proposals.index', ['risk' => 'low']))->assertOk());
    $costs['confirmation page'] = reviewCost(fn (): TestResponse => $this->get($prepared['confirm_url'])->assertOk());
    $entryIds = ReviewDecisionEntry::query()->orderBy('position')->pluck('id')->all();
    $setId = $prepared['decision_set_id'];
    $confirm = reviewCost(fn (): TestResponse => $this->post(route('review.decisions.confirm', $setId), ['entry_ids' => $entryIds])->assertRedirect()->assertSessionHasNoErrors(), 1);
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $setId);
    expect(ReviewDecisionSet::query()->findOrFail($setId)->state)->toBe(ReviewDecisionSetStateEnum::Queued)
        ->and(ReviewDecisionEntry::query()->whereNotNull('result')->count())->toBe(0);

    app()->instance('request', Request::create('/'));
    auth()->forgetGuards();
    $action = app(ConfirmReviewDecisionsAction::class);
    // The budget is for a full chunk, so its lock window must not end it early.
    $this->freezeTime();
    foreach (array_chunk($entryIds, ConfirmReviewDecisionsAction::CHUNK_SIZE) as $entries) {
        $worker = reviewCost(fn () => (new ProcessReviewDecisionsJob($setId))->handle($action), 1);
        expect($worker['seconds'])->toBeLessThan(REVIEW_WORKER_BUDGET_SECONDS)
            ->and(ReviewDecisionEntry::query()->whereIn('id', $entries)->where('result', 'applied')->count())->toBe(count($entries));
    }

    expect(ReviewDecisionEntry::query()->where('result', 'applied')->count())->toBe(20)
        ->and(ReviewDecisionSet::query()->findOrFail($setId)->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($confirm['seconds'])->toBeLessThan(REVIEW_CONFIRM_BUDGET_SECONDS)
        ->and($peak)->toBeLessThan(REVIEW_MEMORY_BUDGET_BYTES);
    foreach ($costs as $name => $cost) {
        expect($cost['seconds'])->toBeLessThan(REVIEW_READ_BUDGET_SECONDS, $name)->and($cost['rows'])->toBeLessThan(str_ends_with($name, ' page') ? REVIEW_PAGE_BUDGET_ROWS : REVIEW_CALL_BUDGET_ROWS, $name);
    }
});

it('prepares one thousand mixed gap decisions within the MCP database budget', function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('This budget is for the MySQL plans.');
    }

    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    Notification::fake();
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->plain = gapKey(scopes: ['brain:read', 'brain-review:write']);
    $source = Source::factory()->for($this->organisation)->github()->create(['remote_url' => 'https://github.com/example/knowledge']);
    $item = Item::factory()->for($source)->create(['organisation_id' => $this->organisation->id, 'visibility' => 'internal']);
    ItemSection::factory()->for($item)->create(['organisation_id' => $this->organisation->id, 'markdown' => 'A verified answer.']);
    $citation = gapCitation($item, 'verified answer');
    $original = openGap('Original gap');
    $unreachable = User::factory()->create();
    $unreachablePrincipal = app(GrantOrganisationAccessAction::class)->execute($unreachable, $this->organisation, RoleEnum::Guest);
    $blocked = null;
    $decisions = [];

    foreach (Collection::range(0, 999)->chunk(100) as $numbers) {
        $rows = [];
        foreach ($numbers as $number) {
            $id = (string) Str::uuid7();
            $blocked ??= $id;
            $rows[] = [
                'id' => $id,
                'organisation_id' => $this->organisation->id,
                'scope_type' => ScopeTypeEnum::Organisation->value,
                'scope_id' => $this->organisation->id,
                'reported_by_principal_id' => $number === 0 ? $unreachablePrincipal->id : $this->principal->id,
                'kind' => 'missing',
                'summary' => 'Explanation for '.hash('sha256', (string) $number),
                'related' => json_encode([gapRelated($item)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ];
            $decisions[] = ['gap_id' => $id, ...match (true) {
                $number < 700 => ['decision' => 'answer_only', 'gap_details' => ['answer' => 'A verified answer.', 'citations' => [$citation]]],
                $number < 800 => ['decision' => 'linked_pr', 'gap_details' => ['source_id' => $source->id, 'pr_url' => 'https://github.com/example/knowledge/pull/42']],
                $number < 900 => ['decision' => 'archive', 'gap_details' => ['reason' => 'duplicate', 'duplicate_of' => $original->id]],
                default => ['decision' => 'archive', 'gap_details' => ['reason' => 'obsolete']],
            }];
        }
        DB::table('gap_reports')->insert($rows);
    }

    $listing = reviewCost(fn (): TestResponse => gapMcp('tools/call', ['name' => 'instituta_gaps', 'arguments' => new stdClass])
        ->assertJsonPath('result.isError', false)->assertJsonCount(10, 'result.structuredContent.groups'), 1);
    expect($listing['seconds'])->toBeLessThan(REVIEW_READ_BUDGET_SECONDS);

    $setId = null;
    $prepare = reviewCost(function () use ($decisions, &$setId): void {
        $response = gapMcp('tools/call', ['name' => 'instituta_review_prepare', 'arguments' => ['decisions' => $decisions]])
            ->assertJsonPath('result.structuredContent.state', 'preparing')
            ->assertJsonPath('result.structuredContent.confirm_url', null);
        $setId = $response->json('result.structuredContent.decision_set_id');
    }, 1);
    expect($prepare['seconds'])->toBeLessThan(REVIEW_READ_BUDGET_SECONDS);
    Queue::assertPushed(PrepareGapReviewDecisionsJob::class, fn (PrepareGapReviewDecisionsJob $job): bool => $job->setId === $setId);
    expect(ReviewDecisionSet::query()->findOrFail($setId)->entries_count)->toBe(1000);

    app()->instance('request', Request::create('/'));
    auth()->forgetGuards();
    $validator = app(ValidatePreparedGapDecisionsAction::class);
    do {
        $worker = reviewCost(fn () => (new PrepareGapReviewDecisionsJob($setId))->handle($validator), 1);
        expect($worker['seconds'])->toBeLessThan(REVIEW_WORKER_BUDGET_SECONDS);
        $set = ReviewDecisionSet::query()->findOrFail($setId);
    } while ($set->state === ReviewDecisionSetStateEnum::Preparing);

    $ready = gapTool('instituta_reviews', ['decision_set_id' => $setId])['decision_set'];
    expect($ready['state'])->toBe('waiting')->and($ready['entries'])->toHaveCount(999)
        ->and($ready['refused'])->toHaveCount(1)
        ->and($ready['refused'][0])->toMatchArray(['gap_id' => $blocked, 'reason' => 'invalid_change'])
        ->and($ready['refused'][0]['message'])->toContain('reporter cannot read');
    gapReviewer($this->owner)->refresh();
    $this->get($ready['confirm_url'])->assertOk();
    $entryIds = $set->entries()->pluck('id')->all();
    $confirm = reviewCost(fn (): TestResponse => $this->post(route('review.decisions.confirm', $setId), ['entry_ids' => $entryIds])
        ->assertRedirect()->assertSessionHasNoErrors(), 1);
    expect($confirm['seconds'])->toBeLessThan(REVIEW_CONFIRM_BUDGET_SECONDS)
        ->and($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Queued)
        ->and(array_keys($set->fresh()->confirmation))->toBe($entryIds);
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $setId);
});
