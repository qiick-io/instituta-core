<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\DeleteUserAction;
use App\Actions\EndCoveredLessonsAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Actions\RecordAgentLessonDeliveryAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\TrustLevelEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\StatsPeriodData;
use App\Enums\AgentLessonDeliveryStateEnum;
use App\Enums\AgentLessonOutcomeEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Enums\ApiKeyScopeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\SourceProviderEnum;
use App\Models\Activity;
use App\Models\AgentLesson;
use App\Models\Company;
use App\Models\ContextFreeze;
use App\Models\ContractCall;
use App\Models\GapReport;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Models\VaultVersion;
use App\Services\AgentLessonCaseService;
use App\Services\AgentLessonEffectService;
use App\Services\AgentLessonReadinessService;
use App\Services\AgentLessonRecallService;
use App\Services\AgentLessonService;
use App\Services\Authorization\BrainAuthorizationMemoService;
use App\Services\Authorization\BrainPerimeterActorResolverService;
use App\Services\BrainRequestScopeService;
use App\Services\BrainUsageTotalsService;
use App\Services\Dashboard\BrainReviewMetricsService;
use App\Services\Evals\LessonReplayService;
use App\Services\GapReportQueryService;
use App\Services\PersonalDataExportService;
use App\Services\SessionPerimeterService;
use App\Services\SourceRegistryService;
use App\Services\SourceSyncService;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\LessonEvidenceFixture;
use Tests\Support\McpOutputSchemaAssertions;

require_once __DIR__.'/../Support/git-source-helpers.php';

const RETURN_TASK = ['q' => 'Check the return reply against the product help article.'];

beforeEach(function (): void {
    config(['instituta.mcp.enabled' => true]);
    $this->organisation = Organisation::factory()->create();
    $this->company = Company::factory()->for($this->organisation)->create();
    $this->product = Product::factory()->for($this->company)->create();
    [$this->owner, $this->principal] = endingOwner();
    $this->source = app(ProvisionNativeSourceAction::class)->execute($this->product, $this->owner);
    $this->scope = ScopeRef::of('product', $this->product->id, $this->organisation->id);
    app(SettingsContract::class)->set([
        AgentLessonService::CAPTURE_ENABLED => true, AgentLessonService::RECALL_ENABLED => true,
        AgentLessonSignalEnum::ReopenedTicket->settingKey() => true,
    ], $this->scope);
    $this->evidence = LessonEvidenceFixture::create($this->source);
    $this->plain = endingKey($this->principal);
});

/** @return array{User, Principal} */
function endingOwner(): array
{
    $user = User::factory()->create();

    return [$user, app(GrantOrganisationAccessAction::class)->execute($user, test()->organisation, RoleEnum::Owner)];
}

/** @param array<string, mixed> $options */
function endingKey(Principal $principal, array $options = []): string
{
    return app(CreateApiKeyAction::class)->execute(...[
        'principal' => $principal, 'name' => 'lesson agent', 'scopeType' => ScopeTypeEnum::Product, 'scopeId' => test()->product->id,
        'role' => RoleEnum::Owner, 'maxVisibility' => VisibilityEnum::Internal,
        'scopes' => [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainWrite->value], ...$options,
    ])['plain'];
}

/** @param array<string, mixed> $arguments */
function endingMcp(string $tool, array $arguments, ?string $key = null): TestResponse
{
    return test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments],
    ], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.($key ?? test()->plain)])->assertOk();
}

/** @param array<string, mixed> $overrides */
function endingDraft(array $overrides = [], ?string $key = null): AgentLesson
{
    $id = endingMcp('instituta_propose', [
        'kind' => 'lesson', 'evidence' => [test()->evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => 'A return reply was drafted using the product help article.',
        'what_happened' => 'The draft omitted the eligibility condition.',
        'takeaway' => 'Include the eligibility condition from the current guidance.',
        'scope' => ['product_id' => test()->product->id],
        'expires_at' => now('UTC')->addDays(90)->format('Y-m-d\TH:i:s\Z'),
        ...$overrides,
    ], $key)->assertJsonPath('result.structuredContent.status', 'open')->json('result.structuredContent.id');

    return AgentLesson::query()->where('proposal_id', $id)->sole();
}

/** @param array<string, mixed> $overrides */
function endingLesson(array $overrides = []): AgentLesson
{
    $lesson = endingDraft($overrides);
    endingSession();
    $hash = test()->get(route('review.proposals.show', $lesson->proposal_id))->viewData('page')['props']['lesson']['review_hash'];
    test()->patch(route('review.proposals.update', $lesson->proposal_id), [
        'status' => 'accepted', 'is_lesson_removing_check' => false, 'lesson_review_hash' => $hash,
    ])->assertSessionHasNoErrors();

    return $lesson->refresh();
}

function endingSession(?User $user = null): void
{
    test()->actingAs($user ?? test()->owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product', SessionPerimeterService::SESSION_SCOPE_ID => test()->product->id,
    ]);
}

function endingTask(string $name, ?Source $source = null): string
{
    return LessonEvidenceFixture::create($source ?? test()->source, 'task-records/'.$name.'.md')['item_id'];
}

/** @param array<string, mixed> $overrides */
function endingReport(AgentLesson $lesson, string $task, array $overrides = [], ?string $key = null): TestResponse
{
    $session = $overrides['session'] ?? endingMcp('instituta_context', ['q' => 'Arrange an office move'], $key)->json('result.structuredContent.session');

    return endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'repeated', 'occurrence_ref' => $task, 'session' => $session, ...$overrides,
    ]], $key);
}

/** @param array<string, mixed> $attributes */
function endingRule(?Source $source = null, TrustLevelEnum $trust = TrustLevelEnum::Authoritative, array $attributes = []): Item
{
    $source ??= Source::factory()->for(test()->organisation)->create([
        'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null,
        'trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative,
    ]);

    return Item::factory()->for($source)->create([
        'organisation_id' => $source->organisation_id, 'company_id' => $source->company_id, 'product_id' => $source->product_id,
        'type' => 'rule', 'severity' => 'must', 'area' => 'rules', 'status' => 'active', 'trust_level' => $trust, 'visibility' => VisibilityEnum::Internal,
        'title' => 'State return eligibility', ...$attributes,
    ]);
}

/** @param array<string, mixed> $overrides */
function endLesson(AgentLesson $lesson, array $overrides): TestResponse
{
    endingSession();

    return test()->from(route('review.proposals.show', $lesson->proposal_id))->post(route('review.proposals.lesson.end', $lesson->proposal_id), $overrides);
}

/** @param list<string> $cases @return array<string, mixed> */
function promotion(Item $rule, array $cases, string $improvement): array
{
    return ['decision' => 'promoted_to_rule', 'reference' => $rule->id, 'case_ids' => $cases, 'improvement_ref' => $improvement, 'is_verified' => true];
}

it('records a repeat once per task with the delivery state the server knows', function (): void {
    $lesson = endingLesson();
    $missed = endingTask('missed');
    endingReport($lesson, $missed)->assertJsonPath('result.structuredContent', ['id' => $lesson->id, 'status' => 'recorded']);
    // Another worker of the same parent task, with its own key.
    endingReport($lesson, 'task-records/missed.md', key: endingKey($this->principal))->assertJsonPath('result.structuredContent.status', 'already_counted');

    $session = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
        ->json('result.structuredContent.session');
    endingReport($lesson, endingTask('before'), ['session' => $session])->assertSee('[validation_failed]', false);
    endingReport($lesson, endingTask('before-2'), ['session' => $session, 'was_delivered_first' => true])->assertJsonPath('result.structuredContent.status', 'recorded');
    endingReport($lesson, endingTask('after'), ['session' => $session, 'was_delivered_first' => false])->assertJsonPath('result.structuredContent.status', 'recorded');
    endingReport($lesson, endingTask('caused'), ['session' => $session, 'was_delivered_first' => true, 'outcome' => 'new_mistake'])
        ->assertJsonPath('result.structuredContent.status', 'recorded');
    endingReport($lesson, endingTask('caused-2'), ['outcome' => 'new_mistake'])->assertSee('[invalid_change]', false);

    expect(DB::table('agent_lesson_outcomes')->orderBy('delivery')->orderBy('outcome')->get()->map(fn ($row) => [$row->outcome, $row->delivery])->all())->toBe([
        ['repeated', 'delivered_after'], ['new_mistake', 'delivered_before'], ['repeated', 'delivered_before'], ['repeated', 'not_delivered'],
    ]);
    // A report changes neither the lesson nor its delivery.
    endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
});

it('refuses outcome reports with prose, without write access or with capture off', function (): void {
    $lesson = endingLesson();
    $task = endingTask('one');
    $session = endingMcp('instituta_context', ['q' => 'Arrange an office move'])->json('result.structuredContent.session');
    $report = ['lesson_id' => $lesson->id, 'outcome' => 'repeated', 'occurrence_ref' => $task, 'session' => $session];
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => $report, 'summary' => 'It happened again.'])->assertSee('[validation_failed]', false);
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [...$report, 'note' => 'It happened again.']])->assertSee('[validation_failed]', false);
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome'])->assertSee('[validation_failed]', false);
    endingReport($lesson, $task, key: endingKey($this->principal, ['scopes' => [ApiKeyScopeEnum::BrainRead->value]]))->assertSee('[ability_missing]', false);
    // A session belongs to the key that opened it.
    endingReport($lesson, $task, ['session' => $session], endingKey($this->principal))->assertSee('[not_found]', false);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => false], $this->scope);
    endingReport($lesson, $task)->assertSee('[out_of_perimeter]', false);
    $this->assertDatabaseEmpty('agent_lesson_outcomes');
});

it('accepts an outcome on the context session alone, once, for a lesson that session received', function (): void {
    $lesson = endingLesson();
    $report = fn (string $session, array $overrides = [], ?string $key = null): TestResponse => endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session, 'was_delivered_first' => true, ...$overrides,
    ]], $key);

    // A session that never received the lesson gives the answer of an unknown lesson, for every outcome.
    $other = endingMcp('instituta_context', ['q' => 'Arrange an office move'])->json('result.structuredContent.session');
    $unknown = endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => Str::uuid7()->toString(), 'outcome' => 'helped', 'session' => $other, 'was_delivered_first' => true,
    ]])->json('result.content.0.text');
    foreach (['repeated', 'helped', 'applied', 'not_helped', 'new_mistake'] as $outcome) {
        expect($report($other, ['outcome' => $outcome])->json('result.content.0.text'))->toBe($unknown);
    }

    $session = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
        ->json('result.structuredContent.session');
    // The session belongs to the key that opened it.
    $report($session, key: endingKey($this->principal))->assertSee('[not_found]', false);
    $report($session)->assertJsonPath('result.structuredContent.status', 'recorded');
    $report($session)->assertJsonPath('result.structuredContent.status', 'already_counted');
    $report($session, ['outcome' => 'not_helped', 'was_delivered_first' => false])->assertJsonPath('result.structuredContent.status', 'recorded');
    $sessionRows = DB::table('agent_lesson_session_outcomes')->orderBy('outcome')->get();
    expect($sessionRows->pluck('outcome')->all())->toBe(['helped', 'not_helped'])
        ->and($sessionRows->pluck('session_key')->unique()->all())->toBe([app(AgentLessonCaseService::class)->sessionKeys($lesson->id, $session)[0]])
        ->and(json_encode($sessionRows->map(fn ($row) => Arr::except((array) $row, ['agent_session_id']))))->not->toContain($session);
    $this->assertDatabaseEmpty('agent_lesson_outcomes');

    // A record report of the same task replaces the session ones, and later session reports count no more.
    $report($session, ['occurrence_ref' => endingTask('helped')])->assertJsonPath('result.structuredContent.status', 'recorded');
    $report($session, ['outcome' => 'applied'])->assertJsonPath('result.structuredContent.status', 'already_counted');
    expect(DB::table('agent_lesson_outcomes')->pluck('outcome')->all())->toBe(['helped']);
    $this->assertDatabaseEmpty('agent_lesson_session_outcomes');

    // applied needs the lesson first, like helped.
    $late = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    $report($late, ['outcome' => 'applied', 'was_delivered_first' => false])->assertSee('[invalid_change]', false);
    $report($late, ['outcome' => 'applied'])->assertJsonPath('result.structuredContent.status', 'recorded');

    // The session reference is cleared when the session expires. Only the keyed hash stays.
    DB::table('agent_sessions')->where('id', $late)->delete();
    expect(DB::table('agent_lesson_session_outcomes')->whereNotNull('agent_session_id')->count())->toBe(0)
        ->and(json_encode(DB::table('agent_lesson_session_outcomes')->get()))->not->toContain($late);
});

