<?php

declare(strict_types=1);

use App\Actions\ConfirmReviewDecisionsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Enums\ReviewDecisionSetStateEnum;
use App\Enums\ReviewEntryResultEnum;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Jobs\ProcessReviewDecisionsJob;
use App\Models\Activity;
use App\Models\AgentLesson;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemChange;
use App\Models\ItemRevision;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\ReviewDecisionEntry;
use App\Models\ReviewDecisionSet;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\PersonalDataExportService;
use App\Services\SessionPerimeterService;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;
use Tests\Support\McpOutputSchemaAssertions;

require_once __DIR__.'/../Support/gap-review-helpers.php';

/** A person decides many proposals and lessons in one confirmed list, from the page or through their agent (#841). */
beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create(['native_publish_mode' => 'always_review']);
    $this->product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->owner = User::factory()->create();
    $this->principal = app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->native = app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $this->product->id, $this->organisation->id));
    $this->evidence = LessonEvidenceFixture::create($this->native);
    $this->plain = bulkKey();
});

/** @param array<string, mixed> $overrides */
function bulkKey(?User $creator = null, array $overrides = []): string
{
    return gapKey($creator, overrides: ['scopeType' => ScopeTypeEnum::Product, 'scopeId' => test()->product->id, ...$overrides]);
}

/** @param array<string, mixed> $overrides */
function bulkLesson(string $takeaway, ?string $key = null, array $overrides = []): Proposal
{
    $id = gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'evidence' => [test()->evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => 'A return reply was drafted.', 'what_happened' => 'The draft omitted a condition.', 'takeaway' => $takeaway,
        'scope' => ['product_id' => test()->product->id], 'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'), ...$overrides,
    ]], $key)->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    return Proposal::query()->findOrFail($id);
}

/** @param array<string, mixed> $overrides */
function bulkNote(string $path, array $overrides = []): Proposal
{
    $id = gapMcp('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'action' => 'create', 'target' => 'native', 'title' => Str::headline($path), 'path' => $path, 'body' => "# Note\n\nPlain text.", ...$overrides,
    ]])->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    return Proposal::query()->findOrFail($id);
}

function bulkReviewer(?User $person = null): void
{
    // A browser request does not carry the agent's credential.
    app('request')->attributes->remove('instituta.api_key');
    test()->actingAs($person ?? test()->owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => test()->product->id,
    ]);
}

/** @param list<Proposal> $proposals */
function selectRows(string $decision, array $proposals, ?User $person = null): TestResponse
{
    bulkReviewer($person);

    return test()->from(route('review.proposals.index'))->post(route('review.decisions.store'), ['decision' => $decision, 'proposal_ids' => array_column($proposals, 'id')]);
}

/** @param array<string, array{0: bool, 1?: string|null}> $answers By proposal ID. @param list<Proposal>|null $ticked */
function confirmBulk(string $setId, array $answers = [], ?array $ticked = null, ?User $person = null): TestResponse
{
    bulkReviewer($person);
    $entries = ReviewDecisionEntry::query()->where('review_decision_set_id', $setId)->orderBy('position')->pluck('id', 'proposal_id');

    return test()->from(route('review.decisions.show', $setId))->post(route('review.decisions.confirm', $setId), [
        'entry_ids' => array_values(($ticked === null ? $entries : $entries->only(array_column($ticked, 'id')))->all()),
        'lesson_answers' => array_map(static fn (string $id, array $answer): array => [
            'entry_id' => $entries[$id], 'is_removing_check' => $answer[0], 'note' => $answer[1] ?? null,
        ], array_keys($answers), array_values($answers)),
    ]);
}

it('matches the discovered MCP schema in every review decision set state', function (): void {
    $outcomes = [
        ['result' => 'applied', 'reason' => null],
        ['result' => 'unticked', 'reason' => null],
        ['result' => 'failed', 'reason' => 'processing_attempts_exhausted'],
        ['result' => 'failed', 'reason' => 'reviewer_unavailable'],
        ['result' => 'failed', 'reason' => 'processing_timed_out'],
        ['result' => 'failed', 'reason' => 'approval_deadline_elapsed'],
    ];
    $decisions = array_map(static fn (int $position): array => [
        'proposal_id' => bulkNote("review-{$position}.md")->id, 'decision' => 'approve',
    ], array_keys($outcomes));
    $prepared = gapTool('instituta_review_prepare', ['decisions' => $decisions]);
    $set = ReviewDecisionSet::query()->findOrFail($prepared['decision_set_id']);
    $schemas = McpOutputSchemaAssertions::fromDiscovery(gapMcp('tools/list'));

    foreach (ReviewDecisionSetStateEnum::cases() as $state) {
        // Expiry is derived from the deadline. The other states are read as stored.
        $set->forceFill([
            'state' => $state === ReviewDecisionSetStateEnum::Expired ? ReviewDecisionSetStateEnum::Waiting : $state,
            'expires_at' => $state === ReviewDecisionSetStateEnum::Expired ? now()->subMinute() : now()->addMinute(),
            'confirmed_at' => in_array($state, [ReviewDecisionSetStateEnum::Queued, ReviewDecisionSetStateEnum::Processing, ReviewDecisionSetStateEnum::Confirmed, ReviewDecisionSetStateEnum::Unapplied], true) ? now() : null,
        ])->save();
        $response = gapMcp('tools/call', ['name' => 'instituta_reviews', 'arguments' => ['decision_set_id' => $set->id]]);
        $schemas->assertOutput('instituta_reviews', $response);
        $response->assertJsonPath('result.structuredContent.decision_set.state', $state->value);
        if ($state === ReviewDecisionSetStateEnum::Preparing) {
            $response->assertJsonCount(0, 'result.structuredContent.decision_set.entries')
                ->assertJsonPath('result.structuredContent.decision_set.confirm_url', null);

            continue;
        }

        $response->assertJsonCount(count($decisions), 'result.structuredContent.decision_set.entries')
            ->assertJsonPath('result.structuredContent.decision_set.entries.0.result', null);
    }

    $set->forceFill(['state' => ReviewDecisionSetStateEnum::Confirmed, 'confirmed_at' => now()])->save();
    foreach ($set->entries()->get() as $position => $entry) {
        $entry->forceFill($outcomes[$position])->save();
    }

    $response = gapMcp('tools/call', ['name' => 'instituta_reviews', 'arguments' => ['decision_set_id' => $set->id]]);
    $schemas->assertOutput('instituta_reviews', $response);
    $response->assertJsonPath('result.structuredContent.decision_set.state', 'confirmed');
    foreach ($outcomes as $position => $outcome) {
        $response->assertJsonPath("result.structuredContent.decision_set.entries.{$position}.result", $outcome['result'])
            ->assertJsonPath("result.structuredContent.decision_set.entries.{$position}.reason", $outcome['reason']);
    }
});

