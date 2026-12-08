<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;

/**
 * Shared create form shape after app-ui#429: section titles, Set all to, and Maximum
 * available never exceeds the levels the current issuer may grant.
 */
it('shows shared create sections and caps Maximum available when Write is disabled', function () {
    $account = User::factory()->create();
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-form"]')
        ->assertSee('Key details')
        ->assertSee('Permissions')
        ->assertSee('Set all to')
        ->assertSee('Expiry')
        ->assertSee('Restrictions')
        ->assertVisible('[data-test="api-key-set-all"]');

    // Guest cannot be granted Write; Maximum available must stay at Read.
    $page->page()->locator('#api_key_role')->click();
    $page->page()->getByRole('option', ['name' => 'Guest', 'exact' => true])->click();

    $page->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Maximum available")')
        ->assertSeeIn('button[id$="-brain"]', 'Read')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Write")')
        ->assertSeeIn('button[id$="-brain"]', 'Read');
});

it('starts the create drawer on Name and opens field help by tap at 390px', function () {
    $account = User::factory()->create();
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    visit(route('api-keys.index', absolute: false))
        ->resize(390, 844)
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-form"]')
        ->assertScript('() => document.activeElement?.id === "api-key-create-form-name"', true)
        ->assertDontSee('Say what uses the key')
        ->click('[data-test="api-key-create-dialog"] button[aria-label="About the key name"]')
        ->assertSee('Say what uses the key')
        ->assertScript('() => { const box = document.querySelector(\'[data-slot="popover-content"]\').getBoundingClientRect(); return box.left >= 0 && box.right <= window.innerWidth; }', true)
        ->keys('[data-slot="popover-content"]', 'Escape')
        ->assertDontSee('Say what uses the key')
        ->assertNoJavaScriptErrors();
});
