<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;

/** The lesson switches of a product are an audited settings page (#785). */
beforeEach(function (): void {
    $this->withoutVite();
    $this->organisation = Organisation::factory()->create();
    $this->product = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
});

/** @param array<string, mixed> $overrides @return array<string, mixed> */
function lessonSwitches(array $overrides = []): array
{
    return [
        'is_inheriting' => false, 'is_capture_enabled' => true, 'is_recall_enabled' => false,
        'signals' => ['user_correction' => true, 'reopened_ticket' => false, 'failed_test' => false, 'review_comment' => false],
        ...$overrides,
    ];
}

it('shows the defaults, saves the switches and audits only what changed', function (): void {
    $this->actingAs($this->owner)->get(route('agent-lessons.edit', $this->product))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/agent-lessons')
        ->where('lessons.scope', ['type' => 'product', 'id' => $this->product->id, 'name' => $this->product->name])
        ->where('lessons.isInheriting', true)
        ->where('lessons.settings', ['is_capture_enabled' => true, 'is_recall_enabled' => true,
            'signals' => ['user_correction' => true, 'reopened_ticket' => true, 'failed_test' => true, 'review_comment' => true]])
        ->missing('lessons.maximumDailyDrafts'));

    $url = route('agent-lessons.update', $this->product);
    $this->put($url, lessonSwitches())->assertSessionHasNoErrors()->assertRedirect(route('agent-lessons.edit', $this->product));

    $saved = app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id);
    expect($saved->isCaptureEnabled)->toBeTrue()->and($saved->isRecallEnabled)->toBeFalse()
        ->and($saved->enabledSignals())->toBe(['user_correction'])
        ->and(app(AgentLessonService::class)->isEnabled($this->organisation->id, $this->product->id, AgentLessonService::CAPTURE_ENABLED))->toBeTrue();

    $entry = Activity::query()->where('event', 'lesson.settings_updated')->sole();
    expect($entry->causer?->is($this->owner))->toBeTrue()->and($entry->subject?->is($this->product))->toBeTrue()
        // Null: the product followed the defaults until now.
        ->and($entry->properties?->get('changes'))->toHaveCount(6)
        ->toMatchArray([
            AgentLessonService::CAPTURE_ENABLED => ['old' => null, 'new' => true],
            AgentLessonSignalEnum::FailedTest->settingKey() => ['old' => null, 'new' => false],
        ]);

    // Saving the same values again leaves no entry.
    $this->put($url, lessonSwitches())->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'lesson.settings_updated')->count())->toBe(1);
});

it('keeps the page to an owner of the product and hides the scopes of other organisations', function (Closure $person, int $status): void {
    $this->actingAs($person())->get(route('agent-lessons.edit', $this->product))->assertStatus($status);
    $this->put(route('agent-lessons.update', $this->product), lessonSwitches())->assertStatus($status);
    // An unknown scope answers like one of another organisation.
    $this->get(route('agent-lessons.edit', Str::uuid7()->toString()))->assertNotFound();

    $this->assertDatabaseMissing('settings', ['group' => AgentLessonService::GROUP]);
})->with([
    'member' => [fn (): User => tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, test()->organisation, RoleEnum::Member)), 403],
    'owner of another organisation' => [fn (): User => tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, Organisation::factory()->create(), RoleEnum::Owner)), 404],
]);

it('refuses incomplete, unknown and out-of-range values', function (array $overrides, string $field): void {
    $this->actingAs($this->owner)->put(route('agent-lessons.update', $this->product), lessonSwitches($overrides))->assertSessionHasErrors($field);
    $this->assertDatabaseMissing('settings', ['group' => AgentLessonService::GROUP]);
})->with([
    'missing signal' => [['signals' => ['user_correction' => true]], 'signals.failed_test'],
    'unknown signal' => [['signals' => [...array_fill_keys(array_column(AgentLessonSignalEnum::cases(), 'value'), false), 'other' => true]], 'signals'],
]);