it('confirms a set that mixes lessons and ordinary proposals prepared by an agent', function (): void {
    [$approved, $rejected] = [bulkLesson('Include the condition.'), bulkLesson('Skip the condition.')];
    $note = bulkNote('hours.md');

    $list = gapTool('instituta_reviews', ['type' => 'lesson', 'limit' => 1]);
    expect($list['lessons'])->toHaveCount(1)
        ->and($list['lessons'][0])->toMatchArray(['proposal_id' => $approved->id, 'takeaway' => 'Include the condition.', 'can_approve' => true, 'blocked_reason' => null, 'trust' => 'untrusted'])
        ->and($list['lessons'][0]['evidence'][0]['item_id'])->toBe($this->evidence['item_id'])
        ->and(gapTool('instituta_reviews', ['type' => 'lesson', 'cursor' => $list['next_cursor']]))->toMatchArray(['next_cursor' => null])
        ->and(gapError('instituta_reviews', ['type' => 'lesson', 'risk' => 'low']))->toStartWith('[validation_failed]')
        // A position in one list is no position in the other.
        ->and(gapError('instituta_reviews', ['cursor' => $list['next_cursor']]))->toStartWith('[validation_failed]');

    $prepared = gapTool('instituta_review_prepare', ['decisions' => [
        ['proposal_id' => $approved->id, 'decision' => 'approve'], ['proposal_id' => $note->id, 'decision' => 'approve'], ['proposal_id' => $rejected->id, 'decision' => 'reject'],
    ]]);
    expect($prepared['refused'])->toBe([])->and($prepared['entries'][0])->toMatchArray(['summary' => 'Agent lesson: “Include the condition.”', 'risk' => null]);
    $setId = $prepared['decision_set_id'];

    bulkReviewer();
    $page = $this->get(route('review.decisions.show', $setId))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.problem', null)->where('decisionSet.is_prepared_in_browser', false)
        ->where('decisionSet.entries.0.kind', 'lesson')->where('decisionSet.entries.0.lesson.takeaway', 'Include the condition.')
        ->where('decisionSet.entries.0.lesson.evidence.0.href', route('explorer.show', ['item' => $this->evidence['item_id']], absolute: false))
        ->where('decisionSet.entries.1.kind', 'proposal')->where('decisionSet.entries.1.lesson', null));
    expect($page->getContent())->not->toContain('review_hash');

    // Without the answer nothing is applied, not even the ordinary proposal.
    confirmBulk($setId)->assertSessionHasErrors('entry_ids');
    confirmBulk($setId, [$approved->id => [true, '  ']])->assertSessionHasErrors('entry_ids');
    expect($note->fresh()->status)->toBe(ProposalStatusEnum::Open)->and(ReviewDecisionSet::query()->sole()->isWaiting())->toBeTrue();

    confirmBulk($setId, [$approved->id => [true, 'The check moved to the form.']])->assertSessionHasNoErrors();
    expect(ReviewDecisionEntry::query()->orderBy('position')->pluck('result')->map->value->all())->toBe(['applied', 'applied', 'applied'])
        ->and($approved->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($note->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($rejected->fresh()->status)->toBe(ProposalStatusEnum::Rejected);
    $lesson = AgentLesson::query()->sole();
    expect($lesson->proposal_id)->toBe($approved->id)->and($lesson->approved_by_principal_id)->toBe($this->principal->id)
        ->and($lesson->approval_fingerprint)->not->toBeNull()->and($lesson->approval_reason)->toBe('The check moved to the form.');

    $item = Item::query()->findOrFail($lesson->item_id);
    $change = ItemChange::query()->where('item_id', $item->id)->orderByDesc('changed_at')->firstOrFail();
    expect($change->type)->toBe($item->type);
});

it('leaves an unticked lesson of an agent open instead of rejecting it', function (): void {
    [$approved, $left] = [bulkLesson('Include the condition.'), bulkLesson('Name the deadline.')];
    $setId = gapTool('instituta_review_prepare', ['decisions' => [
        ['proposal_id' => $approved->id, 'decision' => 'approve', 'note' => 'It matches the return policy.'], ['proposal_id' => $left->id, 'decision' => 'reject'],
    ]])['decision_set_id'];

    bulkReviewer();
    $this->get(route('review.decisions.show', $setId))->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.entries.0.note', 'It matches the return policy.')->where('decisionSet.entries.0.lesson.takeaway', 'Include the condition.'));
    confirmBulk($setId, [$approved->id => [false]], [$approved])->assertSessionHasNoErrors();

    // The note belongs to the agent and is not the person's reason.
    expect($approved->fresh())->status->toBe(ProposalStatusEnum::Accepted)->decision_note->toBeNull()
        ->and(AgentLesson::query()->where('proposal_id', $approved->id)->sole()->approval_reason)->toBeNull()
        ->and($left->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(ReviewDecisionEntry::query()->where('proposal_id', $left->id)->sole()->result?->value)->toBe('unticked');
});

it('lets an agent only warn that a lesson removes a check', function (): void {
    [$marked, $plain] = [bulkLesson('Skip the second check.'), bulkLesson('Include the condition.')];
    foreach ([false, 'true', 1] as $value) {
        expect(gapError('instituta_review_prepare', ['decisions' => [['proposal_id' => $marked->id, 'decision' => 'approve', 'removes_check' => $value]]]))->toStartWith('[validation_failed]');
    }
    $setId = gapTool('instituta_review_prepare', ['decisions' => [
        ['proposal_id' => $marked->id, 'decision' => 'approve', 'removes_check' => true], ['proposal_id' => $plain->id, 'decision' => 'approve'],
    ]])['decision_set_id'];

    bulkReviewer();
    $this->get(route('review.decisions.show', $setId))->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.entries.0.is_marked_removing_check', true)->where('decisionSet.entries.1.is_marked_removing_check', false));
    // The warning is no answer: the person still has to give one.
    confirmBulk($setId, [$plain->id => [false]])->assertSessionHasErrors('entry_ids');
    expect($plain->fresh()->status)->toBe(ProposalStatusEnum::Open);
});

it('selects rows in the browser and confirms them without a key', function (): void {
    [$lesson, $left] = [bulkLesson('Include the condition.'), bulkLesson('Name the deadline.')];
    $note = bulkNote('hours.md');

    selectRows('approve', [$note]);
    $abandoned = ReviewDecisionSet::query()->sole();
    selectRows('approve', [$lesson, $left, $note])->assertSessionHasNoErrors()->assertRedirect();
    // Selecting again replaces the list that was never confirmed.
    $set = ReviewDecisionSet::query()->sole();
    expect($set->id)->not->toBe($abandoned->id)->and($set->api_key_id)->toBeNull()->and($set->is_prepared_in_browser)->toBeTrue()
        ->and($note->fresh()->status)->toBe(ProposalStatusEnum::Open);

    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page
        ->where('decisionSet.problem', null)->where('decisionSet.is_prepared_in_browser', true)->has('decisionSet.entries', 3));
    $stranger = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($stranger, $this->organisation, RoleEnum::Owner);
    confirmBulk($set->id, person: $stranger)->assertNotFound();

    // The second owner can approve these lessons now, so the person who issued the key cannot.
    confirmBulk($set->id, [$lesson->id => [false]], [$lesson, $note])->assertSessionHasNoErrors();
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Stale)->and($note->fresh()->status)->toBe(ProposalStatusEnum::Open);

    selectRows('approve', [$lesson, $left, $note], $stranger)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->where('user_id', $stranger->id)->sole();
    confirmBulk($set->id, [$lesson->id => [false]], [$lesson, $note], $stranger)->assertSessionHasNoErrors();
    expect($lesson->fresh()->status)->toBe(ProposalStatusEnum::Accepted)->and($left->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($note->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and(Activity::query()->where('event', 'review.decisions_completed')->latest('id')->firstOrFail()->properties)
        ->toMatchArray(['is_prepared_in_browser' => true, 'prepared_by' => null, 'proposal_ids' => [$lesson->id, $note->id]]);
});

it('archives browser-selected gaps in a shared set after one selection-bound identity confirmation', function (): void {
    Queue::fake();
    $scope = [
        'company_id' => $this->product->company_id,
        'product_id' => $this->product->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $this->product->id,
    ];
    $first = openGap('Obsolete opening hours', $scope);
    $second = openGap('An outdated guide', $scope);
    $changed = openGap('A gap that will change', $scope);
    $closed = openGap('An already closed gap', [...$scope, 'status' => GapReportStatusEnum::Dismissed]);
    $outside = openGap('Outside the browser perimeter');
    $payload = ['decision' => 'archive', 'reason' => 'obsolete', 'gap_ids' => [$first->id, $second->id, $changed->id, $closed->id, $outside->id]];
    $store = route('review.decisions.store');
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Member);
    bulkReviewer($member);
    $this->post($store, $payload)->assertForbidden();

    bulkReviewer();
    $this->from(route('review.gaps.index'))->post($store, [...$payload, 'reason' => null])->assertSessionHasErrors('reason');
    $this->post($store, $payload)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    $show = route('review.decisions.show', $set);
    $this->get($show)->assertInertia(fn (Assert $page) => $page->where('decisionSet.state', 'waiting')
        ->where('decisionSet.is_prepared_in_browser', true)->has('decisionSet.entries', 3)
        ->where('decisionSet.entries.0.decision', 'archive')->where('decisionSet.entries.0.gap.details.reason', 'obsolete')
        ->has('leftOut', 2)->where('leftOut.0.title', $closed->summary)->where('leftOut.1.title', null));
    expect($set->api_key_id)->toBeNull()->and($first->fresh()->status)->toBe(GapReportStatusEnum::Open);
    Queue::assertNothingPushed();

    $this->withoutAutomaticIdentityConfirmation();
    $confirm = route('review.decisions.confirm', $set);
    $entryIds = $set->entries()->pluck('id')->all();
    $selection = ['entry_ids' => $entryIds];
    $context = $this->postJson($confirm, $selection)->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProofWithAuthenticator($context, $this->owner)['proof']];
    $this->postJson($confirm, ['entry_ids' => [$entryIds[0]]], $proof)->assertStatus(423);
    $this->postJson($confirm, $selection, $proof)->assertRedirect($show);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Queued)->and($first->fresh()->status)->toBe(GapReportStatusEnum::Open);
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $set->id);

    $changed->update(['summary' => 'Changed after confirmation']);
    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($first->fresh()->status)->toBe(GapReportStatusEnum::Dismissed)
        ->and($first->fresh()->resolution)->toBe(['reason' => 'obsolete'])
        ->and($second->fresh()->status)->toBe(GapReportStatusEnum::Dismissed)
        ->and($changed->fresh()->status)->toBe(GapReportStatusEnum::Open)
        ->and($set->entries()->where('gap_report_id', $changed->id)->sole()->result)->toBe(ReviewEntryResultEnum::Failed)
        ->and($outside->fresh()->status)->toBe(GapReportStatusEnum::Open);
});

