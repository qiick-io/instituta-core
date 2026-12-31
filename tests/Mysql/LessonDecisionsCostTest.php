<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\PublishVaultSnapshotAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalStatusEnum;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;

require_once __DIR__.'/../Support/gap-review-helpers.php';

/** Run with LESSON_COST_LESSONS=20 or 76 and a MySQL test database. Prints the cost of applying the set. */
it('measures confirmed lesson approvals beside a large snapshot', function (): void {
    $lessonCount = (int) (getenv('LESSON_COST_LESSONS') ?: 0);
    if (DB::getDriverName() !== 'mysql' || $lessonCount === 0) {
        $this->markTestSkipped('A manual MySQL cost measurement.');
    }

    config(['instituta.mcp.enabled' => true]);
    Queue::fake();
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $company = Company::factory()->for($this->organisation)->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    app(SettingsContract::class)->set([AgentLessonService::OPEN_DRAFT_LIMIT => 50, AgentLessonService::DRAFT_BURST => 30, AgentLessonService::DRAFT_RATE_PER_HOUR => 200], ScopeRef::of('organisation', $this->organisation->id, $this->organisation->id));

    $source = Source::factory()->for($this->organisation)->create();
    $itemRow = Item::factory()->for($source)->make(['organisation_id' => $this->organisation->id, 'visibility' => 'internal'])->getAttributes();
    $ids = [];
    foreach (Collection::range(1, 3000)->chunk(500) as $numbers) {
        $rows = $numbers->map(static fn (int $n): array => [...$itemRow, 'id' => (string) Str::uuid7(), 'path' => "bulk/{$n}.md", 'stable_key' => "bulk-{$n}"])->values()->all();
        DB::table('items')->insert($rows);
        $ids = [...$ids, ...array_column($rows, 'id')];
    }
    app(PublishVaultSnapshotAction::class)->writeRevisions(VaultVersion::factory()->for($this->organisation)->create(['sequence' => 1, 'label' => 'instituta@v1']), $ids);

    $lessons = [];
    foreach (array_chunk(range(1, $lessonCount), 40) as $numbers) {
        $product = Product::factory()->for($company)->create();
        $native = app(ProvisionNativeSourceAction::class)->execute($product, $this->owner);
        app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $this->organisation->id));
        $evidence = LessonEvidenceFixture::create($native);
        $key = gapKey(overrides: ['scopeType' => ScopeTypeEnum::Product, 'scopeId' => $product->id]);
        foreach ($numbers as $i) {
            if ($i % 25 === 0) {
                // Stay within the hourly draft rate and burst of the organisation.
                $this->travel(2)->hours();
            }
            $response = gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
                'kind' => 'lesson', 'evidence' => [$evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
                'situation' => "A return reply number {$i} was drafted.", 'what_happened' => "The draft {$i} omitted a condition.", 'takeaway' => "Include condition {$i}.",
                'scope' => ['product_id' => $product->id], 'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'),
            ]], $key);
            expect($response->json('result.structuredContent.id'))->toBeString((string) $response->json('result.content.0.text'));
            $lessons[] = $response->json('result.structuredContent.id');
        }
    }

    app('request')->attributes->remove('instituta.api_key');
    $this->actingAs($this->owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'organisation', SessionPerimeterService::SESSION_SCOPE_ID => $this->organisation->id,
    ]);
    $this->from(route('review.proposals.index'))->post(route('review.decisions.store'), ['decision' => 'approve', 'proposal_ids' => $lessons])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    $entries = ReviewDecisionEntry::query()->where('review_decision_set_id', $set->id)->orderBy('position')->get();
    expect($entries)->toHaveCount($lessonCount);
    $this->post(route('review.decisions.confirm', $set), [
        'entry_ids' => $entries->pluck('id')->all(),
        'lesson_answers' => $entries->map(static fn ($entry): array => ['entry_id' => $entry->id, 'is_removing_check' => false, 'note' => null])->all(),
    ])->assertSessionHasNoErrors();

    app()->instance('request', Request::create('/'));
    auth()->forgetGuards();
    $status = static fn (string $name): int => (int) collect(DB::select("SHOW SESSION STATUS LIKE '{$name}'"))->sum('Value');
    $statements = [];
    DB::listen(static function (QueryExecuted $query) use (&$statements): void {
        $shape = preg_replace('/\s+/', ' ', substr($query->sql, 0, 100));
        $statements[$shape] ??= ['count' => 0, 'ms' => 0.0];
        $statements[$shape]['count']++;
        $statements[$shape]['ms'] += $query->time;
    });
    $before = VaultVersion::query()->count();
    $memberships = DB::table('vault_version_items')->count();
    $membershipBytes = static function (): int {
        DB::statement('ANALYZE TABLE vault_version_items');

        return (int) DB::scalar('SELECT data_length + index_length FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['vault_version_items']);
    };
    $bytesBefore = $membershipBytes();
    // The longest outermost transaction is the longest time a chunk held the organisation row.
    [$openedAt, $longestLock] = [null, 0.0];
    Event::listen(TransactionBeginning::class, static function (TransactionBeginning $event) use (&$openedAt): void {
        if ($event->connection->transactionLevel() === 1) {
            $openedAt = hrtime(true);
        }
    });
    Event::listen(TransactionCommitted::class, static function (TransactionCommitted $event) use (&$openedAt, &$longestLock): void {
        if ($event->connection->transactionLevel() === 0 && $openedAt !== null) {
            $longestLock = max($longestLock, (hrtime(true) - $openedAt) / 1e9);
        }
    });
    // travel() froze the clock. Let it run from there, as in production, so the chunk's lock window applies.
    $offsetSeconds = now()->getTimestamp() - time();
    // A plain DateTime: building a Carbon here would ask for the mocked time again.
    Carbon::setTestNow(static fn (): DateTimeImmutable => new DateTimeImmutable(sprintf('@%.6F', microtime(true) + $offsetSeconds)));
    [$rows, $tmp, $writes, $started] = [$status('Handler_read%'), $status('Created_tmp_tables'), $status('Handler_write'), hrtime(true)];
    memory_reset_peak_usage();
    $memory = memory_get_usage();
    $action = app(ConfirmReviewDecisionsAction::class);
    $jobs = 0;
    do {
        (new ProcessReviewDecisionsJob($set->id))->handle($action);
        $jobs++;
    } while (ReviewDecisionEntry::query()->where('review_decision_set_id', $set->id)->whereNull('result')->exists() && $jobs < 50);
    $seconds = (hrtime(true) - $started) / 1e9;

    uasort($statements, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
    $peakMemory = memory_get_peak_usage() - $memory;
    fwrite(STDERR, sprintf("lessons %d: jobs %d, %.2f s, longest transaction %.2f s, statements %d, rows read %d, rows written %d, tmp tables %d, new vault versions %d, new memberships %d, membership table +%.1f MiB, PHP peak +%.1f MiB\n",
        $lessonCount, $jobs, $seconds, $longestLock, array_sum(array_column($statements, 'count')), $status('Handler_read%') - $rows, $status('Handler_write') - $writes,
        $status('Created_tmp_tables') - $tmp, VaultVersion::query()->count() - $before, DB::table('vault_version_items')->count() - $memberships,
        ($membershipBytes() - $bytesBefore) / 1048576, $peakMemory / 1048576));
    foreach (array_slice($statements, 0, 12, true) as $shape => $cost) {
        fwrite(STDERR, sprintf("%5d x %8.1f ms  %s\n", $cost['count'], $cost['ms'], $shape));
    }

    expect(Proposal::query()->whereIn('id', $lessons)->where('status', ProposalStatusEnum::Accepted)->count())->toBe($lessonCount);
});
