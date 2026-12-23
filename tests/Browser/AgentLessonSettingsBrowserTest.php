<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\User;
use App\Services\AgentLessonSettingsService;
use App\Services\SessionPerimeterService;

it('saves the lesson switches from the settings page with the keyboard', function (string $scheme): void {
    $organisation = Organisation::factory()->create();
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    $owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner)->withSession([
        SessionPerimeterService::SESSION_SCOPE_TYPE => 'product',
        SessionPerimeterService::SESSION_SCOPE_ID => $product->id,
    ]);

    $pending = visit(route('agent-lessons.edit', $product, absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertVisible('nav a[aria-current="page"]:has-text("Agent lessons")')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] li:first-child a[href="'.route('profile.edit', absolute: false).'"]', 'Settings')
        ->assertSeeIn('nav[aria-label="Breadcrumb"] li:last-child [aria-current="page"]', 'Agent lessons')
        ->keys('#is_capture_enabled', 'Space')
        ->keys('#signal_user_correction', 'Space')
        ->fill('#daily_draft_limit', '21')
        ->click('[data-test="agent-lesson-settings-save"]')
        ->waitForText('must be between 1 and 20')
        ->fill('#daily_draft_limit', '5')
        ->click('[data-test="agent-lesson-settings-save"]')
        ->waitForText('Saved')
        ->assertNoAccessibilityIssues()
        ->assertNoJavaScriptErrors()
        ->screenshot(filename: 'agent-lessons-'.$scheme);

    $saved = app(AgentLessonSettingsService::class)->forProduct($organisation->id, $product->id);
    expect($saved->isCaptureEnabled)->toBeTrue()->and($saved->enabledSignals())->toBe(['user_correction'])->and($saved->dailyDraftLimit)->toBe(5);
})->with(['light', 'dark']);