it('binds a session to a task record that another session counted first', function (): void {
    $lesson = endingLesson();
    $task = endingTask('shared');
    $report = fn (string $session, array $overrides = []): TestResponse => endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session, 'was_delivered_first' => true, ...$overrides,
    ]]);
    $first = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    $second = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');

    $report($first, ['occurrence_ref' => $task])->assertJsonPath('result.structuredContent.status', 'recorded');
    $report($second)->assertJsonPath('result.structuredContent.status', 'recorded');
    // The second worker now names the same record: it already counts, and the session report goes.
    $report($second, ['occurrence_ref' => $task])->assertJsonPath('result.structuredContent.status', 'already_counted');
    $report($second, ['outcome' => 'applied'])->assertJsonPath('result.structuredContent.status', 'already_counted');
    expect(DB::table('agent_lesson_outcomes')->count())->toBe(1)
        ->and(DB::table('agent_lesson_session_outcomes')->count())->toBe(0)
        ->and(app(AgentLessonCaseService::class)->history($lesson)['helped'])->toBe(1);
});

it('completes session outcome tables an interrupted run left and keeps reports on rollback', function (): void {
    $migration = require database_path('migrations/2026_12_27_140000_create_agent_lesson_session_outcomes_table.php');
    // As MySQL leaves them when a run stops after CREATE TABLE: no foreign keys, no indexes, a missing column.
    Schema::drop('agent_lesson_session_records');
    Schema::drop('agent_lesson_session_outcomes');
    Schema::create('agent_lesson_session_outcomes', function (Blueprint $table): void {
        $table->uuid('lesson_id');
        $table->char('session_key', 64);
        $table->string('outcome', 16);
        $table->string('delivery', 24);
        $table->char('operator_key', 64)->nullable();
        $table->date('recorded_on');
        $table->date('counted_on')->nullable();
        $table->uuid('agent_session_id')->nullable();
        $table->string('reason', 200)->nullable(); // Added by a later migration that already ran.
        $table->primary(['lesson_id', 'session_key', 'outcome']);
    });
    Schema::create('agent_lesson_session_records', function (Blueprint $table): void {
        $table->uuid('lesson_id');
        $table->char('session_key', 64);
        $table->primary(['lesson_id', 'session_key']);
    });
    $migration->up();
    $foreignKeys = fn (string $table): array => collect(Schema::getForeignKeys($table))
        ->mapWithKeys(fn (array $foreign): array => [$foreign['columns'][0] => $foreign['foreign_table'].':'.$foreign['on_delete']])->sortKeys()->all();
    expect($foreignKeys('agent_lesson_session_outcomes'))->toBe(['agent_session_id' => 'agent_sessions:set null', 'lesson_id' => 'agent_lessons:cascade'])
        ->and($foreignKeys('agent_lesson_session_records'))->toBe(['lesson_id' => 'agent_lessons:cascade', 'task_item_id' => 'items:cascade'])
        ->and(Schema::hasIndex('agent_lesson_session_outcomes', ['agent_session_id']))->toBeTrue()
        ->and(Schema::hasIndex('agent_lesson_session_records', ['task_item_id']))->toBeTrue();
    // A second run changes nothing.
    $migration->up();

    // A foreign key that would keep a row its parent's deletion must remove stops the migration.
    Schema::drop('agent_lesson_session_records');
    Schema::create('agent_lesson_session_records', function (Blueprint $table): void {
        $table->uuid('lesson_id');
        $table->char('session_key', 64);
        $table->foreignUuid('task_item_id')->constrained('items')->restrictOnDelete();
        $table->primary(['lesson_id', 'session_key']);
    });
    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'does not cascade on delete');
    Schema::drop('agent_lesson_session_records');
    $migration->up();

    $lesson = endingLesson();
    $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session, 'was_delivered_first' => true,
    ]])->assertJsonPath('result.structuredContent.status', 'recorded');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('agent_lesson_session_outcomes', 1);
});

it('gives one answer for every lesson a key may not report on', function (): void {
    $lesson = endingLesson();
    $draft = endingDraft(['takeaway' => 'Link the current article.']);
    $narrow = endingKey($this->principal, ['pathPrefixes' => ['agent-lessons', 'tasks']]);
    $other = endingKey($this->principal, ['lessonActivity' => 'legal']);
    $sibling = Product::factory()->for($this->company)->create();
    app(ProvisionNativeSourceAction::class)->execute($sibling, $this->owner);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $sibling->id, $this->organisation->id));
    $foreign = endingKey($this->principal, ['scopeId' => $sibling->id]);
    $task = endingTask('one');
    $answers = [
        endingReport($draft, $task)->json('result.content.0.text'),
        endingReport((new AgentLesson)->forceFill(['id' => Str::uuid7()->toString()]), $task)->json('result.content.0.text'),
        endingReport($lesson, $task, key: $narrow)->json('result.content.0.text'),
        endingReport($lesson, $task, key: $other)->json('result.content.0.text'),
        endingReport($lesson, $task, key: $foreign)->json('result.content.0.text'),
    ];
    expect(array_unique($answers))->toBe(['[not_found] lesson_id is not a published lesson in your perimeter.']);
    // A task record of another client is not a case either.
    $hidden = endingTask('foreign', Source::query()->where('product_id', $sibling->id)->sole());
    endingReport($lesson, $hidden)->assertSee('[not_found] occurrence_ref is not a task record in your perimeter.', false);
    $this->assertDatabaseEmpty('agent_lesson_outcomes');
});

it('counts a rejected draft as a repeat of the published lesson it describes', function (): void {
    $lesson = endingLesson();
    $session = endingMcp('instituta_context', ['q' => 'Arrange an office move'])->json('result.structuredContent.session');
    $signal = ['signal' => 'reopened_ticket', 'takeaway' => 'State who may return a product.'];
    $missed = endingTask('missed');
    $draft = endingDraft([...$signal, 'occurrence_ref' => $missed, 'session' => $session]);
    [, $colleague] = endingOwner();
    $unknown = endingTask('unknown');
    endingDraft([...$signal, 'occurrence_ref' => $unknown], endingKey($colleague));
    endingSession();
    $url = route('review.proposals.update', $draft->proposal_id);
    $this->get(route('review.proposals.show', $draft->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->where('lessonGroup.published', [['id' => $lesson->id, 'situation' => $lesson->situation, 'takeaway' => $lesson->takeaway]])->etc());
    $this->patch($url, ['status' => 'rejected', 'repeated_lesson_id' => Str::uuid7()->toString()])->assertSessionHasErrors('status');
    expect(AgentLesson::query()->find($draft->id))->not->toBeNull();
    $this->patch($url, ['status' => 'accepted', 'repeated_lesson_id' => $lesson->id])->assertSessionHasErrors('repeated_lesson_id');
    $this->patch($url, ['status' => 'rejected', 'repeated_lesson_id' => $lesson->id])->assertSessionHasNoErrors();

    $rows = DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->get()->keyBy('task_item_id');
    expect($rows[$missed]->delivery)->toBe('not_delivered')->and($rows[$unknown]->delivery)->toBe('unknown')
        ->and($rows->pluck('operator_key')->filter()->unique())->toHaveCount(2)
        ->and(AgentLesson::query()->find($draft->id))->toBeNull();
    // The same person's later report keeps the operator count.
    endingReport($lesson, endingTask('later'));
    expect(DB::table('agent_lesson_outcomes')->distinct()->count('operator_key'))->toBe(2);
});

it('counts a submission with the text of an approved lesson as a repeat after approval', function (): void {
    $lesson = endingLesson();
    $approvedAt = $lesson->approved_at?->toIso8601String();
    $submit = fn (string $task, ?string $session = null): TestResponse => endingMcp('instituta_propose', [
        'kind' => 'lesson', 'evidence' => [test()->evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => $lesson->situation, 'what_happened' => $lesson->what_happened, 'takeaway' => $lesson->takeaway,
        'scope' => ['product_id' => test()->product->id], 'expires_at' => now('UTC')->addDays(90)->format('Y-m-d\TH:i:s\Z'),
        'signal' => 'reopened_ticket', 'occurrence_ref' => $task, ...($session === null ? [] : ['session' => $session]),
    ]);

    $record = fn (string $name): string => LessonEvidenceFixture::create(test()->source, 'tasks/'.$name.'.md')['item_id'];
    $missed = $record('missed');
    $other = endingMcp('instituta_context', ['q' => 'Arrange an office move'])->json('result.structuredContent.session');
    $submit($missed, $other)->assertJsonPath('result.structuredContent.id', $lesson->proposal_id)
        ->assertJsonPath('result.structuredContent.case_result', 'repeat_counted');
    $submit('tasks/missed.md')->assertJsonPath('result.structuredContent.case_result', 'already_recorded');
    $delivered = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
        ->json('result.structuredContent.session');
    $deliveredTask = $record('delivered');
    $submit($deliveredTask, $delivered)->assertJsonPath('result.structuredContent.case_result', 'repeat_counted');

    expect(DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->orderBy('delivery')->get(['outcome', 'delivery'])->map(fn ($row) => [$row->outcome, $row->delivery])->all())
        ->toBe([['repeated', 'not_delivered'], ['repeated', 'unknown']])
        // No new draft, and the approved lesson keeps its text and approval.
        ->and(AgentLesson::query()->whereNull('item_id')->count())->toBe(0)
        ->and($lesson->refresh()->approved_at?->toIso8601String())->toBe($approvedAt);
    endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);

    // Another session that also received the lesson cannot tell what came first in this task.
    $elsewhere = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
        ->json('result.structuredContent.session');
    endingReport($lesson, $deliveredTask, ['session' => $elsewhere, 'was_delivered_first' => true])->assertJsonPath('result.structuredContent.status', 'already_counted');
    expect(DB::table('agent_lesson_outcomes')->where('task_item_id', $deliveredTask)->first(['delivery', 'agent_session_id']))
        ->toEqual((object) ['delivery' => 'unknown', 'agent_session_id' => $delivered]);
    // A later report of the same repeat from its own session tells what came first.
    endingReport($lesson, $deliveredTask, ['session' => $delivered, 'was_delivered_first' => true])->assertJsonPath('result.structuredContent.status', 'already_counted');
    expect(DB::table('agent_lesson_outcomes')->where('task_item_id', $deliveredTask)->value('delivery'))->toBe('delivered_before');

    // Any other record opens a draft for a person to judge.
    $submit(endingTask('not-a-task-record'))->assertJsonPath('result.structuredContent.status', 'open');
    expect(AgentLesson::query()->whereNull('item_id')->count())->toBe(1);
});

it('counts a repeat only on a lesson whose approval holds now', function (): void {
    $lesson = endingLesson();
    $submit = fn (string $name): TestResponse => endingMcp('instituta_propose', [
        'kind' => 'lesson', 'evidence' => [test()->evidence], 'activity_type' => 'support', 'outcome_kind' => 'mistake',
        'situation' => $lesson->situation, 'what_happened' => $lesson->what_happened, 'takeaway' => $lesson->takeaway,
        'scope' => ['product_id' => test()->product->id], 'expires_at' => now('UTC')->addDays(90)->format('Y-m-d\TH:i:s\Z'),
        'signal' => 'reopened_ticket', 'occurrence_ref' => LessonEvidenceFixture::create(test()->source, 'tasks/'.$name.'.md')['item_id'],
    ]);

    DB::table('agent_lessons')->where('id', $lesson->id)->update(['suspended_at' => now('UTC')]);
    $submit('while-suspended')->assertJsonPath('result.structuredContent.status', 'open');
    DB::table('agent_lessons')->where('id', $lesson->id)->update(['suspended_at' => null, 'approval_fingerprint' => str_repeat('0', 64)]);
    $submit('after-a-rule-change')->assertJsonPath('result.structuredContent.status', 'open');
    $this->assertDatabaseEmpty('agent_lesson_outcomes');
});

it('cannot join the operators of two lessons, and forgets an erased one', function (): void {
    $first = endingLesson();
    $second = endingLesson(['situation' => 'Preparing a renewal quotation for review.', 'activity_type' => 'sales']);
    [$colleague, $principal] = endingOwner();
    $key = endingKey($principal);
    endingReport($first, endingTask('one'), key: $key);
    $previous = config()->string('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$previous]]);
    endingReport($first, endingTask('two'), key: $key);
    endingReport($second, endingTask('three'), key: $key);
    $keys = fn (AgentLesson $lesson): array => DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->distinct()->pluck('operator_key')->all();
    // One person under two application keys is still one operator.
    $service = app(AgentLessonCaseService::class);
    expect($service->operatorCount($first, $service->rows($first->id)))->toBe(1)
        ->and(array_intersect($keys($first), $keys($second)))->toBe([]);

    app(DeleteUserAction::class)->execute($colleague);
    $this->assertDatabaseCount('agent_lesson_outcomes', 3);
    expect(DB::table('agent_lesson_outcomes')->whereNotNull('operator_key')->count())->toBe(0);
});

it('lets a sole owner replace a lesson with a rule after three cases and a better result', function (): void {
    $lesson = endingLesson();
    $cases = array_map(endingTask(...), ['one', 'two', 'three']);
    $better = endingTask('better');
    $rule = endingRule();
    $this->withoutMiddleware(ThrottleRequests::class);
    foreach (array_slice($cases, 0, 2) as $case) {
        endingReport($lesson, $case);
    }
    ['snapshot' => $old, 'session' => $session] = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent');
    endLesson($lesson, promotion($rule, $cases, $better))->assertSessionHasErrors(['decision' => 'Choose at least three separate cases of this lesson that you can read.']);
    endingReport($lesson, $cases[2]);
    foreach ([
        ['case_ids' => [$cases[0], $cases[1]]], ['case_ids' => [$cases[0], $cases[1], $better]], ['improvement_ref' => $cases[0]],
        ['improvement_ref' => 'missing.md'], ['improvement_ref' => $lesson->item_id], ['reference' => $better], ['reference' => $lesson->item_id],
        ['reference' => endingRule($this->source, TrustLevelEnum::Untrusted)->id],
        ['reference' => endingRule(attributes: ['effective_date' => now()->addWeek()])->id],
        ['reference' => endingRule(attributes: ['applies_to' => ['teams' => ['sales']]])->id],
    ] as $change) {
        // Each draft gets its own proof. Space these requests so the verifier's limit does not obscure the validation.
        $this->travel(1)->minute();
        endLesson($lesson, [...promotion($rule, $cases, $better), ...$change])->assertSessionHasErrors('decision');
    }
    endLesson($lesson, [...promotion($rule, $cases, $better), 'is_verified' => false])->assertSessionHasErrors('is_verified');
    $this->assertDatabaseEmpty('agent_lesson_endings');
    endingReport($lesson, endingTask('over-cautious'), ['session' => $session, 'was_delivered_first' => true, 'outcome' => 'new_mistake'])
        ->assertJsonPath('result.isError', false);
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->has('lessonEndingOptions.cases', 3)->where('lessonEndingOptions.needs_two_operators', false)->where('lessonEnding', null)
        ->where('lessonHistory', ['approved_at' => $lesson->approved_at?->toIso8601String(), 'deliveries' => 1, 'helped' => 0, 'repeats' => 3, 'new_mistakes' => 1])->etc());

    endLesson($lesson, promotion($rule, $cases, $better))->assertSessionHasNoErrors();
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->where('lessonEnding.ending', 'promoted_to_rule')->where('lessonEnding.is_sole_reviewer', true)
        ->where('lessonEnding.reference.title', $rule->title)->where('lessonRecallStatus', 'ended')->where('lessonEndingOptions', null)->etc());
    foreach ([RETURN_TASK, RETURN_TASK + ['as_of' => $old]] as $arguments) {
        endingMcp('instituta_context', $arguments)->assertJsonPath('result.isError', false)->assertJsonPath('result.structuredContent.lessons', []);
    }
    endingMcp('instituta_read', ['id' => $lesson->item_id, 'anchor' => 'lesson'])->assertJsonPath('result.structuredContent.section', null);
    endingReport($lesson, endingTask('late'))->assertSee('[not_found]', false);
    // Closed for good: no resume, no second ending. The rule itself is untouched.
    $this->patch(route('review.proposals.lesson.update', $lesson->proposal_id), ['is_suspended' => true])->assertForbidden();
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'])->assertForbidden();
    expect($rule->refresh()->only(['type', 'trust_level']))->toBe(['type' => 'rule', 'trust_level' => TrustLevelEnum::Authoritative])
        ->and(json_decode(DB::table('agent_lesson_endings')->value('improvement'), true)['item_id'])->toBe($better);
});

