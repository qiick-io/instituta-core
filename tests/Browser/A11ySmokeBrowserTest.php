<?php

declare(strict_types=1);

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Enums\PermissionEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\Product;
use App\Models\Proposal;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Cache;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Passport\ClientRepository;
use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Support\Selector;
use Qiick\ApiKeys\Enums\CredentialKindEnum;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

/**
 * Axe smoke for key pages (#52), as in excubia-app: fails on critical or serious
 * violations (`assertNoAccessibilityIssues(1)`) in light and dark, plus one high-contrast
 * pass. Asserts that axe's `color-contrast` rule actually ran. Runs in the
 * `ui-quality / accessibility` CI job, not in `php artisan test`.
 */

/**
 * Visit with Playwright colour-scheme matching the a11y mode so `.dark` / tokens
 * apply on first paint.
 *
 * @param  'light'|'dark'|'high-contrast'  $mode
 */
function visitA11y(string $path, string $mode): AwaitableWebpage
{
    $page = $mode === 'dark' ? visit($path)->inDarkMode() : visit($path)->inLightMode();
    $isDark = $mode === 'dark' ? 'true' : 'false';
    $isHighContrast = $mode === 'high-contrast' ? 'true' : 'false';

    return $page->assertScript(
        "() => { const root = document.documentElement; root.classList.toggle('high-contrast', {$isHighContrast}); return root.classList.contains('dark') === {$isDark} && root.style.colorScheme === ({$isDark} ? 'dark' : 'light'); }",
        true,
    );
}

/**
 * Asserts that axe really evaluated `color-contrast` on the page (app-ui docs/theme-tokens.md).
 * Call after `assertNoAccessibilityIssues()`, which loads axe on the page.
 */
function assertAxeCheckedColorContrast(AwaitableWebpage $page): AwaitableWebpage
{
    expect($page->script(<<<'JS'
        async () => {
            const results = await window.axe.run({ runOnly: ['color-contrast'] });
            return {
                checked: results.passes.some((result) => result.nodes.length > 0),
                violations: results.violations.flatMap((result) => result.nodes.map((node) => [node.target, node.failureSummary])),
                errors: results.incomplete.filter((result) => result.error)
                    .map((result) => result.error.message ?? String(result.error)),
            };
        }
        JS))->toBe(['checked' => true, 'violations' => [], 'errors' => []]);

    return $page;
}

/** Uses Playwright's computed accessible name, with case-sensitive exact matching. */
function exactA11yRole(string $role, string $name, bool $isFocused = false): string
{
    $selector = Selector::getByRoleSelector($role, ['name' => $name, 'exact' => true]);

    return $isFocused ? $selector.' >> internal:and="css=:focus"' : $selector;
}

/**
 * Owner user with an organisation perimeter so brain pages render.
 *
 * @return array{user: User, principal: Principal}
 */
function seededA11yOwner(): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create(['name' => 'A11y Org']);
    $company = Company::factory()->create(['organisation_id' => $organisation->id]);
    Product::factory()->create(['company_id' => $company->id]);
    $principal = Principal::factory()->create([
        'organisation_id' => $organisation->id,
        'user_id' => $user->id,
        'type' => 'person',
        'name' => $user->name,
    ]);
    createBrainGrant([
        'principal_id' => $principal->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'role' => RoleEnum::Owner,
        'max_visibility' => VisibilityEnum::Restricted,
    ]);

    return ['user' => $user, 'principal' => $principal];
}

it('has no critical or serious axe issues on login in light, dark and high contrast', function (): void {
    foreach (['light', 'dark', 'high-contrast'] as $mode) {
        $page = visitA11y('/login', $mode)
            ->assertPresent('#main-content')
            ->assertVisible(exactA11yRole('button', 'Log in'))
            ->assertNoAccessibilityIssues(1);

        assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
    }
});

it('has no critical or serious axe issues on the main authenticated pages in light and dark', function (): void {
    $seed = seededA11yOwner();
    $this->actingAs($seed['user']);

    $paths = [
        route('dashboard', absolute: false),
        route('map', absolute: false),
        route('explorer.index', absolute: false),
        route('resolved', absolute: false),
        route('tables.index', absolute: false),
        route('repositories.index', absolute: false),
        route('api-keys.index', absolute: false),
        route('clients.index', absolute: false),
        route('activity.agent-calls', absolute: false),
        route('activity.index', absolute: false),
        route('profile.edit', absolute: false),
        route('appearance.edit', absolute: false),
        route('security.edit', absolute: false),
    ];

    foreach ($paths as $path) {
        foreach (['light', 'dark'] as $mode) {
            $page = visitA11y($path, $mode)
                ->assertPresent('#main-content')
                ->assertNoAccessibilityIssues(1);

            assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
        }
    }
});

