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