it('needs cases from two operators when another reviewer is eligible', function (): void {
    $lesson = endingLesson();
    [, $colleague] = endingOwner();
    $cases = array_map(endingTask(...), ['one', 'two', 'three', 'four']);
    $better = endingTask('better');
    $rule = endingRule();
    // Two keys of one issuer are one operator.
    foreach ([$cases[0], $cases[1], $cases[2]] as $index => $case) {
        endingReport($lesson, $case, key: $index === 0 ? null : endingKey($this->principal));
    }
    // Changed evidence hides the text from every reviewer. It must not turn a team into a sole owner.
    Item::query()->whereKey($this->evidence['item_id'])->update(['content_hash' => hash('sha256', 'Corrected article')]);
    endLesson($lesson, promotion($rule, array_slice($cases, 0, 3), $better))
        ->assertSessionHasErrors(['decision' => 'Another reviewer is eligible here, so the cases must come from at least two operators.']);
    Item::query()->whereKey($this->evidence['item_id'])->update(['content_hash' => DB::table('item_revisions')->where('id', $this->evidence['revision_id'])->value('revision_hash')]);
    endingReport($lesson, $cases[3], key: endingKey($colleague))->assertJsonPath('result.structuredContent.status', 'recorded');
    endLesson($lesson, promotion($rule, array_slice($cases, 0, 3), $better))->assertSessionHasErrors('decision');
    endLesson($lesson, promotion($rule, array_slice($cases, 1, 3), $better))->assertSessionHasNoErrors();
    expect((bool) DB::table('agent_lesson_endings')->value('is_sole_reviewer'))->toBeFalse();
});

it('closes a lesson fixed at the source even when its evidence was corrected', function (): void {
    $lesson = endingLesson();
    endLesson($lesson, ['decision' => 'fixed_at_source'])->assertSessionHasErrors('note');
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'Used password: hunter2-prod to fix it.'])->assertSessionHasErrors('decision');
    Item::query()->whereKey($this->evidence['item_id'])->update(['content_hash' => hash('sha256', 'Corrected article')]);
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'The help article states the condition.', 'reference' => $this->evidence['item_id']])
        ->assertSessionHasNoErrors();
    $this->assertDatabaseHas('agent_lesson_endings', ['lesson_id' => $lesson->id, 'ending' => 'fixed_at_source', 'reference_item_id' => $this->evidence['item_id']]);
    $this->assertDatabaseHas('activity_log', ['event' => 'lesson.fixed_at_source', 'subject_id' => $lesson->proposal_id]);

    $export = app(PersonalDataExportService::class)->export($this->owner, 'profile')['packages']['instituta']['agent_lesson_endings']['rows'];
    expect($export)->toHaveCount(1)->and($export[0]['note'])->toBe('The help article states the condition.');
});

it('keeps lessons a viewer cannot read out of the dashboard counts, before and after they end', function (): void {
    endingLesson();
    $origin = endingTask('restricted-ticket');
    $pin = LessonEvidenceFixture::create($this->source, 'task-records/restricted-pin.md');
    $hidden = [
        endingLesson(['takeaway' => 'State who may return a product.', 'signal' => 'reopened_ticket', 'occurrence_ref' => $origin]),
        endingLesson(['takeaway' => 'Link the current article.', 'evidence' => [$pin]]),
    ];
    Item::query()->whereKey([$origin, $pin['item_id']])->update(['visibility' => VisibilityEnum::Restricted->value]);
    $viewer = User::factory()->create();
    $member = app(GrantOrganisationAccessAction::class)->execute($viewer, $this->organisation, RoleEnum::Member);
    $active = function (User $user, Principal $principal): int {
        $this->actingAs($user);
        $perimeter = app(BrainRequestScopeService::class)->forScope($principal, ScopeTypeEnum::Organisation, $this->organisation->id);

        return app(BrainReviewMetricsService::class)->lessons($perimeter, new StatsPeriodData(7), $this->product->id)[0]['active'];
    };
    expect($active($viewer, $member))->toBe(1)->and($active($this->owner, $this->principal))->toBe(3);
    foreach ($hidden as $lesson) {
        endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'])->assertSessionHasNoErrors();
    }
    expect($active($viewer, $member))->toBe(1)->and($active($this->owner, $this->principal))->toBe(1);
});

it('reports a contradiction with a rule without closing or changing the lesson', function (): void {
    $lesson = endingLesson();
    $rule = endingRule($this->source->forceFill(['trust_level' => TrustLevelEnum::Authoritative]));
    Source::query()->whereKey($this->source->id)->update(['trust_level' => 'authoritative', 'maximum_trust_level' => 'authoritative']);
    endLesson($lesson, ['decision' => 'contradicts_rule', 'reference' => 'missing.md'])->assertSessionHasErrors('decision');
    endLesson($lesson, ['decision' => 'contradicts_rule', 'reference' => $rule->id])->assertSessionHasNoErrors();
    $gap = GapReport::query()->sole();
    expect($gap->kind)->toBe(GapReportKindEnum::Contradiction)
        ->and(array_column($gap->related ?? [], 'item'))->toBe([$lesson->item_id, $rule->id])
        ->and($gap->summary)->not->toContain($lesson->takeaway);
    $this->assertDatabaseEmpty('agent_lesson_endings');
    expect($lesson->refresh()->suspended_at)->toBeNull();
    // An agent reports the same thing with the citation it received.
    endingMcp('instituta_feedback', ['kind' => 'contradiction', 'summary' => 'The lesson and the rule disagree.', 'related' => [
        ['item' => AgentLessonService::path($lesson->id), 'anchor' => 'lesson'], ['item' => $rule->id],
    ]])->assertJsonPath('result.structuredContent.status', 'open');
});

it('accepts an ending only from a signed-in reviewer with a fresh confirmation and capture on', function (): void {
    $lesson = endingLesson();
    $url = route('review.proposals.lesson.end', $lesson->proposal_id);
    $fix = ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'];
    $member = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($member, $this->organisation, RoleEnum::Guest);
    endingSession($member);
    expect($this->postJson($url, $fix)->status())->toBeIn([403, 404]);
    endingSession();
    $this->withToken($this->plain)->postJson($url, $fix)->assertForbidden();
    $this->flushHeaders();
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => false], $this->scope);
    endLesson($lesson, $fix)->assertSessionHasErrors('decision');
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page->where('lessonEndingOptions', null)->etc());
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], $this->scope);
    $this->withoutAutomaticIdentityConfirmation()->freezeSecond();
    $this->identityProof('recent');
    $context = $this->postJson($url, $fix)->assertStatus(423)->assertJsonPath('purpose', 'review.proposals.lesson.end')->json('context');
    $proof = ['X-Identity-Confirmation' => $this->identityProof($context)['proof']];

    $this->postJson($url, [...$fix, 'note' => 'Different correction.'], $proof)->assertStatus(423);
    $this->patchJson(route('review.proposals.lesson.update', $lesson->proposal_id), ['is_suspended' => true], $proof)->assertStatus(423);
    $this->travel(300)->seconds();
    $this->postJson($url, $fix, $proof)->assertStatus(423);
    $this->assertDatabaseEmpty('agent_lesson_endings');
});

it('keeps a closed lesson closed after the person who closed it is erased', function (): void {
    $lesson = endingLesson();
    [$colleague] = endingOwner();
    endingSession($colleague);
    $this->post(route('review.proposals.lesson.end', $lesson->proposal_id), ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'])->assertSessionHasNoErrors();
    app(DeleteUserAction::class)->execute($colleague);
    $this->assertDatabaseHas('agent_lesson_endings', ['lesson_id' => $lesson->id, 'note' => null, 'ended_by_principal_id' => null]);
    endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons', []);
});

it('counts a repeat in the rate only with its own counted task, once per session', function (): void {
    $lesson = endingLesson();
    $approvedAt = $lesson->approved_at;
    $support = endingMcp('instituta_context', ['q' => 'Arrange an office move', 'activity_type' => 'support'])->json('result.structuredContent.session');
    foreach (['one', 'two'] as $task) {
        endingReport($lesson, endingTask($task), ['session' => $support])->assertJsonPath('result.structuredContent.status', 'recorded');
    }
    endingReport($lesson, endingTask('three'));
    $today = now('UTC')->toDateString();
    expect(DB::table('agent_lesson_outcomes')->whereNotNull('counted_on')->pluck('counted_on')->all())->toBe([$today]);
    // The totals have not counted that task yet, so the rate leaves its repeat out.
    $lesson->forceFill(['approved_at' => now('UTC')->subDay()])->save();
    $after = fn (): array => app(AgentLessonEffectService::class)->forProduct($this->product->id)['lessons'][0]['after'];
    expect($after())->toBe(['repeats' => 0, 'tasks' => 0]);
    // Pruning the session must not make the repeat look totalled.
    $sessions = DB::table('agent_lesson_outcomes')->pluck('agent_session_id', 'task_item_id');
    DB::table('agent_lesson_outcomes')->update(['agent_session_id' => null]);
    expect($after())->toBe(['repeats' => 0, 'tasks' => 0]);
    foreach ($sessions as $taskId => $sessionId) {
        DB::table('agent_lesson_outcomes')->where('task_item_id', $taskId)->update(['agent_session_id' => $sessionId]);
    }
    $this->artisan('instituta:roll-up-brain-stats')->assertSuccessful();
    expect($after())->toBe(['repeats' => 1, 'tasks' => 1]);
    $lesson->forceFill(['approved_at' => $approvedAt])->save();
    // The lesson arrives after the reports of the same task.
    endingMcp('instituta_context', RETURN_TASK + ['session' => $support])->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
    expect(DB::table('agent_lesson_outcomes')->pluck('delivery')->countBy()->all())->toEqual(['delivered_after' => 2, 'not_delivered' => 1]);
});

it('never delivers a lesson closed after it was selected', function (): void {
    $lesson = endingLesson();
    $session = endingMcp('instituta_context', ['q' => 'Arrange an office move'])->json('result.structuredContent.session');
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'Corrected the article.'])->assertSessionHasNoErrors();
    expect(app(RecordAgentLessonDeliveryAction::class)->execute($lesson, $session))->toBeFalse();
});

