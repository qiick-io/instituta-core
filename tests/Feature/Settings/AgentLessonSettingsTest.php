<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\AgentLessonSignalEnum;
use App\Models\Activity;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\AgentLessonSettingsService;
use Inertia\Testing\AssertableInertia as Assert;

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
        'is_capture_enabled' => true, 'is_recall_enabled' => false, 'daily_draft_limit' => 3,
        'signals' => ['user_correction' => true, 'reopened_ticket' => false, 'failed_test' => false, 'review_comment' => false],
        ...$overrides,
    ];
}

it('shows the defaults, saves the switches and audits only what changed', function (): void {
    $this->actingAs($this->owner)->get(route('agent-lessons.edit', $this->product))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('settings/agent-lessons')
        ->where('product', ['id' => $this->product->id, 'name' => $this->product->name])
        ->where('settings.is_capture_enabled', false)->where('settings.signals.user_correction', false)
        ->where('settings.daily_draft_limit', 3)->where('maximumDailyDrafts', 20));

    $url = route('agent-lessons.update', $this->product);
    $this->put($url, lessonSwitches())->assertSessionHasNoErrors()->assertRedirect(route('agent-lessons.edit', $this->product));

    $saved = app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id);
    expect($saved->isCaptureEnabled)->toBeTrue()->and($saved->isRecallEnabled)->toBeFalse()
        ->and($saved->enabledSignals())->toBe(['user_correction'])
        ->and(app(AgentLessonService::class)->isEnabled($this->organisation->id, $this->product->id, AgentLessonService::CAPTURE_ENABLED))->toBeTrue();

    $entry = Activity::query()->where('event', 'lesson.settings_updated')->sole();
    expect($entry->causer?->is($this->owner))->toBeTrue()->and($entry->subject?->is($this->product))->toBeTrue()
        ->and($entry->properties?->get('changes'))->toBe([
            AgentLessonService::CAPTURE_ENABLED => ['old' => false, 'new' => true],
            AgentLessonSignalEnum::UserCorrection->settingKey() => ['old' => false, 'new' => true],
        ]);

    // Saving the same values again leaves no entry.
    $this->put($url, lessonSwitches())->assertSessionHasNoErrors();
    expect(Activity::query()->where('event', 'lesson.settings_updated')->count())->toBe(1);
});

it('keeps the page to an owner of the product', function (Closure $person): void {
    $this->actingAs($person())->get(route('agent-lessons.edit', $this->product))->assertForbidden();
    $this->put(route('agent-lessons.update', $this->product), lessonSwitches())->assertForbidden();

    $this->assertDatabaseMissing('settings', ['group' => AgentLessonService::GROUP]);
})->with([
    'member' => [fn (): User => tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, test()->organisation, RoleEnum::Member))],
    'owner of another organisation' => [fn (): User => tap(User::factory()->create(), fn (User $user) => app(GrantOrganisationAccessAction::class)->execute($user, Organisation::factory()->create(), RoleEnum::Owner))],
]);

it('refuses incomplete, unknown and out-of-range values', function (array $overrides, string $field): void {
    $this->actingAs($this->owner)->put(route('agent-lessons.update', $this->product), lessonSwitches($overrides))->assertSessionHasErrors($field);
    $this->assertDatabaseMissing('settings', ['group' => AgentLessonService::GROUP]);
})->with([
    'limit too high' => [['daily_draft_limit' => 21], 'daily_draft_limit'],
    'limit empty' => [['daily_draft_limit' => ''], 'daily_draft_limit'],
    'missing signal' => [['signals' => ['user_correction' => true]], 'signals.failed_test'],
    'unknown signal' => [['signals' => [...array_fill_keys(array_column(AgentLessonSignalEnum::cases(), 'value'), false), 'other' => true]], 'signals'],
]);

it('audits a change made with the console commands', function (): void {
    $this->artisan('instituta:lesson-recall', ['product' => $this->product->id, 'state' => 'on'])->assertSuccessful();
    $this->artisan('instituta:lesson-drafts', ['product' => $this->product->id, 'signal' => 'failed_test', 'state' => 'on', '--daily-limit' => '6'])->assertSuccessful();

    expect(Activity::query()->where('event', 'lesson.settings_updated')->orderBy('id')->get()->map(fn (Activity $entry): array => array_keys($entry->properties?->get('changes')))->all())->toBe([
        [AgentLessonService::RECALL_ENABLED],
        [AgentLessonSignalEnum::FailedTest->settingKey(), AgentLessonService::DAILY_DRAFT_LIMIT],
    ]);
});