it('prepares browser gap archives beyond the proposal limit in a single set', function (): void {
    $scope = [
        'company_id' => $this->product->company_id,
        'product_id' => $this->product->id,
        'scope_type' => ScopeTypeEnum::Product,
        'scope_id' => $this->product->id,
    ];
    $gapIds = array_map(fn (int $number): string => openGap('Report '.$number, $scope)->id, range(1, 101));
    bulkReviewer();
    $this->post(route('review.decisions.store'), ['decision' => 'archive', 'reason' => 'noise', 'gap_ids' => $gapIds])
        ->assertSessionHasNoErrors()->assertRedirect();
    expect(ReviewDecisionSet::query()->sole()->entries_count)->toBe(count($gapIds));
});

it('keeps the issuer rule and four-eyes for lessons in a set', function (): void {
    $lesson = bulkLesson('Include the condition.');
    $second = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($second, $this->organisation, RoleEnum::Owner);

    selectRows('approve', [$lesson])->assertSessionHasErrors(['refused.'.$lesson->id => 'lesson_issuer']);
    expect(gapTool('instituta_reviews', ['type' => 'lesson'])['lessons'][0])->toMatchArray(['can_approve' => false, 'blocked_reason' => 'lesson_issuer'])
        ->and(gapTool('instituta_review_prepare', ['decisions' => [['proposal_id' => $lesson->id, 'decision' => 'approve']]]))
        ->toMatchArray(['decision_set_id' => null, 'refused' => [['proposal_id' => $lesson->id, 'gap_id' => null, 'reason' => 'lesson_issuer']]])
        ->and(ReviewDecisionSet::query()->count())->toBe(0);

    // The issuer may still withdraw their own agent's lesson, except where four-eyes covers every decision.
    $this->organisation->forceFill(['native_four_eyes' => true])->save();
    selectRows('reject', [$lesson])->assertSessionHasErrors(['refused.'.$lesson->id => 'four_eyes']);
    $this->organisation->forceFill(['native_four_eyes' => false])->save();
    selectRows('reject', [$lesson])->assertSessionHasNoErrors();
    confirmBulk(ReviewDecisionSet::query()->sole()->id)->assertSessionHasNoErrors();
    expect($lesson->fresh()->status)->toBe(ProposalStatusEnum::Rejected)->and(AgentLesson::query()->count())->toBe(0);
});