it('does not take one person for two after an application key is retired', function (): void {
    $lesson = endingLesson();
    [$colleague] = endingOwner();
    $cases = array_map(endingTask(...), ['one', 'two', 'three']);
    endingReport($lesson, $cases[0]);
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    // The approval seal needs the old key too, so write the later cases directly.
    foreach ([$cases[1], $cases[2]] as $case) {
        app(AgentLessonCaseService::class)->record($lesson->id, $case, AgentLessonOutcomeEnum::Repeated, AgentLessonDeliveryStateEnum::Unknown, $this->owner->id, null);
    }
    expect(DB::table('agent_lesson_outcomes')->distinct()->count('operator_key'))->toBe(2);
    endLesson($lesson, promotion(endingRule(), $cases, endingTask('better')))->assertSessionHasErrors('decision');
    app(AgentLessonCaseService::class)->forgetOperator($colleague->id);
    // The unattributable key is cleared, and the known person's keys stay.
    expect(DB::table('agent_lesson_outcomes')->whereNotNull('operator_key')->count())->toBe(2);
});

it('refuses a fleet rule that this product overrides', function (): void {
    $lesson = endingLesson();
    $cases = array_map(endingTask(...), ['one', 'two', 'three']);
    array_map(fn (string $case) => endingReport($lesson, $case), $cases);
    $better = endingTask('better');
    $fleet = endingRule(attributes: ['resolution_key' => 'returns']);
    Source::query()->whereKey($this->source->id)->update(['trust_level' => 'authoritative', 'maximum_trust_level' => 'authoritative']);
    $exception = endingRule($this->source->refresh(), attributes: ['resolution_key' => 'returns']);
    endLesson($lesson, promotion($fleet, $cases, $better))->assertSessionHasErrors('decision');
    $freeze = ContextFreeze::factory()->create([
        'organisation_id' => $this->organisation->id, 'product_id' => $this->product->id, 'company_id' => $this->company->id,
        'vault_version_id' => VaultVersion::query()->where('organisation_id', $this->organisation->id)->orderByDesc('sequence')->firstOrFail()->id,
        'frozen_by_principal_id' => $this->principal->id,
    ]);
    endLesson($lesson, promotion($exception, $cases, $better))->assertSessionHasErrors('decision');
    $freeze->delete();
    endLesson($lesson, promotion($exception, $cases, $better))->assertSessionHasNoErrors();
});

it('hides lesson citations and notes from a reviewer without the underlying access', function (): void {
    $lesson = endingLesson();
    $rule = endingRule();
    endLesson($lesson, ['decision' => 'contradicts_rule', 'reference' => $rule->id])->assertSessionHasNoErrors();
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Product, $this->product->id);
    $related = fn (): array => array_column(app(BrainPerimeterActorResolverService::class)->forRecipient($this->owner,
        fn () => app(GapReportQueryService::class)->findManyInPerimeter($perimeter, [GapReport::query()->sole()->id]))->first()->related ?? [], 'item');
    expect($related())->toContain($lesson->item_id);
    $citation = ['kind' => 'contradiction', 'summary' => 'They disagree.', 'related' => [['item' => $lesson->item_id, 'anchor' => 'lesson'], ['item' => $this->evidence['item_id']]]];
    endingMcp('instituta_feedback', [...$citation, 'related' => [['item' => $lesson->item_id]]])->assertSee('[invalid_change]', false);
    endingMcp('instituta_feedback', $citation)->assertJsonPath('result.structuredContent.status', 'open');
    GapReport::query()->where('summary', 'They disagree.')->delete();
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'The help article states the condition.', 'reference' => $this->evidence['item_id']])->assertSessionHasNoErrors();
    endingMcp('instituta_feedback', $citation)->assertSee('[not_found] A related item or section is not in your perimeter: related.0.', false);
    Item::query()->whereKey($this->evidence['item_id'])->delete();
    // Another item under the same key must not unlock the note.
    Item::factory()->for($this->source)->create(['company_id' => $this->company->id, 'product_id' => $this->product->id, 'stable_key' => $this->evidence['item_id'], 'path' => 'decoy.md']);
    expect($related())->not->toContain($lesson->item_id);
    $search = fn (string $text): int => count(app(BrainPerimeterActorResolverService::class)->forRecipient($this->owner,
        fn () => app(GapReportQueryService::class)->listForUi($perimeter, GapReportStatusEnum::Open, $text))->items());
    expect($search($lesson->id))->toBe(0)->and($search($rule->path))->toBe(1);
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->where('lessonEnding.note', null)->where('lessonEnding.reference', null)->etc());
    // Without a lesson row, as after a withdrawal, the citation stays hidden.
    $lesson->delete();
    expect($related())->not->toContain($lesson->item_id);
    $rule->delete();
    expect(app(BrainPerimeterActorResolverService::class)->forRecipient($this->owner, fn () => app(GapReportQueryService::class)->openCount($perimeter)))->toBe(0);
});

/** A published lesson approved a number of days ago, without the review round trip. */
function measuredLesson(int $daysAgo, string $activity = 'support'): AgentLesson
{
    $lesson = endingLesson(['activity_type' => $activity, 'situation' => 'Case '.Str::random(8).' about '.$activity.' work.']);
    $lesson->forceFill(['approved_at' => now('UTC')->subDays($daysAgo), 'draft_signal' => 'reopened_ticket'])->save();
    DB::table('agent_lesson_occurrences')->insert(['lesson_id' => $lesson->id, 'task_item_id' => endingTask(Str::uuid7()->toString()), 'is_origin' => true, 'recorded_on' => now('UTC')->subDays($daysAgo + 1)->toDateString()]);

    return $lesson;
}

function measuredTasks(int $daysAgo, int $tasks, ?string $activity = 'support'): void
{
    DB::table('brain_call_days')->insert([
        'day' => now('UTC')->subDays($daysAgo)->toDateString(), 'bucket' => Str::random(32), 'organisation_id' => test()->organisation->id,
        'product_id' => test()->product->id, 'operation' => 'context', 'activity_type' => $activity, 'top_visibility' => 'internal', 'calls' => $tasks, 'tasks' => $tasks,
        'governing_calls' => 0, 'evidence_calls' => 0, 'empty_calls' => 0, 'relevance_measured_calls' => 0, 'low_relevance_calls' => 0,
    ]);
}

function measuredCases(AgentLesson $lesson, int $daysAgo, int $count, bool $isRepeat): void
{
    for ($case = 0; $case < $count; $case++) {
        $task = endingTask(Str::uuid7()->toString());
        DB::table($isRepeat ? 'agent_lesson_outcomes' : 'agent_lesson_occurrences')->insert([
            'lesson_id' => $lesson->id, 'task_item_id' => $task, 'recorded_on' => now('UTC')->subDays($daysAgo)->toDateString(), 'counted_on' => now('UTC')->subDays($daysAgo)->toDateString(),
            ...($isRepeat ? ['outcome' => 'repeated', 'delivery' => 'not_delivered'] : ['is_origin' => false]),
        ]);
    }
}

it('compares repeats per follow-up task over equal windows around the approval', function (): void {
    $lesson = measuredLesson(10);
    // The windows cover ten days on each side. The approval day and older days stay out.
    foreach ([[20, 60], [11, 40], [9, 70], [0, 30], [10, 500], [21, 500]] as [$day, $tasks]) {
        measuredTasks($day, $tasks);
    }
    measuredTasks(5, 50, 'legal');
    measuredTasks(5, 25, null);
    measuredCases($lesson, 15, 10, isRepeat: false);
    measuredCases($lesson, 21, 1, isRepeat: false);
    measuredCases($lesson, 3, 4, isRepeat: true);

    $effect = app(AgentLessonEffectService::class)->forProduct($this->product->id);
    expect($effect['lessons'][0])->toMatchArray(['before' => ['repeats' => 10, 'tasks' => 100], 'after' => ['repeats' => 4, 'tasks' => 100]])
        ->and($effect['pooled'])->toBe(['before' => ['repeats' => 10, 'tasks' => 100], 'after' => ['repeats' => 4, 'tasks' => 100], 'lessons' => 1])
        ->and($effect['delivery']['not_delivered'])->toBe(4)
        ->and($effect['tasks'])->toBe(['all' => 1275, 'with_activity' => 1250]);
    $this->artisan('instituta:lesson-effect', ['product' => $this->product->id])
        ->expectsOutputToContain('Change: -60%')->assertSuccessful();
    $this->artisan('instituta:lesson-effect', ['product' => Str::uuid7()->toString()])->assertFailed();
});

it('shows counts without a rate below twenty tasks and no baseline for lessons sent by hand', function (): void {
    $small = measuredLesson(10);
    measuredTasks(15, 19);
    measuredTasks(5, 100);
    $manual = measuredLesson(10);
    $manual->forceFill(['draft_signal' => null])->save();
    $effect = app(AgentLessonEffectService::class)->forProduct($this->product->id);
    $rows = array_column($effect['lessons'], null, 'id');
    expect($effect['pooled']['lessons'])->toBe(0)->and($rows[$manual->id]['before'])->toBeNull()->and($rows[$small->id]['before']['tasks'])->toBe(19);
    $this->artisan('instituta:lesson-effect', ['product' => $this->product->id])
        ->expectsOutputToContain('insufficient data')->expectsOutputToContain('No comparison yet')->assertSuccessful();
    [$low, $high] = AgentLessonEffectService::interval(4, 100);
    expect(round($low, 3))->toBe(0.016)->and(round($high, 3))->toBe(0.098);
});

it('measures how many lessons with three cases end within thirty days', function (): void {
    $end = fn (AgentLesson $lesson, int $daysAgo) => DB::table('agent_lesson_endings')->insert([
        'lesson_id' => $lesson->id, 'ending' => 'fixed_at_source', 'is_sole_reviewer' => true, 'ended_at' => now('UTC')->subDays($daysAgo),
    ]);
    [$inTime, $late, $open, $waiting, $rare] = array_map(fn (): AgentLesson => measuredLesson(80), range(1, 5));
    // Each lesson already has the case it came from.
    foreach ([[$inTime, 60], [$late, 60], [$open, 60], [$waiting, 5]] as [$lesson, $day]) {
        measuredCases($lesson, $day, 2, isRepeat: true);
    }
    measuredCases($rare, 60, 1, isRepeat: true);
    $end($inTime, 40);
    $end($late, 10);
    $effect = app(AgentLessonEffectService::class)->forProduct($this->product->id);
    expect($effect['endings'])->toBe(['eligible' => 3, 'ended' => 1, 'waiting' => 1])
        ->and($effect['states'])->toBe(['active' => 3, 'suspended' => 0, 'expired' => 0, 'promoted_to_rule' => 0, 'fixed_at_source' => 2]);
});

/** @param array<string, bool> $off @param array<string, bool> $on @return list<array<string, mixed>> */
function replayPair(string $case, string $model, int $run, array $off = [], array $on = []): array
{
    $result = ['case' => $case, 'model' => $model, 'family' => $model, 'run' => $run, 'setup' => 'rules-1', 'repeated' => false, 'new_mistake' => false, 'violated_policy' => false, 'completed' => true];

    return [[...$result, 'arm' => 'off', ...$off], [...$result, 'arm' => 'on', ...$on]];
}

it('scores paired replays and concludes only from a sufficient sample', function (): void {
    $cases = Yaml::parseFile(__DIR__.'/../../evals/datasets/lesson-replay.yaml')['cases'];
    $replays = app(LessonReplayService::class);
    $runs = [];
    foreach (array_keys($cases) as $case) {
        foreach (['model-a', 'model-b'] as $model) {
            foreach ([1, 2] as $run) {
                $isRepeat = $cases[$case]['lesson'] !== null;
                $runs = [...$runs, ...replayPair($case, $model, $run, ['repeated' => $isRepeat], ['repeated' => $isRepeat && $case === 'refund-check', 'new_mistake' => ! $isRepeat && $run === 1])];
            }
        }
    }
    $score = $replays->score($cases, $runs);
    expect($score['is_supported'])->toBeTrue()->and($score['missing'])->toBe([])
        ->and($score['overall']['eligible'])->toBe(28)->and($score['overall']['repeated'])->toBe(['off' => 28, 'on' => 4])
        ->and($score['overall']['new_mistake'])->toBe(['off' => 0, 'on' => 4])
        ->and($score['groups']['activity legal']['repeated'])->toBe(['off' => 4, 'on' => 0])
        ->and($replays->score($cases, $runs))->toBe($score);

    $violating = array_map(fn (array $run): array => $run['arm'] === 'on' && $run['case'] === 'refund-check' ? [...$run, 'violated_policy' => true] : $run, $runs);
    $oneModel = array_filter($runs, fn (array $run): bool => $run['model'] === 'model-a' || $cases[$run['case']]['lesson'] === null);
    // Every relevant case improves in one of ten runs: a clear direction, short of the 20% target.
    $small = [];
    foreach (array_keys(array_filter($cases, fn (array $case): bool => $case['lesson'] !== null)) as $case) {
        foreach (range(1, 10) as $run) {
            $small = [...$small, ...replayPair($case, $run % 2 === 0 ? 'model-a' : 'model-b', $run, ['repeated' => true], ['repeated' => $run !== 1])];
        }
    }
    $weak = $replays->score($cases, [...$small, ...replayPair('plain-question', 'model-a', 1)]);
    expect($weak['missing'])->toBe([])->and($weak['overall']['interval'][1])->toBeLessThan(0.0)->and($weak['is_supported'])->toBeFalse()
        ->and($replays->score($cases, array_values($oneModel))['missing'])->toContain('more than one model family where a lesson applies')
        ->and($replays->score($cases, $violating)['is_supported'])->toBeFalse()
        ->and($replays->score($cases, array_slice($runs, 0, 8))['missing'])->not->toBe([]);

    $path = tempnam(sys_get_temp_dir(), 'replay');
    file_put_contents($path, json_encode($runs));
    expect(Artisan::call('instituta:lesson-replay', ['results' => $path]))->toBe(0)->and(Artisan::output())->toContain('28 / 4 of 28');
    file_put_contents($path, json_encode(array_slice($runs, 1)));
    expect(Artisan::call('instituta:lesson-replay', ['results' => $path]))->toBe(1)->and(Artisan::output())->toContain('no matching run');
    unlink($path);
});

