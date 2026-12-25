<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/** The rule is a read-only summary on Review → Proposals. Its form opens in the standard drawer (#835). */
it('edits the native publishing rule in the drawer', function (string $scheme): void {
    $organisation = Organisation::factory()->create(['native_publish_mode' => 'publishers']);
    $owner = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    app(ProvisionNativeSourceAction::class)->execute($organisation, $owner);
    $this->actingAs($owner);

    $pending = visit(route('review.proposals.index', absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->assertSee('Effective rule')
        ->assertSee('Direct for publishers')
        ->assertMissing('details')
        ->assertDontSee('Save publishing rule')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'native-publishing-'.$scheme)
        ->press('Edit publishing rule')
        ->assertVisible('[data-slot="drawer-content"]')
        ->click('#publishing_mode')
        ->click('[role="option"]:has-text("Always review")')
        ->assertSee('Require another person to review')
        ->click('#publishing_four_eyes');

    // Escape with a draft asks first, and the draft survives. The closing dialog returns the focus after its
    // animation, which would close a picker that is already open.
    $page->keys('#publishing_four_eyes', 'Escape')
        ->press('Keep editing')
        ->assertNotPresent('[role="alertdialog"]')
        ->assertAttribute('#publishing_four_eyes', 'aria-checked', 'true')
        ->click('[role="combobox"][aria-label="Areas that always require review"]')
        ->click('[role="option"]:has-text("Decisions")')
        ->keys('[data-slot="command-input"]', 'Escape')
        ->assertNotPresent('[data-slot="popover-content"]')
        ->assertVisible('[data-slot="drawer-content"]')
        ->assertNoAccessibilityIssues()
        ->assertScript("document.querySelector('[data-slot=drawer-content]').scrollLeft === 0")
        ->screenshot(false, 'native-publishing-drawer-'.$scheme)
        ->press('Save publishing rule')
        ->assertSee('Publishing rule saved.')
        ->assertNotPresent('[data-slot="drawer-content"]')
        ->assertSee('Second reviewer')
        ->assertSee('Decisions')
        ->assertNoJavaScriptErrors();

    expect($organisation->refresh()->getAttribute('native_publish_mode'))->toBe('always_review')
        ->and((bool) $organisation->getAttribute('native_four_eyes'))->toBeTrue()
        ->and(DB::table('native_review_areas')->pluck('area')->all())->toBe(['decisions']);

    // Cancel without a draft closes at once and gives the focus back.
    $page->press('Edit publishing rule')
        ->assertVisible('[data-slot="drawer-content"]')
        ->press('Cancel')
        ->assertNotPresent('[data-slot="drawer-content"]')
        ->assertScript("document.activeElement?.textContent.includes('Edit publishing rule')");

    // Dropping the second reviewer asks for the identity over the open drawer.
    $page->press('Edit publishing rule')
        ->click('#publishing_four_eyes')
        ->press('Save publishing rule');
    confirmBrowserIdentity($page);
    $page->assertNotPresent('[data-slot="drawer-content"]')
        ->assertSee('Not required')
        ->assertNoJavaScriptErrors();
    expect((bool) $organisation->refresh()->getAttribute('native_four_eyes'))->toBeFalse();
})->with(['light', 'dark']);