it('has no critical or serious axe issues on the dashboard in high contrast', function (): void {
    $seed = seededA11yOwner();
    $this->actingAs($seed['user']);

    $page = visitA11y(route('dashboard', absolute: false), 'high-contrast')
        ->assertPresent('#main-content')
        ->assertNoAccessibilityIssues(1);

    assertAxeCheckedColorContrast($page)->assertNoJavaScriptErrors();
});

it('opens role forms from the Access settings list', function (string $mode, int $width): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en'])));
    $role = Role::query()->create(['name' => 'content-reviewer', 'guard_name' => 'web']);
    $role->givePermissionTo(PermissionEnum::CanShowUsers->value);

    $index = route('roles.index', absolute: false);
    $edit = route('roles.edit', $role, false);
    $create = route('roles.create', absolute: false);
    $permissions = route('permissions.index', absolute: false);
    $systemRow = 'tbody tr:has-text("super-admin")';
    $customRow = 'tbody tr:has-text("content-reviewer")';

    visitA11y($index, $mode)
        ->resize($width, 900)
        ->assertPresent('nav a[href="'.$index.'"][aria-current="page"]')
        ->assertPresent('nav a[href="'.$permissions.'"]')
        ->assertSeeIn($systemRow, 'System')
        ->assertMissing($systemRow.' button[aria-label="Delete"]')
        ->assertSeeIn($customRow.' td:nth-child(2)', '1')
        ->assertVisible($customRow.' button[aria-label="Delete"]')
        ->assertNoAccessibilityIssues(1)
        ->click($customRow.' a[href="'.$edit.'"][aria-label="Edit"]')
        ->assertPathIs($edit)
        ->back()
        ->click('a[href="'.$create.'"]')
        ->assertPathIs($create)
        ->assertNoJavaScriptErrors();
})->with([
    'light' => ['light', 1440],
    'dark' => ['dark', 1440],
    'phone' => ['light', 390],
]);

/**
 * Axe measures alpha-composited colors. Scan after overlays and tooltips finish
 * fading in, without suppressing any rules or changing the rendered theme.
 */
function assertA11yAfterTransitions(AwaitableWebpage $page): AwaitableWebpage
{
    $page->script(<<<'JS'
        async () => {
            await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            await Promise.allSettled(document.getAnimations()
                .filter((animation) => Number.isFinite(animation.effect?.getComputedTiming().endTime))
                .map((animation) => animation.finished));
        }
        JS);

    return $page->assertNoAccessibilityIssues(1);
}

it('opens connected apps by keyboard and restores focus after cancelling revocation', function (string $mode): void {
    $seed = seededA11yOwner();
    $this->actingAs($seed['user']);
    $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
        'Example MCP client', ['https://client.example.test/callback'], confidential: false,
    );
    ApiKey::factory()->create([
        'owner_principal_id' => $seed['principal']->id,
        'created_by' => $seed['user']->id,
        'oauth_client_id' => $client->getKey(),
        'credential_kind' => CredentialKindEnum::OauthGrant->value,
    ]);

    $revoke = exactA11yRole('button', 'Revoke access for Example MCP client');
    $dialog = exactA11yRole('alertdialog', 'Revoke access for Example MCP client?');
    $page = visitA11y(route('profile.edit', absolute: false), $mode)
        ->keys(exactA11yRole('link', 'Connected apps'), 'Enter')
        ->assertPathIs(route('mcp-oauth.connected-apps.index', absolute: false))
        ->assertTitle('Connected apps - Instituta')
        ->assertAttribute(':root', 'lang', 'en')
        ->assertVisible('#main-content:focus')
        ->assertVisible(exactA11yRole('heading', 'Connected apps').' >> internal:and="css=h1"')
        ->assertNoAccessibilityIssues(1)
        ->keys($revoke, 'Enter')
        ->assertVisible($dialog)
        ->assertVisible(exactA11yRole('button', 'Cancel', isFocused: true));
    assertA11yAfterTransitions($page)
        ->keys(exactA11yRole('button', 'Cancel'), 'Escape')
        ->assertMissing($dialog)
        ->assertVisible(exactA11yRole('button', 'Revoke access for Example MCP client', isFocused: true));

    $page->keys($revoke, 'Enter')
        ->keys(exactA11yRole('button', 'Cancel'), 'Tab')
        ->keys(exactA11yRole('button', 'Revoke access', isFocused: true), 'Enter');
    confirmBrowserIdentity($page)
        ->assertSee('Revoked · Revoked by you')
        ->assertMissing($revoke)
        ->assertVisible('#main-content:focus');
    assertA11yAfterTransitions($page);
})->with(['light', 'dark']);