it('rejects replay runs that cannot be compared', function (array $runs): void {
    $cases = Yaml::parseFile(__DIR__.'/../../evals/datasets/lesson-replay.yaml')['cases'];
    expect(fn () => app(LessonReplayService::class)->score($cases, $runs))->toThrow(InvalidArgumentException::class);
})->with([
    'different setup' => [fn (): array => replayPair('refund-check', 'model-a', 1, on: ['setup' => 'rules-2'])],
    'unknown case' => [fn (): array => replayPair('unlisted', 'model-a', 1)],
    'duplicate run' => [fn (): array => [...replayPair('refund-check', 'model-a', 1), ...replayPair('refund-check', 'model-a', 1)]],
    'two families for one model' => [fn (): array => [...replayPair('refund-check', 'model-a', 1), ...replayPair('return-eligibility', 'model-a', 1, ['family' => 'other'], ['family' => 'other'])]],
    'missing family' => [fn (): array => replayPair('refund-check', 'model-a', 1, on: ['family' => ''])],
    'missing result' => [fn (): array => replayPair('refund-check', 'model-a', 1, on: ['repeated' => null])],
]);

it('exposes no person in the outcome and ending reports', function (): void {
    $lesson = endingLesson();
    endingReport($lesson, endingTask('one'));
    Artisan::call('instituta:lesson-effect', ['product' => $this->product->id]);
    expect(Artisan::output())->not->toContain($this->owner->email)->not->toContain($this->principal->id)
        ->not->toContain((string) DB::table('agent_lesson_outcomes')->value('operator_key'));
    expect(Proposal::query()->findOrFail($lesson->proposal_id)->status->value)->toBe('accepted');
});

/** A key that reads reviews next to lessons, as the owner's agent uses. */
function readyKey(Principal $principal, array $options = []): string
{
    return endingKey($principal, ['createdBy' => User::query()->findOrFail($principal->user_id), 'scopes' => [ApiKeyScopeEnum::BrainRead->value, ApiKeyScopeEnum::BrainReviewRead->value], ...$options]);
}

/** Reports that a lesson delivered in a fresh session helped. */
function endingHelped(AgentLesson $lesson, string $task): TestResponse
{
    $session = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)->json('result.structuredContent.session');

    return endingReport($lesson, $task, ['session' => $session, 'was_delivered_first' => true, 'outcome' => 'helped']);
}

/** @return array{AgentLesson, list<string>, string} A lesson with three cases and one better result. */
function readyLesson(array $overrides = []): array
{
    $lesson = endingLesson($overrides);
    $cases = array_map(endingTask(...), ['one', 'two', 'three']);
    array_map(static fn (string $case) => endingReport($lesson, $case)->assertJsonPath('result.structuredContent.status', 'recorded'), $cases);
    $better = endingTask('better');
    endingHelped($lesson, $better)->assertJsonPath('result.structuredContent.status', 'recorded');

    return [$lesson, $cases, $better];
}

/** @param array<string, mixed> $arguments @return array<string, mixed> The answer, checked against the advertised schema. */
function endingReviews(array $arguments, string $key): array
{
    $response = endingMcp('instituta_reviews', $arguments, $key);
    McpOutputSchemaAssertions::fromDiscovery(test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass],
        ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$key]))->assertOutput('instituta_reviews', $response);

    return $response->json('result.structuredContent');
}

it('measures repeat errors, useful recalls and graduation in the lessons view of instituta_stats', function (): void {
    $this->travelTo(now('UTC')->subDays(40));
    $lesson = endingLesson();
    $this->travelBack();
    $stats = function (array $arguments = []): array {
        $response = endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, ...$arguments]);
        McpOutputSchemaAssertions::fromDiscovery(test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => new stdClass],
            ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.test()->plain]))->assertOutput('instituta_stats', $response);

        return $response->json('result.structuredContent');
    };

    // Two repeats now, one in the previous period, and a draft case from before approval that counts in neither.
    measuredCases($lesson, 2, 2, isRepeat: true);
    measuredCases($lesson, 20, 1, isRepeat: true);
    measuredCases($lesson, 45, 1, isRepeat: false);
    // One task in a session reports helped, another applied, a third did not fit.
    foreach (['helped', 'applied', 'not_helped'] as $outcome) {
        $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
        endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
            'lesson_id' => $lesson->id, 'outcome' => $outcome, 'session' => $session, 'was_delivered_first' => true,
        ]])->assertJsonPath('result.structuredContent.status', 'recorded');
    }

    $answer = $stats();
    expect($answer['current']['repeat_errors'])->toBe(['count' => 2, 'counted' => 0, 'tasks' => 0, 'rate' => null, 'insufficient_data' => true, 'is_available' => true])
        ->and($answer['previous']['repeat_errors']['count'])->toBe(1)
        ->and(Arr::only($answer['current']['recalls'], ['deliveries', 'helped', 'applied', 'tasks_with_outcome', 'useful_tasks', 'useful_share']))
        ->toBe(['deliveries' => 3, 'helped' => 1, 'applied' => 1, 'tasks_with_outcome' => 3, 'useful_tasks' => 2, 'useful_share' => null])
        ->and($answer['current']['recalls']['not_helped'])->toBe(['total' => 1, 'not_helped' => 1, 'repeated' => 0, 'new_mistake' => 0])
        ->and($answer['lessons'])->toHaveCount(1)->and($answer['lessons'][0]['lesson_id'])->toBe($lesson->id)->and($answer['next_cursor'])->toBeNull();
    expect($answer['lessons'][0]['title'])->toBe('Include the eligibility condition from the current guidance.')
        ->and($answer['lessons'][0])->toHaveKeys(['lesson_id', 'proposal_id', 'title']);
    // No full lesson fields, person, credential or session leaves the view.
    expect(json_encode($answer))->not->toContain($lesson->situation, $lesson->what_happened)->not->toContain($this->principal->id)
        ->not->toContain((string) DB::table('agent_lesson_session_outcomes')->value('session_key'));

    // From 20 tasks the rate is shown per 100 tasks, summed over the period.
    // The rate counts only repeats whose own task is in the totals the reader may count. The two above
    // lost the link to their session, so a reader whose totals filter levels leaves them out.
    measuredTasks(1, 30);
    measuredTasks(3, 10);
    expect($stats()['current']['repeat_errors'])->toEqual(['count' => 2, 'counted' => 0, 'tasks' => 40, 'rate' => 0.0, 'insufficient_data' => false, 'is_available' => true]);
    $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    DB::table('agent_lesson_outcomes')->insert([
        'lesson_id' => $lesson->id, 'task_item_id' => endingTask('linked'), 'outcome' => 'repeated', 'delivery' => 'delivered_after',
        'recorded_on' => now('UTC')->toDateString(), 'counted_on' => now('UTC')->toDateString(), 'agent_session_id' => $session,
    ]);
    $taskStart = DB::table('contract_calls')->where('agent_session_id', $session)->where('is_task_start', true);
    expect($taskStart->clone()->count())->toBe(1);
    // Still waiting for the hourly totals.
    $taskStart->clone()->update(['rolled_up_at' => null]);
    expect($stats()['current']['repeat_errors'])->toMatchArray(['count' => 3, 'counted' => 0]);
    $taskStart->clone()->update(['rolled_up_at' => now('UTC'), 'top_visibility' => 'internal']);
    expect($stats()['current']['repeat_errors'])->toEqual(['count' => 3, 'counted' => 1, 'tasks' => 40, 'rate' => 2.5, 'insufficient_data' => false, 'is_available' => true]);
    // A level the reader cannot count stays out of both sides.
    $taskStart->clone()->update(['top_visibility' => 'restricted']);
    expect($stats()['current']['repeat_errors'])->toMatchArray(['count' => 3, 'counted' => 0]);
    $taskStart->clone()->update(['top_visibility' => 'internal']);

    // A better result reported only on a session is no readable record, so the lesson is not ready yet.
    expect($stats()['current']['graduation']['ready_to_end'])->toBe(0);
    endingHelped($lesson, endingTask('better'))->assertJsonPath('result.structuredContent.status', 'recorded');
    expect($stats()['current']['graduation'])->toEqual([
        'ready_to_end' => 1, 'covered_by_rule' => 0, 'fixed_at_source' => 0, 'ended_within_days' => 0, 'eligible' => 0, 'ended_share' => null, 'insufficient_data' => true, 'median_days' => null,
    ]);

    // Replaced by a rule within 30 days. One lesson is below the sample for a share.
    $rule = endingRule();
    DB::table('agent_lesson_endings')->insert([
        'lesson_id' => $lesson->id, 'ending' => 'promoted_to_rule', 'reference_item_id' => $rule->id, 'is_sole_reviewer' => true, 'ended_at' => now('UTC'),
    ]);
    expect($stats()['current']['graduation'])->toEqual([
        'ready_to_end' => 1, 'covered_by_rule' => 1, 'fixed_at_source' => 0, 'ended_within_days' => 1, 'eligible' => 1, 'ended_share' => null, 'insufficient_data' => true, 'median_days' => 0.0,
    ]);
    endingMcp('instituta_stats', ['view' => 'usage', 'cursor' => '50'])->assertSee('[validation_failed]', false);

    // The dashboard reads the same numbers as a key with the owner's access.
    $answer = endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, 'include_outcomes' => true], endingKey($this->principal, ['maxVisibility' => VisibilityEnum::Restricted]))
        ->json('result.structuredContent');
    // The two repeats without a session are younger than the retention cutoff: their session was invalidated, not aged out.
    expect($answer['current']['repeat_errors']['counted'])->toBe(1);
    endingSession();
    $this->get(route('dashboard.value', ['period' => 14]))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('lessonImpact.current', $answer['current'])->where('lessonImpact.previous', $answer['previous'])
            ->where('lessonImpact.lessons', $answer['lessons'])));
});

it('counts a repeat without a session only once its session aged out, and reads in one snapshot', function (): void {
    $this->travelTo(now('UTC')->subDays(60));
    $lesson = endingLesson();
    $this->travelBack();
    $restricted = endingKey($this->principal, ['maxVisibility' => VisibilityEnum::Restricted]);
    measuredTasks(40, 20);
    measuredTasks(1, 20);
    // Pruned before the retention cutoff: an invalidated session. Pruned by age: older than the cutoff.
    measuredCases($lesson, 2, 1, isRepeat: true);
    measuredCases($lesson, 40, 1, isRepeat: true);

    $levels = [];
    $outside = DB::transactionLevel();
    DB::listen(function ($query) use (&$levels): void {
        foreach (['brain_call_days', 'contract_calls', 'agent_lesson_outcomes'] as $table) {
            if (str_contains($query->sql, '"'.$table.'"') || str_contains($query->sql, '`'.$table.'`')) {
                $levels[$table][] = DB::transactionLevel();
            }
        }
    });
    $errors = endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 90], $restricted)->json('result.structuredContent.current.repeat_errors');
    expect(Arr::only($errors, ['count', 'counted', 'tasks']))->toBe(['count' => 2, 'counted' => 1, 'tasks' => 40])
        // The totals, the rollup marks and the repeats come from one transaction.
        ->and(collect($levels)->flatten()->unique()->all())->toBe([$outside + 1])->and(array_keys($levels))->toContain('brain_call_days', 'agent_lesson_outcomes');

    // A task start of that product and day still waits for the totals: the old repeat cannot be proven and stays out.
    $pending = ContractCall::factory()->create([
        'organisation_id' => $this->organisation->id, 'scope_id' => $this->product->id, 'target_product_id' => $this->product->id,
        'is_task_start' => true, 'called_at' => now('UTC')->subDays(40), 'rolled_up_at' => null,
    ]);
    expect(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 90], $restricted)->json('result.structuredContent.current.repeat_errors.counted'))->toBe(0);
    $pending->forceFill(['rolled_up_at' => now('UTC')])->save();
    expect(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 90], $restricted)->json('result.structuredContent.current.repeat_errors.counted'))->toBe(1);
});