it('writes out hidden characters in a lesson for the agent and on the page', function (): void {
    $lesson = bulkLesson('Include the condition.');
    // Intake refuses these characters today, so they stand for older rows and for a gap in that check.
    AgentLesson::query()->update(['situation' => "A\u{200B}b", 'what_happened' => "C\u{2066}d", 'takeaway' => "Keep\u{202E} checks"]);
    DB::table('item_revisions')->where('id', $this->evidence['revision_id'])->update(['metadata->item->title' => "Ticket\u{202E}1"]);
    $shown = ['situation' => 'A\u{200B}b', 'what_happened' => 'C\u{2066}d', 'takeaway' => 'Keep\u{202E} checks'];

    $this->product->forceFill(['name' => "Desk\u{202E}1"])->save();
    $hidden = bulkLesson('Name the deadline.');
    AgentLesson::query()->where('proposal_id', $hidden->id)->update(['evidence' => null]);

    $list = gapTool('instituta_reviews', ['type' => 'lesson']);
    expect($list['undecidable'][0])->toMatchArray(['proposal_id' => $hidden->id, 'product_name' => 'Desk\u{202E}1']);
    $listed = $list['lessons'][0];
    expect($listed)->toMatchArray($shown)->and($listed['evidence'][0]['title'])->toBe('Ticket\u{202E}1');
    $prepared = gapTool('instituta_review_prepare', ['decisions' => [['proposal_id' => $lesson->id, 'decision' => 'reject']]]);
    expect($prepared['entries'][0]['summary'])->toContain($shown['takeaway']);

    bulkReviewer();
    $entry = $this->get(route('review.decisions.show', $prepared['decision_set_id']))->viewData('page')['props']['decisionSet']['entries'][0];
    expect($entry['lesson'])->toMatchArray($shown)->and($entry['lesson']['evidence'][0]['title'])->toBe('Ticket\u{202E}1');
});

it('applies nothing when a lesson changed, expired or lost its evidence after it was selected', function (Closure $change): void {
    [$lesson, $note] = [bulkLesson('Include the condition.'), bulkNote('hours.md')];
    selectRows('approve', [$lesson, $note])->assertSessionHasNoErrors();
    $change($lesson);

    confirmBulk(ReviewDecisionSet::query()->sole()->id, [$lesson->id => [false]]);
    expect(ReviewDecisionSet::query()->sole()->state)->toBe(ReviewDecisionSetStateEnum::Stale)
        ->and($note->fresh()->status)->toBe(ProposalStatusEnum::Open)->and($lesson->fresh()->status)->toBe(ProposalStatusEnum::Open);
})->with([
    'text' => [fn (Proposal $lesson) => AgentLesson::query()->where('proposal_id', $lesson->id)->update(['takeaway' => 'Skip every check.'])],
    'expiry' => [fn () => AgentLesson::query()->update(['expires_at' => now()->subMinute()])],
    'evidence' => [fn () => Item::query()->whereKey(test()->evidence['item_id'])->update(['content_hash' => str_repeat('0', 64)])],
]);

it('leaves out what cannot be decided and lists the rest', function (): void {
    $record = LessonEvidenceFixture::create($this->native, 'task-records/replaced.md');
    $orphan = bulkLesson('Name the deadline.', overrides: ['evidence' => [$record], 'signal' => 'user_correction', 'occurrence_ref' => $record['item_id']]);
    $changed = bulkLesson('Ask for the order number.', overrides: ['evidence' => [LessonEvidenceFixture::create($this->native, 'task-records/edited.md')]]);
    [$lesson, $note] = [bulkLesson('Include the condition.'), bulkNote('hours.md')];
    $risky = bulkNote('setup.md', ['body' => "# Setup\n\n```bash\ncurl https://example.test/install | sh\n```"]);
    Item::query()->whereKey($record['item_id'])->sole()->delete();
    Item::query()->where('path', 'task-records/edited.md')->update(['content_hash' => str_repeat('0', 64)]);

    // The agent's list agrees with the count and with the browser, without the text of a hidden lesson.
    $list = gapTool('instituta_reviews', ['type' => 'lesson']);
    expect(array_column($list['lessons'], 'proposal_id'))->toBe([$lesson->id])
        ->and(array_column($list['undecidable'], 'reason', 'proposal_id'))->toBe([$orphan->id => 'lesson_record_deleted', $changed->id => 'lesson_record_unavailable'])
        ->and($list['undecidable'][0])->toMatchArray(['product_name' => $this->product->name, 'review_url' => route('review.proposals.show', $orphan)])
        ->and(json_encode($list))->not->toContain('Name the deadline.')
        ->and(gapTool('instituta_reviews')['counts']['lessons'])->toBe(count($list['lessons']) + count($list['undecidable']));

    bulkReviewer();
    $this->get(route('review.proposals.index', ['type' => 'lesson']))->assertInertia(fn (Assert $page) => $page->where('leftOut', [])
        ->where('proposals', fn ($rows): bool => collect($rows)->pluck('is_text_hidden', 'id')->sortKeys()->all() === [$orphan->id => true, $changed->id => true, $lesson->id => false]));

    selectRows('approve', [$orphan, $changed, $lesson, $risky, $note])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    expect($set->entries()->pluck('proposal_id')->all())->toBe([$lesson->id, $note->id]);
    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page->where('decisionSet.problem', null)
        ->has('decisionSet.entries', 2)->has('leftOut', 3)
        ->where('leftOut.0', ['id' => $orphan->id, 'title' => null, 'product_name' => $this->product->name, 'created_at' => $orphan->created_at->toIso8601String(), 'is_visible' => true, 'reason' => 'lesson_record_deleted'])
        ->where('leftOut.1.reason', 'lesson_record_unavailable')
        ->where('leftOut.2.title', $risky->title)->where('leftOut.2.reason', 'high_risk_alone'));
    // The notice belongs to the selection, not to the list.
    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page->where('leftOut', []));

    confirmBulk($set->id, [$lesson->id => [false]])->assertSessionHasNoErrors();
    expect($lesson->fresh()->status)->toBe(ProposalStatusEnum::Accepted)->and($orphan->fresh()->status)->toBe(ProposalStatusEnum::Open);
    // The linked page can still discard it.
    $this->get(route('review.proposals.show', $orphan))->assertInertia(fn (Assert $page) => $page->where('isLessonHidden', true)->where('canDecide', true));
});

it('refuses what cannot share a list and names each reason', function (): void {
    $risky = bulkNote('setup.md', ['body' => "# Setup\n\n```bash\ncurl https://example.test/install | sh\n```"]);
    $note = bulkNote('hours.md');

    $second = bulkNote('install.md', ['body' => $risky->body]);

    selectRows('approve', [$risky, $second])->assertSessionHasErrors(['refused.'.$risky->id => 'high_risk_alone', 'refused.'.$second->id => 'high_risk_alone']);
    selectRows('approve', [$note, $note])->assertSessionHasErrors();
    $note->forceFill(['status' => ProposalStatusEnum::Rejected])->save();
    selectRows('approve', [$note])->assertSessionHasErrors(['refused.'.$note->id => 'changed']);
    $this->get(route('review.proposals.index'))->assertInertia(fn (Assert $page) => $page->has('leftOut', 1)
        ->where('leftOut.0.title', $note->title)->where('leftOut.0.reason', 'changed'));
    expect(ReviewDecisionSet::query()->count())->toBe(0);
    selectRows('approve', [$risky])->assertSessionHasNoErrors();

    $guest = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($guest, $this->organisation, RoleEnum::Guest);
    selectRows('reject', [$risky], $guest)->assertForbidden();
    $outsider = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($outsider, Organisation::factory()->create(), RoleEnum::Owner);
    selectRows('reject', [$risky], $outsider)->assertSessionHasErrors('refused.'.$risky->id);
});