it('labels the AI client setting and supports keyboard toggling', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));
    $switch = exactA11yRole('switch', 'Allow AI clients to connect with OAuth');

    visitA11y(route('instance.integrations.edit', absolute: false), $mode)
        ->assertAttribute($switch, 'aria-checked', 'true')
        ->keys($switch, 'Space')
        ->assertAttribute($switch, 'aria-checked', 'false')
        ->assertVisible(exactA11yRole('textbox', 'MCP URL'))
        ->assertVisible(exactA11yRole('button', 'Copy MCP URL'))
        ->assertSee('Claude.ai')
        ->assertSee('ChatGPT')
        ->assertSee('Claude Code')
        ->assertNoAccessibilityIssues(1)
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('makes overflowing dashboard and proposal content keyboard scrollable', function (string $mode): void {
    $seed = seededA11yOwner();
    $this->actingAs($seed['user']);
    $principal = $seed['principal'];
    $proposal = Proposal::factory()->create([
        'organisation_id' => $principal->organisation_id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $principal->organisation_id,
        'proposed_by_principal_id' => $principal->id,
        'body' => str_repeat("An accessible proposal paragraph.\n\n", 40),
    ]);
    $region = exactA11yRole('region', 'Scrollable content');

    foreach ([route('dashboard', absolute: false), route('review.proposals.show', $proposal, false)] as $path) {
        visitA11y($path, $mode)
            ->resize(1120, 360)
            ->assertVisible($region)
            ->assertAttribute($region, 'tabindex', '0')
            ->keys($region, 'PageDown')
            ->assertVisible(exactA11yRole('region', 'Scrollable content', isFocused: true))
            ->assertScript(<<<'JS'
                async () => {
                    const region = document.activeElement;
                    if (region.scrollTop === 0) {
                        await new Promise((resolve) => {
                            region.addEventListener('scroll', resolve, { once: true });
                            window.setTimeout(resolve, 500);
                        });
                    }
                    return region.scrollTop > 0;
                }
                JS)
            ->assertNoAccessibilityIssues(1);
    }
})->with(['light', 'dark']);

it('names both editable hex fields and preserves reading preferences and their keyboard focus order', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));
    $path = route('appearance.edit', absolute: false);
    $light = exactA11yRole('textbox', 'Primary (light)');
    $dark = exactA11yRole('textbox', 'Primary (dark)');
    $textSize = exactA11yRole('combobox', 'Text size');
    $readingFont = exactA11yRole('combobox', 'Text font');

    $page = visitA11y($path, $mode)
        ->assertVisible($light)
        ->assertVisible($dark)
        ->assertVisible('input[type="color"][aria-label="Pick primary colour (light)"]')
        ->assertVisible('input[type="color"][aria-label="Pick primary colour (dark)"]')
        ->assertNoAccessibilityIssues(1)
        ->type($light, '#5c7650')
        ->keys($light, ['End', 'Backspace', '3'])
        ->assertValue($light, '#5c7653')
        ->navigate(route('profile.edit', absolute: false))
        ->assertMissing($light)
        ->assertSee('Default size')
        ->assertSee('Default font')
        ->keys($textSize, 'Tab')
        ->assertVisible(exactA11yRole('combobox', 'Text font', isFocused: true))
        ->keys($readingFont, 'Shift+Tab')
        ->assertVisible(exactA11yRole('combobox', 'Text size', isFocused: true));

    // The pre-sync product stored the size and font under these same keys.
    $page->script(<<<'JS'
        () => {
            localStorage.setItem('qiick.text-size', 'largest');
            localStorage.setItem('qiick.reading-font', 'openDyslexic');
        }
        JS);
    $page->refresh()
        ->assertSee('Larger (125%)')
        ->assertSee('Verdana')
        ->assertScript('() => getComputedStyle(document.documentElement).fontSize === "20px"')
        ->assertScript('() => getComputedStyle(document.body).fontFamily.includes("Verdana") === true')
        ->assertNoAccessibilityIssues(1);

    $page->resize(320, 740)
        ->assertScript('() => document.documentElement.scrollWidth <= window.innerWidth')
        ->assertNoAccessibilityIssues(1)
        ->click($textSize)
        ->click(exactA11yRole('option', 'Default size'))
        ->click($readingFont)
        ->click(exactA11yRole('option', 'Default font'))
        ->refresh()
        ->assertSee('Default size')
        ->assertSee('Default font')
        ->assertScript('() => document.documentElement.hasAttribute("data-larger-text") === false')
        ->assertScript('() => document.documentElement.hasAttribute("data-verdana-font") === false');
})->with(['light', 'dark']);