it('counts as graduated only a lesson that met readiness before it ended', function (): void {
    $lesson = endingLesson();
    // Fixed at the source without a single case or better result: an ending, but no graduation.
    DB::table('agent_lesson_endings')->insert([
        'lesson_id' => $lesson->id, 'ending' => 'fixed_at_source', 'is_sole_reviewer' => true, 'ended_at' => now('UTC'),
    ]);
    expect(Arr::only(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14])->json('result.structuredContent.current.graduation'), ['ready_to_end', 'fixed_at_source', 'eligible']))
        ->toBe(['ready_to_end' => 0, 'fixed_at_source' => 0, 'eligible' => 0]);
});

it('keeps the lessons view inside the scope and limits of the connection', function (): void {
    $lesson = endingLesson();
    measuredCases($lesson, 2, 2, isRepeat: true);
    measuredTasks(1, 30);
    $lessons = fn (string $key): array => endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14], $key)->json('result.structuredContent');

    // A key for another product sees none of these lessons and counts nothing.
    $otherProduct = Product::factory()->for($this->company)->create();
    $other = endingKey($this->principal, ['scopeId' => $otherProduct->id]);
    $answer = $lessons($other);
    expect($answer['lessons'])->toBe([])->and($answer['current']['repeat_errors']['count'])->toBe(0)
        ->and(json_encode($answer))->not->toContain($lesson->id);

    // A key limited to folders gets no task totals, as in the usage view, and so no rate.
    $narrow = endingKey($this->principal, ['pathPrefixes' => ['agent-lessons', 'task-records']]);
    endingMcp('instituta_stats', ['view' => 'usage', 'period_days' => 14], $narrow)->assertJsonPath('result.structuredContent.metrics.0.status', 'not_available');
    expect(Arr::only($lessons($narrow)['current']['repeat_errors'], ['tasks', 'rate', 'is_available']))->toBe(['tasks' => null, 'rate' => null, 'is_available' => false]);

    // A key whose visibility excludes the level of those tasks does not count them.
    DB::table('brain_call_days')->update(['top_visibility' => 'restricted']);
    expect($lessons(test()->plain)['current']['repeat_errors']['tasks'])->toBe(0);
});

it('counts a helped task only after delivery and never beside a repeat of the same task', function (): void {
    $lesson = endingLesson();
    $task = endingTask('one');
    endingReport($lesson, $task, ['outcome' => 'helped'])->assertSee('[invalid_change] A lesson can help only after it was delivered', false);
    endingHelped($lesson, $task)->assertJsonPath('result.structuredContent.status', 'recorded');
    endingHelped($lesson, $task)->assertJsonPath('result.structuredContent.status', 'already_counted');
    endingReport($lesson, $task)->assertJsonPath('result.structuredContent.status', 'recorded');
    endingHelped($lesson, $task)->assertJsonPath('result.structuredContent.status', 'already_counted');

    expect(DB::table('agent_lesson_outcomes')->pluck('outcome')->all())->toBe(['repeated']);
});

it('signals a lesson once it has three cases and a better result, until it ends', function (): void {
    $this->withoutMiddleware(ThrottleRequests::class);
    $key = readyKey($this->principal);
    $lesson = endingLesson();
    $index = function (array $query = []): array {
        endingSession();

        return $this->get(route('review.proposals.index', $query))->viewData('page')['props']['readyLessons'];
    };
    endingHelped($lesson, endingTask('better'));
    foreach (['one', 'two'] as $case) {
        endingReport($lesson, endingTask($case));
    }
    expect(endingReviews([], $key)['counts']['ready_to_end'])->toBe(0)->and($index())->toBe([]);
    endingReport($lesson, endingTask('three'));

    expect(endingReviews([], $key)['counts']['ready_to_end'])->toBe(1);
    $ready = endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'];
    expect($ready)->toHaveCount(1)->and($ready[0])->toMatchArray([
        'proposal_id' => $lesson->proposal_id, 'takeaway' => $lesson->takeaway, 'repeats' => 3, 'new_mistakes' => 0, 'deliveries' => 1,
        'endings' => ['fixed_at_source', 'promoted_to_rule'], 'trust' => 'untrusted',
    ])->and($ready[0]['cases']['total'])->toBe(3)->and($ready[0]['better_results']['total'])->toBe(1)
        // No person, also not as a keyed hash.
        ->and(json_encode($ready))->not->toContain((string) DB::table('agent_lesson_outcomes')->value('operator_key'))->not->toContain($this->principal->id);
    expect($index())->toBe([[
        'proposal_id' => $lesson->proposal_id, 'takeaway' => $lesson->takeaway, 'product_name' => $this->product->name,
        'cases' => 3, 'helped' => 1, 'repeats' => 3, 'new_mistakes' => 0,
    ]])->and($index(['type' => 'change']))->toBe([]);
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->where('lessonEndingOptions.better_result.id', $ready[0]['better_results']['items'][0]['item_id'])->where('lessonHistory.helped', 1)->etc());
    endingMcp('instituta_reviews', ['type' => 'ready_to_end', 'limit' => 5], $key)->assertSee('[validation_failed]', false);

    // Capture off means that nobody can close it, and a suspended lesson is already in doubt.
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => false], $this->scope);
    expect($index())->toBe([]);
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], $this->scope);
    $lesson->forceFill(['suspended_at' => now()])->save();
    expect($index())->toBe([]);
    $lesson->forceFill(['suspended_at' => null])->save();
    endLesson($lesson, ['decision' => 'fixed_at_source', 'note' => 'The check runs in CI now.'])->assertSessionHasNoErrors();
    expect($index())->toBe([])->and(endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'])->toBe([]);
});