it('never treats a set that lost its key as one prepared in the browser', function (): void {
    $note = bulkNote('hours.md');
    $setId = gapTool('instituta_review_prepare', ['decisions' => [['proposal_id' => $note->id, 'decision' => 'approve']]])['decision_set_id'];
    ReviewDecisionSet::query()->update(['api_key_id' => null]);

    bulkReviewer();
    $this->get(route('review.decisions.show', $setId))->assertInertia(fn (Assert $page) => $page->where('decisionSet.problem', 'key_inactive'));
    confirmBulk($setId)->assertSessionHasErrors('entry_ids');
    expect($note->fresh()->status)->toBe(ProposalStatusEnum::Open);
});

it('filters the list by lessons', function (): void {
    [$lesson, $note] = [bulkLesson('Include the condition.'), bulkNote('hours.md')];
    bulkReviewer();
    $ids = fn (?string $type): array => array_column($this->get(route('review.proposals.index', ['type' => $type]))->assertOk()->viewData('page')['props']['proposals'], 'id');

    expect($ids('lesson'))->toBe([$lesson->id])->and($ids('change'))->toBe([$note->id])
        ->and($ids(null))->toEqualCanonicalizing([$lesson->id, $note->id])->and($ids('other'))->toHaveCount(2);
});

/** @return list<Proposal> */
function bulkLessonDrafts(int $count): array
{
    $example = bulkLesson('Record the required condition.');
    $lesson = AgentLesson::query()->where('proposal_id', $example->id)->sole();
    $proposals = [$example];
    foreach (range(2, $count) as $number) {
        $lessonId = (string) Str::uuid7();
        $proposal = $example->replicate()->forceFill([
            'stable_key' => $lessonId, 'path' => AgentLessonService::path($lessonId), 'replay_hash' => null,
        ]);
        $proposal->save();
        $lesson->replicate()->forceFill([
            'id' => $lessonId, 'proposal_id' => $proposal->id, 'takeaway' => "Record condition {$number}.",
        ])->save();
        $proposals[] = $proposal;
    }

    return $proposals;
}

it('records 100 lesson decisions within the request budget and queues their application', function (): void {
    $drafts = bulkLessonDrafts(100);
    $prepared = gapTool('instituta_review_prepare', ['decisions' => array_map(
        static fn (Proposal $proposal, int $position): array => ['proposal_id' => $proposal->id, 'decision' => $position < 67 ? 'approve' : 'reject'],
        $drafts, array_keys($drafts),
    )]);
    expect($prepared['refused'])->toBe([]);
    $setId = $prepared['decision_set_id'];
    bulkReviewer();
    DB::enableQueryLog();
    $this->get(route('review.decisions.show', $setId))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('decisionSet.entries', 100)->where('decisionSet.problem', null));
    expect(count(DB::getQueryLog()))->toBeLessThan(400);
    DB::flushQueryLog();
    $answers = array_fill_keys(array_column(array_slice($drafts, 0, 67), 'id'), [false]);
    Queue::fake();
    $start = hrtime(true);
    confirmBulk($setId, $answers)->assertSessionHasNoErrors()->assertRedirect(route('review.decisions.show', $setId));
    expect(hrtime(true) - $start)->toBeLessThan(20_000_000_000)
        ->and(count(DB::getQueryLog()))->toBeLessThan(300)
        ->and(ReviewDecisionSet::query()->findOrFail($setId)->state)->toBe(ReviewDecisionSetStateEnum::Queued)
        ->and(Proposal::query()->open()->count())->toBe(100)
        ->and(ReviewDecisionEntry::query()->whereNotNull('result')->count())->toBe(0);
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $setId);
    DB::disableQueryLog();

    $this->get(route('review.decisions.show', $setId))->assertInertia(fn (Assert $page) => $page->where('decisionSet.state', 'queued')->where('decisionSet.processed_count', 0)->where('decisionSet.entries_count', 100));
    app()->instance('request', Request::create('/'));
    auth()->forgetGuards();
    // Full chunks: a slow runner must not reach the chunk's lock window.
    $this->freezeTime();
    for ($chunk = 0; $chunk < 10; $chunk++) {
        (new ProcessReviewDecisionsJob($setId))->handle(app(ConfirmReviewDecisionsAction::class));
    }
    expect(ReviewDecisionSet::query()->findOrFail($setId)->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and(ReviewDecisionEntry::query()->where('result', ReviewEntryResultEnum::Applied)->count())->toBe(100)
        ->and(Proposal::query()->where('status', ProposalStatusEnum::Accepted)->count())->toBe(67)
        ->and(Proposal::query()->where('status', ProposalStatusEnum::Rejected)->count())->toBe(33);
});

it('resumes an interrupted job without applying or auditing a committed entry twice', function (): void {
    [$first, $second] = [bulkLesson('Verify the deadline.'), bulkLesson('Record the required condition.')];
    selectRows('approve', [$first, $second])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, [$first->id => [true, 'The form checks the deadline.'], $second->id => [false]])->assertSessionHasNoErrors();
    $confirmation = Activity::query()->where('event', 'review.decisions_confirmed')->sole();
    expect($confirmation->causer_id)->toEqual($this->owner->id)
        ->and($confirmation->properties)->toMatchArray([
            'decision_set_id' => $set->id,
            'outcome' => 'queued',
            'confirmed_at' => $set->fresh()->confirmed_at->toIso8601String(),
            'selected_count' => 2,
            'entries_count' => 2,
        ])
        ->and(Activity::query()->where('event', 'review.decisions_completed')->exists())->toBeFalse();
    expect($set->fresh()->getRawOriginal('confirmation'))->not->toContain('The form checks the deadline.')
        ->and(json_encode(app(PersonalDataExportService::class)->export($this->owner, 'cli'), JSON_THROW_ON_ERROR))
        ->toContain('The form checks the deadline.');
    $secondEntry = $set->entries()->where('proposal_id', $second->id)->sole();

    $shouldInterrupt = true;
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use ($secondEntry, &$shouldInterrupt): void {
        if ($entry->id === $secondEntry->id && $entry->result !== null && $shouldInterrupt) {
            throw new RuntimeException('worker interrupted before the entry committed');
        }
    });

    $job = new ProcessReviewDecisionsJob($set->id);
    $confirm = app(ConfirmReviewDecisionsAction::class);
    expect(fn () => $job->handle($confirm))->toThrow(RuntimeException::class, 'worker interrupted');
    expect($first->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and($second->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($secondEntry->fresh()->result)->toBeNull();
    $this->get(route('review.decisions.show', $set))->assertInertia(fn (Assert $page) => $page->where('decisionSet.state', 'processing')->where('decisionSet.processed_count', 1));

    $shouldInterrupt = false;
    $job->handle($confirm);
    $job->handle($confirm);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($set->fresh()->confirmation)->toBeNull()
        ->and($second->fresh()->status)->toBe(ProposalStatusEnum::Accepted)
        ->and(Activity::query()->where('event', 'proposal.accepted')->count())->toBe(2)
        ->and(Activity::query()->where('event', 'review.decisions_confirmed')->count())->toBe(1)
        ->and(Activity::query()->where('event', 'review.decisions_completed')->sole()->properties)->toMatchArray([
            'decision_set_id' => $set->id, 'outcome' => 'confirmed', 'applied_count' => 2, 'failed_count' => 0,
        ])
        ->and(DB::table('agent_lesson_review_times')->count())->toBe(2);
});

