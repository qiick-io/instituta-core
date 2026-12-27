<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonSettingsService;

beforeEach(function (): void {
    $this->organisation = Organisation::factory()->create(['name' => 'Harbor Group']);
    $this->client = Company::factory()->for($this->organisation)->client()->create(['name' => 'Harbor Coffee']);
    $this->product = Product::factory()->for($this->client)->create(['name' => 'Online shop']);
    $this->owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    $this->actingAs($this->owner);
});

it('chooses the product in the settings page without a product in the header', function (string $scheme): void {
    $pending = visit(route('profile.edit', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('nav a:has-text("Agent lessons")')
        ->waitForText('Agent lesson defaults for all products of Harbor Group')
        ->assertVisible('nav a[aria-current="page"]:has-text("Agent lessons")')
        ->assertAttribute('#is_capture_enabled', 'aria-checked', 'true')
        ->fill('#draft_rate_per_hour', '121')
        ->click('[data-test="agent-lesson-settings-save"]')
        ->waitForText('must be between 1 and 120')
        ->fill('#draft_rate_per_hour', '45')
        ->fill('#draft_burst', '9')
        ->click('[data-test="agent-lesson-settings-save"]')
        ->waitForText('Saved')
        ->click('#agent_lesson_scope')
        ->click('[role="option"]:has-text("Harbor Coffee / Online shop")')
        ->waitForText('Agent lessons in Online shop')
        ->assertVisible('nav a[aria-current="page"]:has-text("Agent lessons")')
        ->assertAttribute('#is_inheriting', 'aria-checked', 'true')
        ->assertDisabled('#is_capture_enabled')
        ->assertNoAccessibilityIssues()
        ->keys('#is_inheriting', 'Space')
        ->keys('#is_recall_enabled', 'Space')
        ->assertMissing('#draft_rate_per_hour')
        ->assertMissing('#draft_burst')
        ->click('[data-test="agent-lesson-settings-save"]')
        ->waitForText('Saved')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'agent-lessons-'.$scheme);

    $saved = app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id);
    expect($saved->isCaptureEnabled)->toBeTrue()->and($saved->isRecallEnabled)->toBeFalse();
    expect(app(AgentLessonSettingsService::class)->sharedDraftLimits($this->organisation->id))->toBe([45, 9, 5]);

    // The client's defaults, then for the product as well, after a confirmation.
    $page->click('#agent_lesson_scope')
        ->click('[role="option"]:has-text("Harbor Coffee: defaults for its products")')
        ->waitForText('1 product has its own settings')
        ->assertSee('Save and apply to all products of Harbor Coffee')
        ->assertSee('Save changes only these defaults.')
        ->click('[data-test="agent-lesson-apply"]')
        ->waitForText('removes the separate settings of 1 product')
        // The dialog fades in, and axe measures the contrast of what is painted.
        ->wait(0.5)
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'agent-lessons-apply-'.$scheme)
        ->click('[role="alertdialog"] button:has-text("Save and apply")')
        ->waitForText('Every product below follows these settings.')
        ->assertNoJavaScriptErrors();
    expect(app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id)->isRecallEnabled)->toBeTrue();
})->with(['light', 'dark']);

it('opens the lesson settings of a product in a drawer from the product list', function (string $scheme): void {
    $list = route('clients.products.index', $this->client, absolute: false);
    $pending = visit($list);
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->click('button[aria-label="Agent lessons"]')
        ->waitForText('Agent lessons in Online shop')
        ->assertPathIs($list)
        ->assertQueryStringHas('lessons', $this->product->id)
        ->keys('#is_inheriting', 'Space')
        ->keys('#is_capture_enabled', 'Space')
        ->assertNoAccessibilityIssues()
        ->screenshot(filename: 'agent-lessons-drawer-'.$scheme)
        ->click('[data-test="agent-lesson-settings-drawer"] button[type="submit"]')
        ->waitForText('Saved')
        ->assertPathIs($list)
        ->assertQueryStringMissing('lessons')
        ->assertMissing('[data-test="agent-lesson-settings-drawer"]')
        ->assertNoJavaScriptErrors();
    expect(app(AgentLessonSettingsService::class)->forProduct($this->organisation->id, $this->product->id)->isCaptureEnabled)->toBeFalse();

    // The address of the open drawer can be shared.
    visit($list.'?lessons='.$this->product->id)->waitForText('Agent lessons in Online shop')->assertAttribute('#is_inheriting', 'aria-checked', 'false');
})->with(['light', 'dark']);