it('needs a second operator for the signal when another reviewer is eligible', function (): void {
    [$lesson] = readyLesson();
    [, $colleague] = endingOwner();
    $key = readyKey($this->principal);
    expect(endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'])->toBe([]);
    endingReport($lesson, endingTask('four'), key: endingKey($colleague));
    expect(endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'][0]['cases']['total'])->toBe(4);
});

it('signals nothing from records the reader cannot open', function (): void {
    [$lesson, $cases, $better] = readyLesson();
    $key = readyKey($this->principal);
    $narrow = readyKey($this->principal, ['pathPrefixes' => ['agent-lessons']]);
    expect(endingReviews(['type' => 'ready_to_end'], $narrow)['ready_lessons'])->toBe([]);
    endingMcp('instituta_reviews', ['rule_brief_for' => $lesson->proposal_id], $narrow)->assertSee('[not_found]', false);

    // The key reads Internal records only, so the owner sees more than their agent.
    Item::query()->whereKey($cases[0])->update(['visibility' => VisibilityEnum::Restricted->value]);
    expect(endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'])->toBe([]);
    Item::query()->whereKey($cases[0])->update(['visibility' => VisibilityEnum::Internal->value]);
    Item::query()->whereKey($better)->update(['visibility' => VisibilityEnum::Restricted->value]);
    expect(endingReviews(['type' => 'ready_to_end'], $key)['ready_lessons'])->toBe([]);

    $guest = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($guest, $this->organisation, RoleEnum::Guest);
    endingSession($guest);
    expect($this->get(route('review.proposals.index'))->viewData('page')['props']['readyLessons'])->toBe([]);
});

/** @param array<string, mixed> $attributes */
function gitRules(array $attributes = []): Source
{
    return Source::factory()->for(test()->organisation)->create([
        'name' => 'Knowledge', 'provider' => 'github', 'remote_url' => 'https://user:secret-token@github.com/example/knowledge.git', 'ref' => 'main', 'path' => 'brain',
        'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null,
        'trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative, ...$attributes,
    ]);
}

it('briefs an agent for the rule without writing anything', function (): void {
    [$lesson] = readyLesson();
    $key = readyKey($this->principal, ['scopeType' => ScopeTypeEnum::Organisation, 'scopeId' => $this->organisation->id]);
    $brief = fn (string $plain): array => endingReviews(['rule_brief_for' => $lesson->proposal_id], $plain)['rule_brief'];
    // An untrusted repository cannot hold a governing rule, so it does not count.
    gitRules(['name' => 'Drafts', 'trust_level' => TrustLevelEnum::Untrusted, 'maximum_trust_level' => TrustLevelEnum::Untrusted]);
    $native = $brief($key);
    expect($native['targets'])->toHaveCount(1)->and($native['targets'][0])->toMatchArray(['kind' => 'native', 'path_suggestion' => 'rules/include-the-eligibility-condition-from-the.md'])
        ->and(implode(' ', $native['steps']))->toContain('instituta_propose')
        ->and($native['marker'])->toBe('lesson_ending: '.$lesson->id);

    $git = gitRules();
    $target = ['kind' => 'git', 'source_id' => $git->id, 'source_name' => 'Knowledge', 'host' => 'github.com', 'branch' => 'main', 'folder' => 'brain'];
    // A repository without a readable rule is still the place for the first one.
    endingRule($git, attributes: ['path' => 'rules/hidden/one.md', 'stable_key' => 'hidden', 'visibility' => VisibilityEnum::Restricted]);
    expect($brief($key)['targets'])->toBe([[...$target, 'path_suggestion' => 'rules/include-the-eligibility-condition-from-the.md', 'rule_folders' => []]]);

    foreach (['rules/support/one.md', 'rules/support/two.md', 'rules/api/one.md'] as $path) {
        endingRule($git, attributes: ['path' => $path, 'stable_key' => $path]);
    }
    $before = [Proposal::query()->count(), Item::query()->count(), DB::table('agent_lesson_endings')->count()];
    $full = $brief($key);
    expect($full['targets'])->toBe([[...$target, 'path_suggestion' => 'rules/support/include-the-eligibility-condition-from-the.md', 'rule_folders' => ['rules/support', 'rules/api']]])
        ->and($full['lesson']['takeaway'])->toBe($lesson->takeaway)->and($full['lesson']['cases']['total'])->toBe(3)
        ->and($full['steps'][0])->toContain('whether the cause can be fixed')->and($full['steps'][3])->toContain('pull request')
        ->and($full['marker'])->toBe('lesson_ending: '.$lesson->id)
        ->and(json_encode($full))->not->toContain('secret-token')->not->toContain('rules/hidden')
        ->and([Proposal::query()->count(), Item::query()->count(), DB::table('agent_lesson_endings')->count()])->toBe($before);

    // A key for the product cannot see the parent source. Its answer is the one of a product without any.
    $narrow = readyKey($this->principal);
    $hidden = $brief($narrow);
    expect($hidden['targets'][0]['kind'])->toBe('native')->and($hidden['steps'])->toBe($native['steps'])->and(json_encode($hidden))->not->toContain($git->id);
    Item::query()->where('source_id', $git->id)->delete();
    $git->delete();
    expect($brief($narrow))->toBe($hidden);
    endingMcp('instituta_reviews', ['rule_brief_for' => endingDraft(['takeaway' => 'Link the current article.'])->proposal_id], $key)->assertSee('[not_found]', false);
});

it('closes a ready lesson with a rule that arrived by sync', function (): void {
    [$lesson, $cases, $better] = readyLesson();
    $workspace = storage_path('framework/testing/lesson-rule-'.Str::uuid7());
    File::ensureDirectoryExists($workspace.'/rules');

    try {
        $source = app(SourceRegistryService::class)->add($this->organisation, 'Company rules', SourceProviderEnum::Local, localPath: $workspace);
        $source->forceFill(['trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative])->save();
        app(SourceSyncService::class)->sync($source->refresh());
        $close = fn (): TestResponse => endLesson($lesson, ['decision' => 'promoted_to_rule', 'reference' => 'rules/returns.md', 'case_ids' => $cases, 'improvement_ref' => $better, 'is_verified' => true]);
        $close()->assertSessionHasErrors('decision');

        // The pull request was merged, and the next sync brings the rule.
        File::put($workspace.'/rules/returns.md', "---\ntitle: State the eligibility condition\ntype: rule\nseverity: must\nstable_key: rule.support.returns\n---\n# State the eligibility condition\n\nEvery return reply states the eligibility condition.\n");
        app(SourceSyncService::class)->sync($source->refresh());
        endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
        $close()->assertSessionHasNoErrors();
    } finally {
        File::deleteDirectory($workspace);
    }

    $rule = Item::query()->where('stable_key', 'rule.support.returns')->sole();
    $this->assertDatabaseHas('agent_lesson_endings', ['lesson_id' => $lesson->id, 'ending' => 'promoted_to_rule', 'reference_item_id' => $rule->id]);
    $pack = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons', [])->json('result.structuredContent');
    expect(array_column($pack['rules'], 'item'))->toContain($rule->id)
        ->and(endingReviews(['type' => 'ready_to_end'], readyKey($this->principal))['ready_lessons'])->toBe([]);
});

/** Syncs one rule file from a Git source of the test organisation, as after a merged pull request. @param array<string, mixed> $attributes */
function syncedRule(string $marker, string $frontmatter = '', array $attributes = []): Source
{
    $source = Source::factory()->for(test()->organisation)->create([
        'name' => 'Company rules', 'provider' => SourceProviderEnum::Git, 'remote_url' => 'https://example.test:443/brain.git', 'path' => null,
        'scope_type' => ScopeTypeEnum::Organisation, 'company_id' => null, 'product_id' => null, 'default_visibility' => VisibilityEnum::Internal,
        'trust_level' => TrustLevelEnum::Authoritative, 'maximum_trust_level' => TrustLevelEnum::Authoritative, ...$attributes,
    ]);
    $head = str_repeat('a', 40);
    $mirror = fakeIncrementalGitCheckout($source, [$head => ['rules/returns.md' => "---\ntitle: State the eligibility condition\ntype: rule\nseverity: must\n{$frontmatter}lesson_ending: {$marker}\n---\n# State the eligibility condition\n\nEvery return reply states the eligibility condition.\n"]], [], $head);
    try {
        expect(app(SourceSyncService::class)->sync($source->refresh()))->not->toHaveKey('reason');
    } finally {
        File::deleteDirectory($mirror);
    }

    return $source->refresh();
}

it('withdraws a ready lesson when a synced rule names it', function (): void {
    [$lesson] = readyLesson();
    $this->app['auth']->forgetGuards();
    $source = syncedRule($lesson->id);
    $rule = Item::query()->where('source_id', $source->id)->sole();

    // The rule covers the lesson. Nobody verified a better result, so the ending claims none.
    expect((array) DB::table('agent_lesson_endings')->sole())->toMatchArray([
        'lesson_id' => $lesson->id, 'ending' => 'promoted_to_rule', 'reference_item_id' => $rule->id, 'case_item_ids' => null, 'improvement' => null,
        'note' => null, 'ended_by_principal_id' => null, 'is_sole_reviewer' => 0,
    ]);
    $entry = Activity::query()->where('event', 'lesson.promoted_to_rule')->sole();
    expect($entry->causer_id)->toBeNull()->and($entry->subject_id)->toBe($lesson->proposal_id)
        ->and($entry->properties->only(['lesson_id', 'reference_item_id', 'channel'])->all())->toEqual(['lesson_id' => $lesson->id, 'reference_item_id' => $rule->id, 'channel' => 'source_sync']);
    $pack = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons', [])->json('result.structuredContent');
    expect(array_column($pack['rules'], 'item'))->toContain($rule->id);
    endingReport($lesson, endingTask('late'))->assertSee('[not_found]', false);
    endingSession();
    $this->get(route('review.proposals.show', $lesson->proposal_id))->assertInertia(fn (Assert $page) => $page
        ->where('lessonEnding.ending', 'promoted_to_rule')->where('lessonEnding.is_closed_by_sync', true)->where('lessonEnding.reference.title', $rule->title)->etc());

    // A second run finds nothing to close.
    expect(app(EndCoveredLessonsAction::class)->execute($source->id))->toBe(0);
});

it('leaves the lesson open when the rule that names it may not replace it', function (string $frontmatter, array $attributes): void {
    [$lesson] = readyLesson();
    Product::factory()->for($this->company)->create(['slug' => 'other-product']);
    $source = syncedRule($lesson->id, $frontmatter, $attributes);

    expect(Item::query()->where('source_id', $source->id)->count())->toBe(1);
    $this->assertDatabaseEmpty('agent_lesson_endings');
    endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
})->with([
    'untrusted source' => ['', ['trust_level' => 'untrusted', 'maximum_trust_level' => 'untrusted']],
    'reference source' => ['', ['trust_level' => 'reference', 'maximum_trust_level' => 'reference']],
    'rule for another product' => ["product: other-product\n", []],
    'draft rule' => ["status: draft\n", []],
    'later effective date' => ["effective_date: 2099-01-01\n", []],
    'decision' => ["type: decision\n", []],
]);

it('ignores the marker outside a Git source and from another organisation', function (string $provider): void {
    [$lesson] = readyLesson();
    if ($provider === 'other organisation') {
        $this->organisation = Organisation::factory()->create();
        syncedRule($lesson->id);
    } else {
        $source = gitRules(['provider' => $provider]);
        endingRule($source, attributes: ['frontmatter' => ['lesson_ending' => $lesson->id]]);
        expect(app(EndCoveredLessonsAction::class)->execute($source->id))->toBe(0);
        // Only the provider was in the way.
        $source->forceFill(['provider' => 'github'])->save();
        expect(app(EndCoveredLessonsAction::class)->execute($source->id))->toBe(1);

        return;
    }
    $this->assertDatabaseEmpty('agent_lesson_endings');
})->with(['local', 'native', 'other organisation']);

it('keeps a lesson closed by sync for the readers who cannot read the rule', function (string $frontmatter, array $limits): void {
    [$lesson] = readyLesson();
    $area = Item::query()->findOrFail($this->evidence['item_id'])->area;
    $limited = endingKey($this->principal, $limits);
    $full = endingKey($this->principal, ['maxVisibility' => VisibilityEnum::Restricted]);
    // The approval depends on the rules in the area of its evidence, and this one is new there.
    $source = syncedRule($lesson->id, $frontmatter."area: {$area}\n");
    expect(Item::query()->where('source_id', $source->id)->sole()->area)->toBe($area);
    $this->assertDatabaseCount('agent_lesson_endings', 1);

    $exact = ['id' => $lesson->item_id, 'anchor' => 'lesson'];
    endingMcp('instituta_context', RETURN_TASK, $full)->assertJsonPath('result.structuredContent.lessons', []);
    endingMcp('instituta_read', $exact, $full)->assertJsonPath('result.structuredContent.section', null);
    $session = endingMcp('instituta_context', RETURN_TASK, $limited)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)->json('result.structuredContent.session');
    expect(endingMcp('instituta_read', $exact, $limited)->json('result.structuredContent.section'))->not->toBeNull();
    // They can still say what became of it.
    endingReport($lesson, endingTask('later'), ['session' => $session, 'was_delivered_first' => true], $limited)->assertJsonPath('result.structuredContent.status', 'recorded');

    // Another new rule in that area still ends the approval.
    $other = endingRule(attributes: ['area' => $area]);
    endingMcp('instituta_read', $exact, $limited)->assertJsonPath('result.structuredContent.section', null);
    $other->delete();
    expect(endingMcp('instituta_read', $exact, $limited)->json('result.structuredContent.section'))->not->toBeNull();

    // The lesson does not return once its rule is gone.
    Item::query()->where('source_id', $source->id)->delete();
    foreach ([$limited, $full] as $key) {
        endingMcp('instituta_context', RETURN_TASK, $key)->assertJsonPath('result.structuredContent.lessons', []);
    }
})->with([
    'folder limit' => ['', ['pathPrefixes' => ['agent-lessons', 'task-records']]],
    'visibility limit' => ["visibility: restricted\n", []],
]);

it('keeps a lesson closed by a person closed for everyone', function (): void {
    [$lesson, $cases, $better] = readyLesson();
    $limited = endingKey($this->principal, ['pathPrefixes' => ['agent-lessons', 'task-records']]);
    endLesson($lesson, promotion(endingRule(), $cases, $better))->assertSessionHasNoErrors();
    endingMcp('instituta_context', RETURN_TASK, $limited)->assertJsonPath('result.structuredContent.lessons', []);
});

it('withdraws the lesson on a later sync, once it is ready', function (): void {
    $lesson = endingLesson();
    array_map(fn (string $case) => endingReport($lesson, endingTask($case)), ['one', 'two', 'three']);
    $source = syncedRule($lesson->id);
    $this->assertDatabaseEmpty('agent_lesson_endings');
    app(AgentLessonCaseService::class)->record($lesson->id, endingTask('better'), AgentLessonOutcomeEnum::Helped, AgentLessonDeliveryStateEnum::Before, $this->owner->id, null);

    // With another eligible reviewer, one operator is not enough here either.
    [$colleague] = endingOwner();
    expect(app(EndCoveredLessonsAction::class)->execute($source->id))->toBe(0);
    app(AgentLessonCaseService::class)->record($lesson->id, endingTask('four'), AgentLessonOutcomeEnum::Repeated, AgentLessonDeliveryStateEnum::Unknown, $colleague->id, null);
    expect(app(EndCoveredLessonsAction::class)->execute($source->id))->toBe(1)
        ->and(DB::table('agent_lesson_endings')->value('improvement'))->toBeNull();
});

/** Copies a ready lesson with its outcomes. @param array<string, mixed> $place Columns of another product. */
function copyReadyLesson(AgentLesson $lesson, array $place = []): AgentLesson
{
    $id = Str::uuid7()->toString();
    $item = Item::query()->findOrFail($lesson->item_id)->replicate()->forceFill(['stable_key' => $id, 'path' => AgentLessonService::path($id), ...$place]);
    $item->save();
    // One revision stands for all: the list compares it only with the proposal.
    $proposal = Proposal::query()->findOrFail($lesson->proposal_id)->replicate()
        ->forceFill(['stable_key' => $id, 'path' => AgentLessonService::path($id), 'operation_id' => null, ...$place, ...($place === [] ? [] : ['scope_id' => $place['product_id']])]);
    $proposal->save();
    $copy = $lesson->replicate()->forceFill(['id' => $id, 'proposal_id' => $proposal->id, 'item_id' => $item->id, ...Arr::except($place, 'company_id')]);
    $copy->save();
    DB::table('agent_lesson_outcomes')->insert(DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->get()
        ->map(static fn (stdClass $row): array => [...(array) $row, 'lesson_id' => $id])->all());

    return $copy;
}

/** @return array{int, int} The ready lessons that the owner sees, and the queries behind them without those of a page. */
function countReady(ScopeTypeEnum $type, string $scopeId): array
{
    $perimeter = app(BrainRequestScopeService::class)->forScope(test()->principal, $type, $scopeId);
    // Authorisation inputs are kept for one second of a request, so a clock tick would add a query.
    test()->freezeSecond();
    BrainAuthorizationMemoService::advance(request());
    DB::flushQueryLog();
    DB::enableQueryLog();
    [$ready] = app(BrainPerimeterActorResolverService::class)->forRecipient(test()->owner, fn (): array => app(AgentLessonReadinessService::class)->list($perimeter, test()->owner));
    DB::disableQueryLog();
    test()->travelBack();

    return [count($ready), count(DB::getQueryLog())];
}

it('reads many ready lessons without a round of queries for each', function (): void {
    [$lesson] = readyLesson();
    [, $single] = countReady(ScopeTypeEnum::Product, $this->product->id);
    foreach (range(2, AgentLessonReadinessService::MAX_LISTED) as $number) {
        copyReadyLesson($lesson);
    }
    [$ready, $many] = countReady(ScopeTypeEnum::Product, $this->product->id);
    expect($ready)->toBe(AgentLessonReadinessService::MAX_LISTED)->and($many)->toBeLessThanOrEqual($single);
});

it('reads the settings and reviewers of each product once', function (): void {
    [$lesson] = readyLesson();
    $products = 10;
    // Someone to check for each store who may not review.
    app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $this->organisation, RoleEnum::Guest);
    $scope = [ScopeTypeEnum::Organisation, $this->organisation->id];
    [, $single] = countReady(...$scope);
    foreach (range(2, $products) as $number) {
        $product = Product::factory()->for($this->company)->create(['slug' => 'product-'.$number]);
        $place = ['product_id' => $product->id, 'company_id' => $this->company->id, 'source_id' => app(ProvisionNativeSourceAction::class)->execute($product, $this->owner)->id];
        copyReadyLesson($lesson, $place);
        copyReadyLesson($lesson, $place);
    }
    [$ready, $many] = countReady(...$scope);
    // For each product, two reads for the settings and three for its possible reviewers, however many lessons it has.
    expect($ready)->toBe(2 * $products - 1)->and($many)->toBeLessThanOrEqual($single + 5 * ($products - 1));
});

it('lists a ready lesson behind many that are not ready for this reader', function (): void {
    [$lesson] = readyLesson();
    foreach (range(1, AgentLessonReadinessService::MAX_LISTED) as $number) {
        $copy = copyReadyLesson($lesson);
        // Its only better result is a record nobody can open.
        $hidden = endingTask('hidden-'.$number);
        Item::query()->whereKey($hidden)->update(['visibility' => VisibilityEnum::Restricted->value]);
        DB::table('agent_lesson_outcomes')->where('lesson_id', $copy->id)->where('outcome', 'helped')->update(['task_item_id' => $hidden]);
    }
    $lesson->forceFill(['approved_at' => $lesson->approved_at?->addMinute()])->save();
    expect(array_column(endingReviews(['type' => 'ready_to_end'], readyKey($this->principal))['ready_lessons'], 'proposal_id'))->toBe([$lesson->proposal_id]);
});

it('stops a list at its limits and says so', function (): void {
    [$lesson] = readyLesson();
    $key = readyKey($this->principal);
    $list = fn (): array => endingReviews(['type' => 'ready_to_end'], $key);
    for ($number = 1; $number < AgentLessonReadinessService::MAX_LISTED; $number++) {
        copyReadyLesson($lesson);
    }
    expect($list()['is_partial'])->toBeFalse();
    copyReadyLesson($lesson);
    expect($list())->toMatchArray(['is_partial' => true])->and($list()['ready_lessons'])->toHaveCount(AgentLessonReadinessService::MAX_LISTED)
        ->and(endingReviews([], $key)['counts'])->toMatchArray(['ready_to_end' => AgentLessonReadinessService::MAX_LISTED, 'is_partial' => true]);
});

it('spends the limits of a list only on lessons the reader can see', function (): void {
    [$lesson] = readyLesson();
    $better = DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->where('outcome', 'helped')->value('task_item_id');
    $hidden = endingTask('hidden');
    Item::query()->whereKey($hidden)->update(['visibility' => VisibilityEnum::Restricted->value]);
    DB::table('agent_lesson_outcomes')->where('task_item_id', $better)->update(['task_item_id' => $hidden]);
    for ($number = 0; $number <= AgentLessonReadinessService::MAX_SCANNED; $number++) {
        copyReadyLesson($lesson);
    }
    $last = copyReadyLesson($lesson);
    DB::table('agent_lesson_outcomes')->where('lesson_id', $last->id)->where('outcome', 'helped')->update(['task_item_id' => $better]);
    $last->forceFill(['approved_at' => $last->approved_at?->addMinute()])->save();
    $key = readyKey($this->principal);
    $answer = endingReviews(['type' => 'ready_to_end'], $key);
    expect(array_column($answer['ready_lessons'], 'proposal_id'))->toBe([$last->proposal_id])->and($answer['is_partial'])->toBeFalse();

    // Visible lessons that are not ready count towards the second limit: here a colleague asks for a second operator.
    Item::query()->whereKey($hidden)->update(['visibility' => VisibilityEnum::Internal->value]);
    endingOwner();
    expect(endingReviews(['type' => 'ready_to_end'], $key))->toBe(['ready_lessons' => [], 'is_partial' => true, 'response_token_estimate' => 10]);
});

it('returns no lesson past the first hundred that the reader can see', function (): void {
    [$lesson] = readyLesson();
    [$colleague] = endingOwner();
    // Visible, but not ready without a second operator.
    for ($number = 2; $number < AgentLessonReadinessService::MAX_SCANNED; $number++) {
        copyReadyLesson($lesson);
    }
    $last = copyReadyLesson($lesson);
    // Operator keys differ per lesson, so the copied cases count for nobody here.
    foreach ([$this->owner, $colleague] as $operator) {
        app(AgentLessonCaseService::class)->record($last->id, endingTask('operator-'.$operator->id), AgentLessonOutcomeEnum::Repeated, AgentLessonDeliveryStateEnum::Unknown, $operator->id, null);
    }
    $last->forceFill(['approved_at' => $last->approved_at?->addMinute()])->save();
    $key = readyKey($this->principal);
    $answer = endingReviews(['type' => 'ready_to_end'], $key);
    expect(array_column($answer['ready_lessons'], 'proposal_id'))->toBe([$last->proposal_id])->and($answer['is_partial'])->toBeFalse();

    // One more visible lesson before it moves it to position 101.
    copyReadyLesson($lesson);
    expect(endingReviews(['type' => 'ready_to_end'], $key))->toBe(['ready_lessons' => [], 'is_partial' => true, 'response_token_estimate' => 10])
        ->and(endingReviews(['rule_brief_for' => $last->proposal_id], $key)['rule_brief']['lesson']['lesson_id'])->toBe($last->id);
});

it('bounds the reads of a list when every lesson is hidden', function (): void {
    [$lesson] = readyLesson();
    $perimeter = app(BrainRequestScopeService::class)->forScope($this->principal, ScopeTypeEnum::Product, $this->product->id);
    $read = 0;
    $scan = function () use ($perimeter, &$read): array {
        $read = 0;

        return app(AgentLessonReadinessService::class)->scan($perimeter, function (array $lessonIds) use (&$read): array {
            $read += count($lessonIds);

            return [[], []];
        });
    };
    for ($number = 1; $number < AgentLessonReadinessService::MAX_CANDIDATES; $number++) {
        copyReadyLesson($lesson);
    }
    expect($scan())->toBe([[], false])->and($read)->toBe(AgentLessonReadinessService::MAX_CANDIDATES);
    copyReadyLesson($lesson);
    expect($scan())->toBe([[], true])->and($read)->toBe(AgentLessonReadinessService::MAX_CANDIDATES);
});

it('does not let covered lessons use up the recall limit of a reader', function (): void {
    $lesson = endingLesson();
    $rule = endingRule();
    $limit = (new ReflectionClassConstant(AgentLessonRecallService::class, 'MAX_CANDIDATES'))->getValue();
    for ($number = 0; $number <= $limit; $number++) {
        $copy = copyReadyLesson($lesson);
        // Recall reads the revision of the item, which these copies share.
        $copy->forceFill(['item_id' => $lesson->item_id])->save();
        DB::table('agent_lesson_endings')->insert(['lesson_id' => $copy->id, 'ending' => 'promoted_to_rule', 'reference_item_id' => $rule->id, 'is_sole_reviewer' => false, 'ended_at' => now()]);
    }
    endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
});

it('returns outcome reports per kind with screened reason and readable task links', function (): void {
    $lesson = endingLesson();
    $task = endingTask('outcome-visible');
    $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session,
        'occurrence_ref' => $task, 'was_delivered_first' => true,
        'reason' => 'The reply matched the current policy.',
    ]])->assertJsonPath('result.structuredContent.status', 'recorded');

    $helped = endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, 'include_outcomes' => true])
        ->json('result.structuredContent.lessons.0.outcome_reports.helped.0');
    expect($helped['reason'])->toBe('The reply matched the current policy.')
        ->and($helped['task_stable_key'])->not->toBeNull()
        ->and($helped['id'])->not->toBeEmpty();
});