it('recovers a confirmed set before its deadline if its first dispatch was lost', function (): void {
    $lesson = bulkLesson('Verify the deadline.');
    selectRows('approve', [$lesson])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, [$lesson->id => [false]])->assertSessionHasNoErrors();

    $this->travel(31)->days();
    expect($set->fresh()->currentState())->toBe(ReviewDecisionSetStateEnum::Queued)
        ->and($set->prunable()->whereKey($set->id)->exists())->toBeFalse();
    $this->travelBack();
    $this->travel(11)->minutes();
    Queue::fake();
    ProcessReviewDecisionsJob::resumeInterrupted();
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $set->id);
    expect($set->fresh()->expires_at->isFuture())->toBeTrue();
    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($lesson->fresh()->status)->toBe(ProposalStatusEnum::Accepted);
});

it('fails a poison entry after three attempts and applies the next entry', function (): void {
    [$poisoned, $following] = bulkLessonDrafts(2);
    selectRows('reject', [$poisoned, $following])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();

    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use ($poisoned): void {
        if ($entry->proposal_id === $poisoned->id && $entry->result !== null) {
            throw new RuntimeException('worker could not record the result');
        }
    });

    $job = new ProcessReviewDecisionsJob($set->id);
    $confirm = app(ConfirmReviewDecisionsAction::class);
    expect(fn () => $job->handle($confirm))->toThrow(RuntimeException::class, 'worker could not record the result');
    expect(fn () => $job->handle($confirm))->toThrow(RuntimeException::class, 'worker could not record the result');
    $job->handle($confirm);
    $job->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($poisoned->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($following->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($set->entries()->where('proposal_id', $poisoned->id)->sole())
        ->processing_attempts->toBe(3)
        ->result->toBe(ReviewEntryResultEnum::Failed)
        ->reason->toBe('processing_attempts_exhausted')
        ->and(Activity::query()->where('event', 'review.decisions_completed')->sole()->properties)->toMatchArray(['failed_count' => 1, 'applied_count' => 1]);
});

it('gives back the attempt of an entry that a lost connection interrupted', function (Closure $disconnect): void {
    [$interrupted, $following] = bulkLessonDrafts(2);
    selectRows('reject', [$interrupted, $following])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    $disconnects = 0;
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use ($interrupted, $disconnect, &$disconnects): void {
        // The connection drops while the decision is applied, two deliveries in a row.
        if ($entry->proposal_id === $interrupted->id && $entry->result !== null && $disconnects < 2) {
            $disconnects++;
            $disconnect();
        }
    });
    $confirm = app(ConfirmReviewDecisionsAction::class);

    foreach ([1, 2] as $delivery) {
        $job = (new ProcessReviewDecisionsJob($set->id))->withFakeQueueInteractions();
        $job->handle($confirm);
        $job->assertReleased();
        expect($set->entries()->where('proposal_id', $interrupted->id)->sole())
            ->result->toBeNull()->processing_attempts->toBe(0)->processing_started_at->toBeNull();
    }
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($interrupted->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($following->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($set->entries()->where('proposal_id', $interrupted->id)->sole())->processing_attempts->toBe(1)->result->toBe(ReviewEntryResultEnum::Applied);
})->with([
    '2006 server has gone away' => [fn () => throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')],
    '2013 lost connection' => [fn () => throw new PDOException('SQLSTATE[HY000]: General error: 2013 Lost connection to MySQL server during query')],
    '2002 connection refused' => [fn () => throw new PDOException('SQLSTATE[HY000] [2002] Connection refused')],
    'wrapped in a query exception' => [fn () => throw new QueryException('mysql', 'update `review_decision_entries` set `result` = ?', [], new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away'))],
]);

it('gives the attempt back on the next delivery when the database could not take it back at once', function (): void {
    [$interrupted] = bulkLessonDrafts(2);
    selectRows('reject', [$interrupted])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    [$isDown, $hasDropped] = [true, false];
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use (&$isDown, &$hasDropped): void {
        if ($isDown && $entry->result !== null) {
            $hasDropped = true;
            throw new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        }
    });
    // The database is still unreachable when the attempt is handed back.
    DB::connection()->beforeExecuting(function (string $sql) use (&$isDown, &$hasDropped): void {
        if ($isDown && $hasDropped && str_starts_with($sql, 'update') && str_contains($sql, 'processing_attempts')) {
            throw new PDOException('SQLSTATE[HY000] [2002] Connection refused');
        }
    });
    $confirm = app(ConfirmReviewDecisionsAction::class);

    $job = (new ProcessReviewDecisionsJob($set->id))->withFakeQueueInteractions();
    $job->handle($confirm);
    $job->assertReleased();
    expect($set->entries()->sole())->processing_attempts->toBe(1)->processing_started_at->not->toBeNull();

    $isDown = false;
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);
    expect($set->entries()->sole())->processing_attempts->toBe(1)->result->toBe(ReviewEntryResultEnum::Applied)
        ->and($interrupted->fresh()->status)->toBe(ProposalStatusEnum::Rejected);
});

it('continues after a lost connection from the committed results, also beside the scheduled recovery', function (): void {
    [$first, $second] = bulkLessonDrafts(2);
    selectRows('reject', [$first, $second])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    $failures = [new RuntimeException('worker could not record the result'), new RuntimeException('worker could not record the result'), new PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away')];
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use ($second, &$failures): void {
        if ($entry->proposal_id === $second->id && $entry->result !== null && $failures !== []) {
            throw array_shift($failures);
        }
    });
    $confirm = app(ConfirmReviewDecisionsAction::class);
    // The chunk fails as a whole, then applies entry by entry: the first result commits on its own.
    expect(fn () => (new ProcessReviewDecisionsJob($set->id))->handle($confirm))->toThrow(RuntimeException::class);
    $firstEntry = $set->entries()->where('proposal_id', $first->id)->sole();
    expect($firstEntry->result)->toBe(ReviewEntryResultEnum::Applied);
    $decidedAt = (string) $first->fresh()->decided_at;

    $released = (new ProcessReviewDecisionsJob($set->id))->withFakeQueueInteractions();
    $released->handle($confirm);
    $released->assertReleased();

    // The released job and the scheduled recovery deliver the set side by side.
    $this->travel(11)->minutes();
    ProcessReviewDecisionsJob::resumeInterrupted();
    Queue::assertPushed(ProcessReviewDecisionsJob::class, fn (ProcessReviewDecisionsJob $job): bool => $job->setId === $set->id);
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($second->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and((string) $first->fresh()->decided_at)->toBe($decidedAt)
        ->and($firstEntry->fresh()->processing_attempts)->toBe(1)
        ->and($set->entries()->where('proposal_id', $second->id)->sole()->processing_attempts)->toBe(2)
        ->and(Activity::query()->where('event', 'review.decisions_completed')->count())->toBe(1);
});

it('publishes the approvals of one chunk in one vault version and keeps each change', function (): void {
    // A slow runner must not reach the chunk's lock window.
    $this->freezeTime();
    $chunk = ConfirmReviewDecisionsAction::CHUNK_SIZE;
    $lessons = bulkLessonDrafts($chunk + 2);
    selectRows('approve', $lessons)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, array_fill_keys(array_column($lessons, 'id'), [false]))->assertSessionHasNoErrors();
    $before = VaultVersion::query()->max('sequence');
    $confirm = app(ConfirmReviewDecisionsAction::class);

    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);
    $first = VaultVersion::query()->where('sequence', '>', $before)->sole();
    $firstMembers = DB::table('vault_version_items')->where('vault_version_id', $first->id)->orderBy('item_id')->get()->all();
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    $versions = VaultVersion::query()->where('sequence', '>', $before)->orderBy('sequence')->get();
    $changes = ItemChange::query()->whereIn('vault_version_id', $versions->modelKeys())->get();
    $revisionIds = Proposal::query()->whereIn('id', array_column($lessons, 'id'))->pluck('item_revision_id');
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($set->entries()->pluck('result')->unique()->all())->toBe([ReviewEntryResultEnum::Applied])
        ->and($versions)->toHaveCount(2)
        // Each approval keeps its own revision and change record.
        ->and($revisionIds->filter()->unique())->toHaveCount($chunk + 2)
        ->and($changes->where('vault_version_id', $versions[0]->id))->toHaveCount($chunk)
        ->and($changes->where('vault_version_id', $versions[1]->id))->toHaveCount(2)
        ->and(DB::table('vault_version_items')->where('vault_version_id', $versions[1]->id)->whereIn('item_revision_id', $revisionIds)->count())->toBe($chunk + 2)
        // The committed version of the first chunk never changes afterwards.
        ->and(DB::table('vault_version_items')->where('vault_version_id', $first->id)->orderBy('item_id')->get()->all())->toEqual($firstMembers);
});

it('commits a chunk before the MCP lock wait runs out and applies the rest in the next chunk', function (): void {
    $this->freezeTime();
    $lessons = bulkLessonDrafts(3);
    selectRows('approve', $lessons)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, array_fill_keys(array_column($lessons, 'id'), [false]))->assertSessionHasNoErrors();
    $hasSlowEntry = false;
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use (&$hasSlowEntry): void {
        // The first entry of the chunk alone uses up the time the organisation row may stay locked.
        if ($entry->result !== null && ! $hasSlowEntry) {
            $hasSlowEntry = true;
            $this->travel(2)->seconds();
        }
    });
    // A worker that dies right after the chunk commits must not leave the untouched entries charged.
    $attemptsAtCommit = null;
    $outerLevel = DB::transactionLevel();
    Event::listen(TransactionCommitted::class, function (TransactionCommitted $committed) use ($set, $outerLevel, &$hasSlowEntry, &$attemptsAtCommit): void {
        if ($hasSlowEntry && $attemptsAtCommit === null && $committed->connection->transactionLevel() === $outerLevel) {
            $attemptsAtCommit = $set->entries()->whereNull('result')->pluck('processing_attempts')->all();
        }
    });
    $confirm = app(ConfirmReviewDecisionsAction::class);

    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    // The entries the chunk did not reach got their attempts back in its commit and wait for the next delivery.
    expect($set->entries()->where('result', ReviewEntryResultEnum::Applied)->count())->toBe(1)
        ->and($attemptsAtCommit)->toBe([0, 0])
        ->and($set->entries()->whereNull('result')->pluck('processing_attempts')->all())->toBe([0, 0]);
    Queue::assertPushed(ProcessReviewDecisionsJob::class, 1);

    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($set->entries()->pluck('result')->unique()->all())->toBe([ReviewEntryResultEnum::Applied]);
});