it('sets the draft limits that all products share for the organisation only', function (): void {
    $url = route('agent-lessons.update', $this->organisation);
    $limits = fn (): array => app(AgentLessonSettingsService::class)->sharedDraftLimits($this->organisation->id);
    $this->actingAs($this->owner)->get(route('agent-lessons.edit', $this->organisation))->assertInertia(fn (Assert $page) => $page->where('lessons.sharedLimits', [
        'draft_rate_per_hour' => ['value' => 30, 'maximum' => 120], 'draft_burst' => ['value' => 10, 'maximum' => 30],
        'open_draft_limit' => ['value' => 5, 'maximum' => 50],
    ]));
    $this->put($url, lessonSwitches(['draft_rate_per_hour' => 120, 'draft_burst' => 30, 'open_draft_limit' => 17, 'should_apply_below' => true]))->assertSessionHasNoErrors();
    expect($limits())->toBe([120, 30, 17]);
    // A form that does not send them leaves them as they are.
    $this->put($url, lessonSwitches())->assertSessionHasNoErrors();
    expect($limits())->toBe([120, 30, 17]);

    foreach ([['draft_rate_per_hour' => 121], ['draft_rate_per_hour' => ''], ['draft_burst' => 31], ['draft_burst' => 0], ['open_draft_limit' => 0], ['open_draft_limit' => 51]] as $invalid) {
        $this->put($url, lessonSwitches($invalid))->assertSessionHasErrors(array_key_first($invalid));
    }
    foreach ([$this->product->id, $this->product->company_id] as $below) {
        $this->put(route('agent-lessons.update', $below), lessonSwitches(['draft_rate_per_hour' => 5]))->assertSessionHasErrors('draft_rate_per_hour');
        $this->put(route('agent-lessons.update', $below), lessonSwitches(['open_draft_limit' => 5]))->assertSessionHasErrors('open_draft_limit');
        $this->get(route('agent-lessons.edit', $below))->assertInertia(fn (Assert $page) => $page->where('lessons.sharedLimits', null));
    }
    expect($limits())->toBe([120, 30, 17]);
});

it('audits a change made with the console commands', function (): void {
    $this->artisan('instituta:lesson-recall', ['product' => $this->product->id, 'state' => 'on'])->assertSuccessful();
    $this->artisan('instituta:lesson-drafts', ['product' => $this->product->id, 'signal' => 'failed_test', 'state' => 'on'])->assertSuccessful();

    expect(Activity::query()->where('event', 'lesson.settings_updated')->orderBy('id')->get()->map(fn (Activity $entry): array => array_keys($entry->properties?->get('changes')))->all())->toBe([
        [AgentLessonService::RECALL_ENABLED],
        [AgentLessonSignalEnum::FailedTest->settingKey()],
    ]);
});

/** @return array{0: bool, 1: bool} Whether capture is on for the product and for a sibling of the same client. */
function lessonCapture(Product ...$products): array
{
    return array_map(static fn (Product $product): bool => app(AgentLessonService::class)
        ->isEnabled(test()->organisation->id, $product->id, AgentLessonService::CAPTURE_ENABLED), array_values($products));
}

it('takes each switch from the product, then its client, then the organisation, and is on by default', function (): void {
    $client = $this->product->company;
    $sibling = Product::factory()->for($client)->create();
    $elsewhere = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $save = fn (string $scopeId, array $switches) => $this->actingAs($this->owner)->put(route('agent-lessons.update', $scopeId), lessonSwitches($switches))->assertSessionHasNoErrors();
    $all = fn (): array => lessonCapture($this->product, $sibling, $elsewhere);
    expect($all())->toBe([true, true, true]);

    $save($this->organisation->id, ['is_capture_enabled' => false]);
    expect($all())->toBe([false, false, false]);
    $save($client->id, ['is_capture_enabled' => true]);
    expect($all())->toBe([true, true, false]);
    $save($this->product->id, ['is_capture_enabled' => false]);
    expect($all())->toBe([false, true, false]);

    // Following the client again clears the product's own values.
    $save($this->product->id, ['is_inheriting' => true, 'is_capture_enabled' => false]);
    expect($all())->toBe([true, true, false])
        ->and(app(AgentLessonSettingsService::class)->form($this->product)['isInheriting'])->toBeTrue()
        // A product that is not in the organisation is never on.
        ->and(app(AgentLessonService::class)->isEnabled(Organisation::factory()->create()->id, $this->product->id, AgentLessonService::CAPTURE_ENABLED))->toBeFalse();
});

