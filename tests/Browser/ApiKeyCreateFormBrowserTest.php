<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\User;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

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

it('starts a new key on Brain Read with native grants off and grants them on Maximum available', function () {
    $account = User::factory()->create();
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-form"]')
        ->assertVisible('button[id$="-brain-publish"]')
        ->assertSeeIn('button[id$="-brain"]', 'Read')
        ->assertSeeIn('button[id$="-brain-publish"]', 'No access')
        ->assertSeeIn('button[id$="-brain-delete"]', 'No access');

    $page->click('button[id$="-brain"]')
        ->click('[role="option"]:has-text("Write")')
        ->assertSeeIn('button[id$="-brain"]', 'Write')
        ->assertSeeIn('button[id$="-brain-publish"]', 'No access')
        ->assertSeeIn('button[id$="-brain-delete"]', 'No access')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Maximum available")')
        ->assertSeeIn('button[id$="-brain"]', 'Write')
        ->assertSeeIn('button[id$="-brain-publish"]', 'Write')
        ->assertSeeIn('button[id$="-brain-delete"]', 'Write')
        ->click('button[id$="-brain"]')
        ->click('[role="option"]:has-text("Read")')
        ->assertSeeIn('button[id$="-brain"]', 'Read')
        ->assertSeeIn('button[id$="-brain-publish"]', 'No access')
        ->assertSeeIn('button[id$="-brain-delete"]', 'No access')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Maximum available")')
        ->assertSeeIn('button[id$="-brain"]', 'Write')
        ->assertSeeIn('button[id$="-brain-publish"]', 'Write')
        ->assertSeeIn('button[id$="-brain-delete"]', 'Write')
        ->assertNoJavaScriptErrors();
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

it('explains why creating an agent key is blocked and focuses the missing agent name', function () {
    $account = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $company = Company::factory()->for($organisation)->create(['name' => 'Header company']);
    $target = Company::factory()->for($organisation)->create(['name' => 'Key company']);
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account)->withSession([
        'instituta.scope_type' => 'company',
        'instituta.scope_id' => $company->id,
    ]);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->assertSeeIn('#api-key-creation-scope', $company->name)
        ->click('#api-key-creation-scope')
        ->click('[role="option"]:has-text("Key company")')
        ->assertSeeIn('#api-key-creation-scope', $target->name)
        ->assertVisible('button[id$="-brain-publish"]')
        ->fill('#api-key-create-form-name', 'Automation')
        ->click('[data-test="api-key-set-all"]')
        ->click('[role="option"]:has-text("Maximum available")')
        ->assertSeeIn('button[id$="-brain"]', 'Write')
        ->assertSeeIn('button[id$="-sources"]', 'Read')
        ->assertSeeIn('button[id$="-brain-review"]', 'Write')
        ->assertSeeIn('button[id$="-brain-publish"]', 'Write')
        ->assertSeeIn('button[id$="-brain-delete"]', 'Write')
        ->assertSeeIn('[id$="-brain-publish-description"]', 'Write lets this key publish eligible native changes')
        ->assertSeeIn('[id$="-brain-delete-description"]', 'Write lets this key request deletion of native documents')
        ->click('[data-test="api-key-create-submit"]');

    $page->assertSeeIn('#api-key-agent-name-error', 'Enter a name for the agent.')
        ->assertSeeIn('#api-key-create-form-validation-summary', 'Enter a name for the agent.')
        ->assertScript('() => document.activeElement?.id === "api_key_agent_name"', true);
    expect(ApiKey::query()->count())->toBe(0);

    $page->fill('#api_key_agent_name', 'Company agent')
        ->click('[data-test="api-key-create-submit"]');
    confirmBrowserIdentity($page)
        ->assertVisible('[data-test="api-key-secret-dialog"]')
        ->assertSeeIn('[data-test="scope-switcher-name"]', $company->name)
        ->assertNoJavaScriptErrors();

    $key = ApiKey::query()->sole();
    expect($key->scope_id)->toBe($target->id)
        ->and($key->scopes)->toEqualCanonicalizing(['brain:write', 'sources:read', 'brain-publish:write', 'brain-delete:write', 'brain-review:write']);
});

it('refuses to issue a key when Brain is set to No access', function () {
    $account = User::factory()->create();
    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($account, $organisation, RoleEnum::Owner);
    $this->actingAs($account);

    $page = visit(route('api-keys.index', absolute: false))
        ->click('[data-test="api-key-create-open"]')
        ->assertVisible('[data-test="api-key-form"]')
        ->fill('#api-key-create-form-name', 'Automation')
        ->fill('#api_key_agent_name', 'Company agent')
        ->click('button[id$="-brain"]')
        ->click('[role="option"]:has-text("No access")')
        ->assertSeeIn('button[id$="-brain"]', 'No access')
        ->click('[data-test="api-key-create-submit"]');

    $page->assertSeeIn('[data-test="api-key-permissions"]', 'Choose Read or Write access for the Brain.')
        ->assertSeeIn('#api-key-create-form-validation-summary', 'Choose Read or Write access for the Brain.')
        ->assertVisible('[data-test="api-key-form"]');
    expect(ApiKey::query()->count())->toBe(0);
});