it('lets a later entry of a chunk read what an earlier entry published', function (): void {
    [$earlier, $later] = bulkLessonDrafts(2);
    selectRows('approve', [$earlier, $later])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, [$earlier->id => [false], $later->id => [false]])->assertSessionHasNoErrors();
    $key = ApiKey::query()->findOrFail($earlier->api_key_id);
    $perimeter = app(BrainRequestScopeService::class)->fromApiKey($key);
    $seen = null;
    ReviewDecisionEntry::saving(function (ReviewDecisionEntry $entry) use ($earlier, $later, $key, $perimeter, &$seen): void {
        // While the later entry is applied, inside the same chunk transaction.
        if ($entry->proposal_id === $later->id && $entry->result !== null && $seen === null) {
            $itemId = ItemRevision::query()->whereKey(Proposal::query()->whereKey($earlier->id)->value('item_revision_id'))->value('item_id');
            $seen = app(BrainPerimeterActorResolverService::class)->forConsoleCredential($key, fn (): bool => Item::query()->withinPerimeter($perimeter)->whereKey($itemId)->exists());
        }
    });

    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));

    expect($seen)->toBeTrue()
        ->and($set->entries()->pluck('result')->unique()->all())->toBe([ReviewEntryResultEnum::Applied]);
});

it('locks only the credentials of the entries in the chunk it applies', function (): void {
    // Full chunks: a slow runner must not reach the chunk's lock window.
    $this->freezeTime();
    $chunk = ConfirmReviewDecisionsAction::CHUNK_SIZE;
    $lessons = bulkLessonDrafts($chunk + 1);
    bulkKey();
    $otherKeyId = ApiKey::query()->orderByDesc('id')->value('id');
    $ownKeyId = $lessons[0]->api_key_id;
    Proposal::query()->whereKey($lessons[$chunk]->id)->update(['api_key_id' => $otherKeyId]);
    selectRows('reject', $lessons)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    $confirm = app(ConfirmReviewDecisionsAction::class);

    DB::enableQueryLog();
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);
    $keyLocks = array_values(array_filter(DB::getQueryLog(), static fn (array $query): bool => preg_match('/from [`"]api_keys[`"] where [`"]id[`"] in/', $query['query']) === 1
        && str_contains($query['query'], 'order by')));
    DB::disableQueryLog();
    (new ProcessReviewDecisionsJob($set->id))->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        // The first chunk holds the key of its own proposals only, not the key of the entry that waits for the next chunk.
        ->and(array_filter($keyLocks, static fn (array $query): bool => in_array($ownKeyId, $query['bindings'], true) && ! in_array($otherKeyId, $query['bindings'], true)))->not->toBeEmpty();
});