it('applies the defaults to every product below, keeps other clients and audits each product', function (): void {
    $elsewhere = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $this->actingAs($this->owner);
    foreach ([$this->product, $elsewhere] as $product) {
        $this->put(route('agent-lessons.update', $product), lessonSwitches(['is_capture_enabled' => false]))->assertSessionHasNoErrors();
    }
    $client = route('agent-lessons.update', $this->product->company_id);
    $this->get(route('agent-lessons.edit', $this->organisation))->assertInertia(fn (Assert $page) => $page->where('lessons.overrideCount', 2)->where('lessons.defaults', null));

    $this->put($client, lessonSwitches())->assertSessionHasNoErrors();
    expect(lessonCapture($this->product, $elsewhere))->toBe([false, false]);
    $this->put($client, lessonSwitches(['should_apply_below' => true]))->assertSessionHasNoErrors();
    expect(lessonCapture($this->product, $elsewhere))->toBe([true, false]);
    $entry = Activity::query()->where('event', 'lesson.settings_updated')->latest('id')->firstOrFail();
    expect($entry->subject?->is($this->product))->toBeTrue()
        ->and($entry->properties?->get('changes')[AgentLessonService::CAPTURE_ENABLED])->toBe(['old' => false, 'new' => null]);

    // For the organisation this includes the defaults of its clients.
    $this->put(route('agent-lessons.update', $this->organisation), lessonSwitches(['is_recall_enabled' => true, 'should_apply_below' => true]))->assertSessionHasNoErrors();
    expect(lessonCapture($this->product, $elsewhere))->toBe([true, true])
        ->and(app(AgentLessonSettingsService::class)->form($this->organisation)['overrideCount'])->toBe(0)
        ->and(app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id)->isRecallEnabled)->toBeTrue();
});

it('opens on the header selection and offers only what the person may manage', function (): void {
    $sibling = Product::factory()->for($this->product->company)->create();
    $page = fn (): TestResponse => $this->get(route('agent-lessons.edit'));

    $this->actingAs($this->owner);
    $page()->assertOk()->assertInertia(fn (Assert $inertia) => $inertia->where('lessons.scope.type', 'organisation')->has('options', 4)->where('auth.canManageAgentLessons', true));
    $this->post(route('scope.update'), ['scope_type' => 'product', 'scope_id' => $sibling->id])->assertSessionHasNoErrors();
    $page()->assertInertia(fn (Assert $inertia) => $inertia->where('lessons.scope.id', $sibling->id));

    // The owner of one product manages that product and not the defaults that reach others.
    $productOwner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($productOwner, $this->organisation, RoleEnum::Member);
    DB::table('resource_grants')->where('principal_id', $principal->id)->delete();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Product, 'scope_id' => $this->product->id], isOwner: true);
    $this->actingAs($productOwner);
    $page()->assertOk()->assertInertia(fn (Assert $inertia) => $inertia->where('lessons.scope.id', $this->product->id)->has('options', 1));
    foreach ([$sibling->id, $this->product->company_id, $this->organisation->id] as $scopeId) {
        $this->get(route('agent-lessons.edit', $scopeId))->assertForbidden();
        $this->put(route('agent-lessons.update', $scopeId), lessonSwitches())->assertForbidden();
    }
    $this->get(route('agent-lessons.edit', (string) Str::uuid7()))->assertNotFound();

    $clientOwner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($clientOwner, $this->organisation, RoleEnum::Member);
    DB::table('resource_grants')->where('principal_id', $principal->id)->delete();
    createBrainGrant(['principal_id' => $principal->id, 'scope_type' => ScopeTypeEnum::Company, 'scope_id' => $this->product->company_id], isOwner: true);
    $this->actingAs($clientOwner);
    $page()->assertForbidden();
    $this->get(route('agent-lessons.edit', $this->product->company_id))->assertForbidden();
});