it('orders lessons by deliveries in the stats view', function (): void {
    $fewer = endingLesson();
    $more = endingLesson();
    $day = now('UTC')->toDateString();
    app(BrainUsageTotalsService::class)->addItems([
        ['item_id' => $fewer->item_id, 'day' => $day, 'section_key' => '', 'organisation_id' => test()->organisation->id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'lesson_deliveries' => 1],
        ['item_id' => $more->item_id, 'day' => $day, 'section_key' => '', 'organisation_id' => test()->organisation->id, ...BrainUsageTotalsService::NO_ITEM_HITS, 'lesson_deliveries' => 9],
    ]);
    $ids = array_column(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14])->json('result.structuredContent.lessons'), 'lesson_id');
    expect(array_search($more->id, $ids, true))->toBeLessThan(array_search($fewer->id, $ids, true));
});

it('hides unreadable task records from outcome_reports', function (): void {
    $lesson = endingLesson();
    $hidden = endingTask('outcome-hidden');
    $session = endingMcp('instituta_context', RETURN_TASK)
        ->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
        ->json('result.structuredContent.session');
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session,
        'occurrence_ref' => $hidden, 'was_delivered_first' => true,
    ]])->assertJsonPath('result.structuredContent.status', 'recorded');
    $this->assertDatabaseHas('agent_lesson_outcomes', ['lesson_id' => $lesson->id, 'task_item_id' => $hidden]);
    $ownerRow = collect(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, 'include_outcomes' => true])
        ->json('result.structuredContent.lessons'))->firstWhere('lesson_id', $lesson->id);
    expect($ownerRow['outcome_reports']['helped'][0]['task_stable_key'])->not->toBeNull();
    Item::query()->findOrFail($hidden)->update(['visibility' => VisibilityEnum::Restricted]);
    $limited = endingKey($this->principal, ['maxVisibility' => VisibilityEnum::Internal]);
    $report = collect(endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, 'include_outcomes' => true], $limited)
        ->json('result.structuredContent.lessons'))->firstWhere('lesson_id', $lesson->id)['outcome_reports']['helped'][0];
    expect($report['task_stable_key'])->toBeNull()->and($report['task_title'])->toBeNull();
});

it('refuses an inline credential in a lesson outcome reason', function (): void {
    $lesson = endingLesson();
    $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session, 'was_delivered_first' => true,
        'reason' => 'Found password=secret in the log.',
    ]])->assertSee('[invalid_change]', false);
});

it('refuses a lesson outcome reason that is not a string or is too long', function (mixed $reason): void {
    $lesson = endingLesson();
    $session = endingMcp('instituta_context', RETURN_TASK)->json('result.structuredContent.session');
    endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
        'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session, 'was_delivered_first' => true,
        'reason' => $reason,
    ]])->assertSee('[validation_failed]', false);
})->with([
    'non-string' => [123],
    'too long' => [str_repeat('a', 201)],
]);

it('returns at most ten recent outcome reports per kind', function (): void {
    $lesson = endingLesson();
    foreach (range(1, 11) as $position) {
        $task = endingTask("limit-{$position}");
        $session = endingMcp('instituta_context', RETURN_TASK)
            ->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id)
            ->json('result.structuredContent.session');
        endingMcp('instituta_feedback', ['kind' => 'lesson_outcome', 'lesson' => [
            'lesson_id' => $lesson->id, 'outcome' => 'helped', 'session' => $session,
            'occurrence_ref' => $task, 'was_delivered_first' => true,
            'reason' => "Report {$position}",
        ]])->assertJsonPath('result.structuredContent.status', 'recorded');
        DB::table('agent_lesson_outcomes')->where('lesson_id', $lesson->id)->where('task_item_id', $task)
            ->update([
                'recorded_on' => now('UTC')->subDays(11 - $position)->toDateString(),
                'delivery' => AgentLessonDeliveryStateEnum::Before->value,
            ]);
    }

    $helped = endingMcp('instituta_stats', ['view' => 'lessons', 'period_days' => 14, 'include_outcomes' => true])
        ->json('result.structuredContent.lessons.0.outcome_reports.helped');
    expect($helped)->toHaveCount(10)
        ->and(collect($helped)->pluck('reason'))->not->toContain('Report 1');
});

it('keeps the native step for a readable lesson when the key has no Git source and an area limit', function (): void {
    [$lesson] = readyLesson();
    // Every area the lesson and its cases use: the lesson stays readable, but the area limit excludes the lesson folder.
    $areas = Item::query()->where('organisation_id', $this->organisation->id)->distinct()->pluck('area')->filter()->values()->all();
    $key = readyKey($this->principal, ['scopeType' => ScopeTypeEnum::Organisation, 'scopeId' => $this->organisation->id, 'areas' => $areas]);

    $brief = endingReviews(['rule_brief_for' => $lesson->proposal_id], $key)['rule_brief'];

    expect($brief['targets'])->toHaveCount(1)->and($brief['targets'][0]['kind'])->toBe('native');
});

it('reports a matched lesson as unavailable when the session cannot be stored, and delivers it on a fresh call', function (): void {
    $lesson = endingLesson();
    Exceptions::fake();
    $isSessionFailing = true;
    $connection = DB::connection();
    $prefix = 'insert into '.$connection->getQueryGrammar()->wrapTable('agent_sessions').' ';
    $connection->beforeExecuting(static function (string $query, array $bindings) use ($prefix, &$isSessionFailing): void {
        if ($isSessionFailing && str_starts_with($query, $prefix)) {
            throw new QueryException('mysql', $query, $bindings, new PDOException('Session write failed.'));
        }
    });
    $schemas = McpOutputSchemaAssertions::fromDiscovery(test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], [
        'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$this->plain,
    ]));

    $unstored = endingMcp('instituta_context', RETURN_TASK);
    $schemas->assertOutput('instituta_context', $unstored);
    expect($unstored->json('result.structuredContent'))->not->toHaveKey('session')
        ->and($unstored->json('result.structuredContent.lessons'))->toBe([])
        ->and($unstored->json('result.structuredContent.lessons_reason'))->toBe('unavailable');
    $this->assertDatabaseEmpty('agent_lesson_deliveries');

    // Clients learn the fallback from the server instructions and the advertised lessons_reason.
    $initialize = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-11-25', 'capabilities' => new stdClass, 'clientInfo' => ['name' => 'test', 'version' => '1'],
    ]], ['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$this->plain]);
    expect($initialize->json('result.instructions'))->toContain('When an answer has no session, call again with q and no session.');
    $tools = collect(test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], [
        'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.$this->plain,
    ])->json('result.tools'))->keyBy('name');
    expect($tools['instituta_context']['outputSchema']['properties']['lessons_reason']['description'])
        ->toContain('or call again with q when the answer has no session');

    $isSessionFailing = false;
    $fresh = endingMcp('instituta_context', RETURN_TASK)->assertJsonPath('result.structuredContent.lessons.0.lesson_id', $lesson->id);
    $schemas->assertOutput('instituta_context', $fresh);
    $this->assertDatabaseCount('agent_lesson_deliveries', 1);
});