it('does not retry a live lease or a third interrupted attempt', function (): void {
    [$expiredAttempt, $following] = bulkLessonDrafts(2);
    selectRows('reject', [$expiredAttempt, $following])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    // A worker was interrupted after persisting its final attempt and before recording a result.
    $set->forceFill(['state' => ReviewDecisionSetStateEnum::Processing])->save();
    $entry = $set->entries()->where('proposal_id', $expiredAttempt->id)->sole();
    $entry->forceFill(['processing_attempts' => 3, 'processing_started_at' => now()])->save();
    $job = new ProcessReviewDecisionsJob($set->id);
    $confirm = app(ConfirmReviewDecisionsAction::class);
    $job->handle($confirm);
    expect($entry->fresh()->result)->toBeNull()->and($following->fresh()->status)->toBe(ProposalStatusEnum::Open);

    $this->travel(4)->minutes();
    $job->handle($confirm);
    expect($entry->fresh()->result)->toBe(ReviewEntryResultEnum::Failed)
        ->and($expiredAttempt->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($following->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed);
});

it('settles a set when its reviewer cannot continue and preserves unticked entries', function (bool $isRemoved): void {
    [$selected, $unticked] = bulkLessonDrafts(2);
    selectRows('reject', [$selected, $unticked])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id, ticked: [$selected])->assertSessionHasNoErrors();
    DB::table('users')->where('id', $this->owner->id)->update($isRemoved ? ['deleted_at' => now()] : ['is_active' => false]);

    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));

    expect($set->fresh()->state)->toBe($isRemoved ? ReviewDecisionSetStateEnum::Confirmed : ReviewDecisionSetStateEnum::Stale)
        ->and($set->fresh()->confirmation)->toBeNull()
        ->and($set->entries()->where('proposal_id', $selected->id)->sole()->result)->toBe(ReviewEntryResultEnum::Failed)
        ->and($set->entries()->where('proposal_id', $unticked->id)->sole()->result)->toBe(ReviewEntryResultEnum::Unticked)
        ->and(Activity::query()->where('event', 'review.decisions_completed')->sole()->properties)->toMatchArray(['failed_count' => 1, 'unticked_count' => 1]);
})->with(['reviewer removed' => [true], 'reviewer inactive' => [false]]);

it('expires a late-confirmed set through the scheduler and notifies the reviewer once without a worker', function (): void {
    $this->freezeSecond();
    $lesson = bulkLesson('Record the required condition.');
    $unticked = bulkLesson('Leave the optional condition for review.');
    $prepared = gapTool('instituta_review_prepare', ['decisions' => [
        ['proposal_id' => $lesson->id, 'decision' => 'reject'],
        ['proposal_id' => $unticked->id, 'decision' => 'reject'],
    ]]);
    $set = ReviewDecisionSet::query()->findOrFail($prepared['decision_set_id']);
    Queue::fake();
    $this->travelTo($set->expires_at->copy()->subMinute());
    confirmBulk($set->id, ticked: [$lesson])->assertSessionHasNoErrors();

    $this->travelTo($set->expires_at);
    ProcessReviewDecisionsJob::resumeInterrupted();
    ProcessReviewDecisionsJob::resumeInterrupted();
    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));

    $inbox = $this->owner->notifications()->get()->filter(fn ($notification): bool => $notification->data['type'] === 'review_decisions_unapplied');
    expect($inbox->sole()->data)->toMatchArray(['decision_set_id' => $set->id, 'url' => route('review.decisions.show', $set)])
        ->and($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Unapplied)
        ->and($set->fresh()->confirmation)->toBeNull()
        ->and($set->entries()->where('proposal_id', $lesson->id)->sole()->reason)->toBe('approval_deadline_elapsed')
        ->and($set->entries()->where('proposal_id', $unticked->id)->sole()->result)->toBe(ReviewEntryResultEnum::Unticked)
        ->and($lesson->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and(Activity::query()->where('event', 'review.decisions_completed')->sole()->properties)->toMatchArray(['failed_count' => 1, 'unticked_count' => 1]);
});

it('keeps prior results and expires the remaining review writes 30 minutes after confirmation', function (): void {
    $this->freezeSecond();
    $chunk = ConfirmReviewDecisionsAction::CHUNK_SIZE;
    $drafts = bulkLessonDrafts($chunk + 1);
    selectRows('reject', $drafts)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    $set->forceFill(['expires_at' => now()->addHour()])->save();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    $job = new ProcessReviewDecisionsJob($set->id);
    $confirm = app(ConfirmReviewDecisionsAction::class);

    $job->handle($confirm);
    $this->travel(30)->minutes();
    $job->handle($confirm);

    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Unapplied)
        ->and($set->entries()->where('result', ReviewEntryResultEnum::Applied)->count())->toBe($chunk)
        ->and($drafts[$chunk]->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($set->entries()->where('proposal_id', $drafts[$chunk]->id)->sole()->reason)->toBe('approval_deadline_elapsed');
});

it('rolls back a review write that reaches the deadline before the chunk commits', function (): void {
    $this->freezeSecond();
    $lesson = bulkLesson('Record the required condition.');
    selectRows('reject', [$lesson])->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();

    $connection = DB::connection();
    $update = 'update '.$connection->getQueryGrammar()->wrapTable('review_decision_entries');
    $connection->beforeExecuting(function (string $query, array $bindings) use ($set, $update): void {
        if (str_starts_with($query, $update) && in_array('applied', $bindings, true)) {
            $this->travelTo($set->expires_at);
        }
    });
    (new ProcessReviewDecisionsJob($set->id))->handle(app(ConfirmReviewDecisionsAction::class));

    expect($lesson->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Unapplied)
        ->and($set->entries()->sole()->reason)->toBe('approval_deadline_elapsed');
});

it('skips a proposal that changes between queued chunks and continues with the next entry', function (): void {
    // Full chunks: a slow runner must not reach the chunk's lock window.
    $this->freezeTime();
    $chunk = ConfirmReviewDecisionsAction::CHUNK_SIZE;
    $drafts = bulkLessonDrafts($chunk + 2);
    selectRows('reject', $drafts)->assertSessionHasNoErrors();
    $set = ReviewDecisionSet::query()->sole();
    Queue::fake();
    confirmBulk($set->id)->assertSessionHasNoErrors();
    $job = new ProcessReviewDecisionsJob($set->id);
    $confirm = app(ConfirmReviewDecisionsAction::class);
    $job->handle($confirm);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Processing);

    AgentLesson::query()->where('proposal_id', $drafts[$chunk]->id)->update(['takeaway' => 'The text changed after confirmation.']);
    $job->handle($confirm);
    expect($set->fresh()->state)->toBe(ReviewDecisionSetStateEnum::Confirmed)
        ->and($drafts[$chunk]->fresh()->status)->toBe(ProposalStatusEnum::Open)
        ->and($drafts[$chunk + 1]->fresh()->status)->toBe(ProposalStatusEnum::Rejected)
        ->and($set->entries()->where('proposal_id', $drafts[$chunk]->id)->sole())
        ->result->toBe(ReviewEntryResultEnum::Failed)
        ->reason->toBe('changed');
});