it('returns from keyboard help, command palette, notifications and the disabled assistant composer', function (string $mode): void {
    setAiAssistantEnabled(false);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(seededA11yOwner()['user']));
    $page = visitA11y(route('explorer.index', absolute: false), $mode);

    $search = exactA11yRole('button', 'Search');
    $palette = exactA11yRole('dialog', 'Command palette');
    $help = exactA11yRole('dialog', 'Keyboard shortcuts');
    $bell = exactA11yRole('button', 'Notifications');
    $notifications = exactA11yRole('dialog', 'Notifications');
    $assistant = exactA11yRole('dialog', 'New chat');
    $close = exactA11yRole('button', 'Close');

    assertA11yAfterTransitions($page->keys($search, 'Shift+Slash')
        ->assertVisible($help)
        ->assertVisible(exactA11yRole('button', 'Close', isFocused: true)))
        ->keys($close, 'Escape')
        ->assertMissing($help)
        ->assertVisible(exactA11yRole('button', 'Search', isFocused: true));
    assertA11yAfterTransitions($page->keys($search, 'ControlOrMeta+k')
        ->assertVisible($palette)
        ->assertVisible(exactA11yRole('combobox', 'Search…', isFocused: true)))
        ->keys('[cmdk-input]', 'Escape')
        ->assertMissing($palette)
        ->assertVisible(exactA11yRole('button', 'Search', isFocused: true));
    // The rebuilt drawer focuses the first control in the sheet (filter / list),
    // not the trailing Close control; Escape still restores the bell.
    assertA11yAfterTransitions($page->keys($bell, 'Enter')
        ->assertVisible($notifications)
        ->assertScript(
            '() => document.activeElement !== null && document.activeElement.closest(\'[role="dialog"]\') !== null',
            true,
        ))
        ->keys(':focus', 'Escape')
        ->assertMissing($notifications)
        ->assertVisible(exactA11yRole('button', 'Notifications', isFocused: true));
    assertA11yAfterTransitions($page->keys($search, 'ControlOrMeta+j')
        ->assertVisible($assistant)
        ->assertVisible(exactA11yRole('button', 'Close', isFocused: true)))
        ->keys($close, 'Escape')
        ->assertMissing($assistant)
        ->assertVisible(exactA11yRole('button', 'Search', isFocused: true));
})->with(['light', 'dark']);

it('names the two-factor setup controls and returns keyboard focus when dismissed', function (string $mode): void {
    $this->actingAs(User::factory()->create());
    $continue = exactA11yRole('button', 'Continue', isFocused: true);
    $setupKey = exactA11yRole('textbox', 'Setup key');
    $setupTrigger = '#two-factor-setup-trigger';

    // Enable loads the QR/secret before opening the dialog; wait for the Setup
    // key (not only the dialog title) so the assertion tracks that response.
    $page = visitA11y(route('security.edit', absolute: false), $mode);
    confirmBrowserIdentity($page, isDialog: false)
        ->keys(exactA11yRole('button', 'Enable 2FA'), 'Enter');
    confirmBrowserTwoFactorSetup($page)
        ->assertVisible(exactA11yRole('dialog', 'Enable two-factor authentication'))
        ->assertVisible($setupKey)
        ->assertVisible(exactA11yRole('button', 'Copy'));
    assertA11yAfterTransitions($page)
        ->screenshot(false, 'two-factor-setup-'.$mode)
        ->keys($continue, 'Enter')
        ->assertVisible(exactA11yRole('textbox', 'Verification code', isFocused: true))
        ->assertDisabled(exactA11yRole('button', 'Confirm'))
        ->assertVisible(exactA11yRole('button', 'Back'));
    assertA11yAfterTransitions($page)
        ->screenshot(false, 'two-factor-code-'.$mode)
        ->keys(exactA11yRole('textbox', 'Verification code'), 'Escape')
        ->assertMissing(exactA11yRole('dialog', 'Verify authentication code'))
        ->assertVisible($setupTrigger.':focus');
})->with(['light', 'dark']);