it('refuses to inherit above the organisation and to apply below a product', function (): void {
    $this->actingAs($this->owner)->put(route('agent-lessons.update', $this->organisation), lessonSwitches(['is_inheriting' => true]))->assertSessionHasErrors('is_inheriting');
    $this->put(route('agent-lessons.update', $this->product), lessonSwitches(['should_apply_below' => true]))->assertSessionHasErrors('should_apply_below');
});

it('loads the settings of a product for the drawer in the product list', function (): void {
    $foreign = Product::factory()->for(Company::factory()->for($this->organisation))->create();
    $list = fn (?string $lessons): TestResponse => $this->actingAs($this->owner)->get(route('clients.products.index', ['company' => $this->product->company_id, 'lessons' => $lessons]))->assertOk();

    $list($this->product->id)->assertInertia(fn (Assert $page) => $page->where('agentLessons.scope.id', $this->product->id));
    foreach ([null, $foreign->id, 'not-a-uuid'] as $other) {
        $list($other)->assertInertia(fn (Assert $page) => $page->where('agentLessons', null));
    }
});

it('keeps what a configured product had before lessons were on by default', function (): void {
    $untouched = Product::factory()->for($this->product->company)->create();
    app(SettingsContract::class)->set([AgentLessonService::RECALL_ENABLED => true], ScopeRef::of('product', $this->product->id, $this->organisation->id));
    $migration = require database_path('migrations/2026_12_24_100000_keep_explicit_agent_lesson_settings.php');
    $migration->up();
    $migration->up();

    $settings = app(AgentLessonSettingsService::class);
    $configured = $settings->forProduct($this->organisation->id, $this->product->id);
    expect($configured->isRecallEnabled)->toBeTrue()->and($configured->isCaptureEnabled)->toBeFalse()->and($configured->enabledSignals())->toBe([])
        ->and($settings->forProduct($this->organisation->id, $untouched->id)->isCaptureEnabled)->toBeTrue();
});

it('keeps the retired daily draft limits stored and declared so settings:verify passes and a rollback keeps them', function (): void {
    $row = static fn (string $scope, string $scopeId, string $key, string $value): array => [
        'scope' => $scope, 'scope_id' => $scopeId, 'organisation_id' => test()->organisation->id,
        'group' => AgentLessonService::GROUP, 'key' => $key, 'value' => $value, 'created_at' => now(), 'updated_at' => now(),
    ];
    DB::table('settings')->insert([
        $row('product', $this->product->id, 'agent_lesson_daily_draft_limit', '5'),
        $row('organisation', $this->organisation->id, 'agent_lesson_person_draft_limit', '7'),
        $row('organisation', $this->organisation->id, 'agent_lesson_organisation_draft_limit', '20'),
    ]);

    $this->artisan('settings:verify')->assertSuccessful();
    expect(DB::table('settings')->where('group', AgentLessonService::GROUP)->orderBy('key')->pluck('value', 'key')->all())
        ->toBe(['agent_lesson_daily_draft_limit' => '5', 'agent_lesson_organisation_draft_limit' => '20', 'agent_lesson_person_draft_limit' => '7'])
        ->and(app(AgentLessonSettingsService::class)->sharedDraftLimits($this->organisation->id))
        ->toBe([AgentLessonService::DEFAULT_DRAFT_RATE_PER_HOUR, AgentLessonService::DEFAULT_DRAFT_BURST, AgentLessonService::DEFAULT_OPEN_DRAFT_LIMIT]);
});