it('holds one setup chain, recovers from a setup load error, and ignores late data after cancel', function (): void {
    $this->actingAs(User::factory()->create());

    $dialog = exactA11yRole('dialog', 'Enable two-factor authentication');
    $setupKey = exactA11yRole('textbox', 'Setup key');
    $enable = exactA11yRole('button', 'Enable 2FA');
    $setupTrigger = '#two-factor-setup-trigger';

    $page = visitA11y(route('security.edit', absolute: false), 'light');
    confirmBrowserIdentity($page, isDialog: false)->assertVisible($enable);

    // Hold secret-key until release. Count QR/secret requests while held so a
    // second Enable press cannot start another chain (counts must stay at 1).
    $page->script(<<<'JS'
        () => {
            const nativeFetch = window.fetch.bind(window);
            let qrAttempts = 0;
            let secretAttempts = 0;
            let releaseSecret = null;
            const qrResponse = () => Response.json({
                svg: '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            });
            const keyResponse = () => Response.json({ secretKey: 'fixture-setup-key' });
            window.__twoFactorTest = {
                nativeFetch,
                qrResponse,
                keyResponse,
                qrAttempts: () => qrAttempts,
                secretAttempts: () => secretAttempts,
                releaseSecret: () => releaseSecret?.(),
            };
            window.fetch = (input, init) => {
                const url = typeof input === 'string' ? input : input.url;
                const path = new URL(url, location.href).pathname;

                if (path === '/user/two-factor-qr-code') {
                    qrAttempts += 1;

                    return Promise.resolve(qrResponse());
                }

                if (path === '/user/two-factor-secret-key') {
                    secretAttempts += 1;

                    return new Promise((resolve) => {
                        releaseSecret = () => resolve(keyResponse());
                    });
                }

                return nativeFetch(input, init);
            };
        }
        JS);

    // Only the enrollment itself reaches the server here: the stubbed reads answer without a challenge.
    $page->keys($enable, 'Enter');
    confirmBrowserIdentity($page)
        ->assertScript('() => window.__twoFactorTest.qrAttempts() === 1')
        ->assertScript('() => window.__twoFactorTest.secretAttempts() === 1')
        ->assertMissing($dialog);

    // Trigger stays mounted (disabled while preparing); a second press must
    // not issue more setup GETs while the first chain is held.
    $page->assertDisabled($setupTrigger)
        ->assertVisible($setupTrigger.'[aria-busy="true"]')
        ->keys($setupTrigger, 'Enter')
        ->assertScript('() => window.__twoFactorTest.qrAttempts() === 1')
        ->assertScript('() => window.__twoFactorTest.secretAttempts() === 1')
        ->assertMissing($dialog);

    $page->script('() => window.__twoFactorTest.releaseSecret()');
    $page->assertVisible($dialog)
        ->assertVisible($setupKey);

    assertA11yAfterTransitions($page)
        ->keys($dialog, 'Escape')
        ->assertMissing($dialog)
        ->assertVisible($setupTrigger.':focus[aria-busy="false"]');

    // A failed request waits for the user to retry.
    $page->script(<<<'JS'
        () => {
            const { nativeFetch, qrResponse, keyResponse } = window.__twoFactorTest;
            let secretAttempts = 0;
            window.__twoFactorTest.secretAttempts = () => secretAttempts;
            window.fetch = (input, init) => {
                const url = typeof input === 'string' ? input : input.url;
                const path = new URL(url, location.href).pathname;

                if (path === '/user/two-factor-qr-code') {
                    return Promise.resolve(qrResponse());
                }

                if (path === '/user/two-factor-secret-key') {
                    secretAttempts += 1;

                    if (secretAttempts === 1) {
                        return Promise.resolve(new Response(
                            JSON.stringify({ message: 'incomplete' }),
                            { status: 503, headers: { 'Content-Type': 'application/json' } },
                        ));
                    }

                    return Promise.resolve(keyResponse());
                }

                return nativeFetch(input, init);
            };
        }
        JS);

    $page->keys($setupTrigger, 'Enter')
        ->assertSee('The setup key could not be loaded.')
        ->assertMissing($setupKey)
        ->assertScript('() => window.__twoFactorTest.secretAttempts() === 1')
        ->keys(exactA11yRole('button', 'Retry setup'), 'Enter')
        ->assertVisible($dialog)
        ->assertVisible($setupKey)
        ->assertScript('() => window.__twoFactorTest.secretAttempts() === 2');

    assertA11yAfterTransitions($page)
        ->keys($dialog, 'Escape')
        ->assertMissing($dialog);

    // Let both responses succeed after cancel, even with an aborted signal.
    $page->script(<<<'JS'
        () => {
            const { nativeFetch, qrResponse, keyResponse } = window.__twoFactorTest;
            const heldQr = Promise.withResolvers();
            const keyRead = Promise.withResolvers();

            window.fetch = (input, init) => {
                const url = typeof input === 'string' ? input : input.url;
                const path = new URL(url, location.href).pathname;

                if (path === '/user/two-factor-qr-code') {
                    window.__twoFactorTest.releaseLateSetup = async () => {
                        heldQr.resolve(qrResponse());
                        await keyRead.promise;
                        await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
                    };

                    return heldQr.promise;
                }

                if (path === '/user/two-factor-secret-key') {
                    const response = keyResponse();
                    const readJson = response.json.bind(response);
                    response.json = async () => {
                        const payload = await readJson();
                        keyRead.resolve();

                        return payload;
                    };

                    return Promise.resolve(response);
                }

                return nativeFetch(input, init);
            };
        }
        JS);

    $page->keys($setupTrigger, 'Enter')
        ->assertScript('() => typeof window.__twoFactorTest.releaseLateSetup === "function"')
        ->assertMissing($dialog);

    $page->keys(exactA11yRole('button', 'Cancel'), 'Enter')
        ->assertMissing($dialog)
        ->assertVisible($setupTrigger.':focus');

    $page->script('() => window.__twoFactorTest.releaseLateSetup()');
    $page->assertMissing($dialog)
        ->assertMissing($setupKey)
        ->assertEnabled($setupTrigger);
});

it('restarts cleared two-factor enrollment and asks to confirm identity for every enrollment', function (): void {
    // Fortify's back redirect must return to the page even when the browser omits Referer.
    config(['security.referrer_policy' => 'no-referrer']);
    $user = User::factory()->create();
    $this->actingAs($user);
    $dialog = exactA11yRole('dialog', 'Enable two-factor authentication');
    $setupKey = exactA11yRole('textbox', 'Setup key');
    $setupTrigger = '#two-factor-setup-trigger';

    $page = visitA11y(route('security.edit', absolute: false), 'light');
    confirmBrowserIdentity($page, isDialog: false)->keys($setupTrigger, 'Enter');
    confirmBrowserTwoFactorSetup($page)->assertVisible($setupKey);

    assertA11yAfterTransitions($page)
        ->keys($dialog, 'Escape')
        ->assertMissing($dialog);

    // This is the action Fortify runs when another Security visit clears setup.
    app(DisableTwoFactorAuthentication::class)($user->refresh());
    // Two enrollments in one minute exceed the package's per-account confirmation limit.
    Cache::flush();

    // Hold the restart POST so Retry can be checked while the form is processing.
    $page->script(<<<'JS'
        () => {
            const open = XMLHttpRequest.prototype.open;
            XMLHttpRequest.prototype.open = function (method, url, ...options) {
                open.call(this, method, url, ...options);
                if (method.toUpperCase() === 'POST' && new URL(url, location.href).pathname === '/user/two-factor-authentication') {
                    XMLHttpRequest.prototype.open = open;
                    const send = this.send.bind(this);
                    this.send = (body) => {
                        window.releaseTwoFactorRestart = () => send(body);
                    };
                }
            };
        }
        JS);

    $page->keys($setupTrigger, 'Enter')
        ->assertScript('() => typeof window.releaseTwoFactorRestart === "function"')
        ->assertDisabled(exactA11yRole('button', 'Retry setup'));
    $page->script('() => window.releaseTwoFactorRestart()');
    confirmBrowserTwoFactorSetup($page)->assertVisible($setupKey);

    assertA11yAfterTransitions($page)
        ->keys($dialog, 'Escape')
        ->assertMissing($dialog);

    // An earlier confirmation never carries over to the next enrollment.
    $page->keys($setupTrigger, 'Enter')
        ->waitForText('Confirm it’s you')
        ->assertPathIs(route('security.edit', absolute: false));
});

it('announces assistant status without announcing streaming fragments', function (string $mode): void {
    config(['ai.providers.openai-compatible.url' => 'http://127.0.0.1:9/v1']);
    setAiAssistantEnabled(true);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(seededA11yOwner()['user']));
    $page = visitA11y(route('ai.index', absolute: false), $mode);
    $composer = exactA11yRole('textbox', 'Ask the brain');
    $status = exactA11yRole('status', 'Response status');

    $page->assertVisible($status)->assertNoAccessibilityIssues(1);
    // Pest's in-process Laravel server buffers SSE. Send the actual wire format in controlled chunks.
    $page->script(<<<'JS'
        () => {
            const originalFetch = window.fetch;
            window.fetch = (input, init) => {
                if (input !== '/ai/chat') {
                    return originalFetch(input, init);
                }

                const stream = new ReadableStream({
                    start(controller) {
                        window.sendAssistantFrame = (data) => controller.enqueue(
                            new TextEncoder().encode('data: ' + data + '\n\n'),
                        );
                        window.finishAssistantStream = () => controller.close();
                    },
                });
                return Promise.resolve(new Response(stream, {
                    headers: { 'Content-Type': 'text/event-stream' },
                }));
            };
        }
        JS);

    $page->type($composer, 'Which colour is primary?')
        ->keys($composer, 'Enter')
        ->assertSeeIn($status, 'Thinking…')
        ->assertDisabled($composer);

    $page->script(<<<'JS'
        () => window.sendAssistantFrame(JSON.stringify({ type: 'text_delta', delta: 'Salvia' }))
        JS);
    $page->assertSee('Salvia')
        ->assertSeeIn($status, 'Thinking…')
        ->assertScript(<<<'JS'
            () => Array.from(document.querySelectorAll('[aria-live]:not([aria-live="off"]), [role="status"], [role="alert"]'))
                .every((region) => !region.textContent.includes('Salvia')) === true
            JS)
        ->assertNoAccessibilityIssues(1);

    $page->script(<<<'JS'
        () => {
            window.sendAssistantFrame('[DONE]');
            window.finishAssistantStream();
        }
        JS);
    $page->assertSeeIn($status, 'Answer ready.')
        ->assertEnabled($composer)
        ->type($composer, 'Could you repeat that?')
        ->keys($composer, 'Enter')
        ->assertSeeIn($status, 'Thinking…');

    $page->script(<<<'JS'
        () => {
            window.sendAssistantFrame(JSON.stringify({ type: 'error', message: 'Test failure.' }));
            window.finishAssistantStream();
        }
        JS);
    $page->assertSeeIn($status, 'Could not finish the answer.')
        ->assertEnabled($composer)
        ->assertNoAccessibilityIssues(1);
})->with(['light', 'dark']);

it('returns from the mobile sidebar to its keyboard opener', function (string $mode): void {
    $this->actingAs(seededA11yOwner()['user']);
    $toggle = exactA11yRole('button', 'Toggle sidebar');
    $sidebar = exactA11yRole('dialog', 'Main navigation');

    $page = visitA11y(route('dashboard', absolute: false), $mode)
        ->resize(375, 740)
        ->keys($toggle, 'Enter')
        ->assertVisible($sidebar)
        ->assertScript('() => document.activeElement?.closest(\'[data-mobile="true"]\') !== null');

    // Escape dismisses the focused notification button's tooltip before the sidebar.
    assertA11yAfterTransitions($page)
        ->keys(':focus', 'Escape')
        ->assertVisible($sidebar)
        ->keys(':focus', 'Escape')
        ->assertMissing($sidebar)
        ->assertVisible(exactA11yRole('button', 'Toggle sidebar', isFocused: true));
})->with(['light', 'dark']);
