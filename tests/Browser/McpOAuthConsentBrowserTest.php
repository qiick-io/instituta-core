<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Pest\Browser\Support\Selector;
use Qiick\McpOAuth\Contracts\GrantStoreContract;
use Qiick\McpOAuth\Enums\RevocationReasonEnum;
use Qiick\McpOAuth\McpOAuthServer;
use Qiick\McpOAuth\Services\PendingRevocationsService;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

beforeEach(function (): void {
    // CI has no storage/oauth-*.key files.
    $signingKey = openssl_pkey_new(['private_key_bits' => 2048]);
    expect($signingKey)->not->toBeFalse()
        ->and(openssl_pkey_export($signingKey, $privateKey))->toBeTrue();
    config([
        'passport.private_key' => $privateKey,
        'passport.public_key' => openssl_pkey_get_details($signingKey)['key'],
    ]);
});

it('previews only the final selection after rapid scope changes', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);

    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Preview client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    visit('/.well-known/oauth-protected-resource/mcp')->assertSee('resource');
    $authorize = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use brain:write brain-delete:write',
    ]);

    $page = visit($authorize)->waitForText('This client can read the brain, report gaps and open or edit its change proposals.')
        ->assertNotChecked('Allow requesting deletion of brain items');
    $page->script(<<<'JS'
        () => {
            const schedule = window.setTimeout.bind(window);
            const cancel = window.clearTimeout.bind(window);
            const fetch = window.fetch.bind(window);
            const pending = new Map();
            const scopes = [];
            let timerId = 1000000;

            window.setTimeout = (callback, delay, ...args) => {
                if (delay !== 350) return schedule(callback, delay, ...args);
                pending.set(++timerId, () => callback(...args));
                return timerId;
            };
            window.clearTimeout = (id) => {
                if (!pending.delete(id)) cancel(id);
            };
            window.fetch = (input, options) => {
                const url = new URL(input, location.origin);
                if (url.pathname === '/oauth/authorize/effective-access') {
                    scopes.push(url.searchParams.getAll('scopes[]'));
                }
                return fetch(input, options);
            };
            window.consentPreview = {
                scopes,
                run() {
                    for (const callback of pending.values()) callback();
                    pending.clear();
                },
            };
        }
        JS);

    $picker = '[data-test="api-key-set-all"]';
    $read = Selector::getByRoleSelector('option', ['name' => 'Read', 'exact' => true]);
    $write = Selector::getByRoleSelector('option', ['name' => 'Write', 'exact' => true]);
    $page->click($picker)->click($read)
        ->assertSeeIn('button[id$="-brain"]', 'Read')
        ->click($picker)->click($write)
        ->assertSeeIn('button[id$="-brain"]', 'Write')
        ->assertScript('() => window.consentPreview.scopes.length', 0);

    $page->script('() => window.consentPreview.run()');

    $page->waitForText('This client can read the brain, report gaps and open or edit its change proposals.')
        ->assertScript('() => window.consentPreview.scopes', [['brain:write']]);
});

/**
 * Registers a public loopback client the way Claude Code does and returns the
 * authorize URL, its verifier and the callback the browser returns to: the
 * test server itself, so the browser can load it.
 *
 * @return array{string, string, string, string}
 */
function loopbackAuthorization(): array
{
    $client = test()->postJson('/oauth/register', [
        'client_name' => 'Loopback client',
        'redirect_uris' => ['http://localhost/callback'],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    Route::get('callback', static fn (): string => 'Loopback callback');
    $verifier = Str::random(64);
    $callback = 'http://localhost:'.parse_url((string) config('app.url'), PHP_URL_PORT).'/callback';
    $authorize = '/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'state' => 'opaque-state',
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
    ]);

    return [$client, $authorize, $verifier, $callback];
}

it('keeps the consent page still while the access summary reloads', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    // Holds the next preview until the test releases it, and records every height the form takes.
    $page->script(<<<'JS'
        () => {
            const form = document.querySelector('[data-test="mcp-oauth-consent"]');
            const fetch = window.fetch.bind(window);
            const held = new Promise((resolve) => { window.releasePreview = resolve; });
            window.fetch = async (input, options) => {
                if (new URL(input, location.origin).pathname === '/oauth/authorize/effective-access') await held;
                return fetch(input, options);
            };
            window.formHeights = new Set([form.offsetHeight]);
            new ResizeObserver(() => window.formHeights.add(form.offsetHeight)).observe(form);
        }
        JS);

    $summary = '[data-test="mcp-oauth-consent"] [aria-live="polite"]';
    $page->check('input[id$="-admin:read"]')
        ->assertAttribute($summary, 'aria-busy', 'true')
        ->assertSeeIn($summary, 'This client can read the brain and report gaps.');

    $page->script('() => window.releasePreview()');
    $page->waitForText('It can read the organisation’s clients, products, members, settings, health and activity log')
        ->assertAttribute($summary, 'aria-busy', 'false')
        // The longer text overflows, so the box is a keyboard stop.
        ->assertScript("() => document.querySelector('{$summary}').parentElement.tabIndex", 0);

    $none = Selector::getByRoleSelector('option', ['name' => 'No access', 'exact' => true]);
    $page->uncheck('input[id$="-admin:read"]')
        ->click('[data-test="api-key-set-all"]')->click($none)
        ->assertSeeIn($summary, 'No access')
        ->assertScript('() => window.formHeights.size', 1);
});

it('confirms consent and returns a code the loopback client exchanges for a token', function (bool $hasTotp): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $code = $hasTotp ? browserAuthenticatorCode($owner) : null;
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [$client, $authorize, $verifier, $callback] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    $page->click('button[type="submit"]')->waitForText('Confirm it’s you')
        ->keys('[role="alertdialog"]', 'Escape')
        ->assertDontSee('Confirm it’s you')
        ->click('button[type="submit"]')->waitForText('Confirm it’s you');

    if ($code === null) {
        confirmBrowserIdentity($page);
    } else {
        confirmBrowserIdentityStrongly($page, $code);
    }

    $page->waitForText('Loopback callback');

    $returned = $page->url();
    parse_str((string) parse_url($returned, PHP_URL_QUERY), $response);
    expect(strtok($returned, '?'))->toBe($callback)
        ->and($response)->toHaveKeys(['code', 'state', 'iss'])
        ->and($response['state'])->toBe('opaque-state');

    $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'code' => $response['code'],
        'code_verifier' => $verifier,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
    ])->assertOk()->assertJsonPath('token_type', 'Bearer')->assertJsonPath('scope', 'mcp:use');
})->with(['password-only owner' => false, 'TOTP owner' => true]);

it('grants an admin scope only when the owner ticks it, without needing write access', function (?string $ticked): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.')
        ->assertNotChecked('input[id$="-admin:read"]')
        ->assertNotChecked('input[id$="-admin:write"]')
        ->assertSeeIn('button[id$="-brain"]', 'Read');

    if ($ticked !== null) {
        $page->check('input[id$="-'.$ticked.'"]')
            ->waitForText('It can read the organisation’s clients, products, members, settings, health and activity log');
    }
    if ($ticked === 'admin:write') {
        $page->waitForText('It can also create and rename clients, products and areas');
    }

    confirmBrowserIdentity($page->click('button[type="submit"]')->waitForText('Confirm it’s you'));
    $page->waitForText('Loopback callback');

    expect(ApiKey::query()->sole()->scopes)->toEqualCanonicalizing(array_values(array_filter(['brain:read', $ticked])));
})->with(['left alone' => null, 'admin:read', 'admin:write']);

it('offers a passkey owner confirmation without a password-only option', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $owner->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    visit($authorize)->waitForText('This client can read the brain and report gaps.')
        ->click('button[type="submit"]')->waitForText('Confirm it’s you')
        ->waitForText('Continue')
        ->assertMissing('[role="alertdialog"] input[type="password"]')
        ->assertMissing('[role="alertdialog"] [role="radio"]')
        ->assertDontSee('Use another method');
});

it('returns access_denied to the loopback client when the user denies', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize, , $callback] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    $page->click('Deny')->waitForText('Loopback callback');

    parse_str((string) parse_url($page->url(), PHP_URL_QUERY), $response);
    expect(strtok($page->url(), '?'))->toBe($callback)
        ->and($response)->not->toHaveKey('code')
        ->and($response['error'] ?? null)->toBe('access_denied')
        ->and($response['state'] ?? null)->toBe('opaque-state');
});

it('offers a primary security footer when step-up has no eligible method', function (string $mode): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create(['password' => null]);
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    $browser = visit($authorize);
    $page = ($mode === 'dark' ? $browser->inDarkMode() : $browser->inLightMode())
        ->waitForText('This client can read the brain and report gaps.');
    $page->click('button[type="submit"]')
        ->waitForText('Confirm it’s you')
        ->waitForText('No eligible confirmation method is available for this action.')
        ->assertScript("() => document.documentElement.classList.contains('dark')", $mode === 'dark')
        ->assertScript(<<<'JS'
            () => {
                const dialog = document.querySelector('[role="alertdialog"]');
                const cancel = dialog.querySelector('[data-step-up-cancel]');
                const link = dialog.querySelector('a');
                const warning = dialog.querySelector('[role="status"]');
                return document.activeElement === cancel
                    && link.parentElement === cancel.parentElement
                    && link.textContent.trim() === 'Account recovery'
                    && link.classList.contains('bg-primary')
                    && warning.classList.contains('text-warning')
                    && link.href === new URL('/settings/passkeys/recover', window.location.origin).href;
            }
            JS, true);

    $page->page()->locator(':focus')->press('Tab');
    $page->assertScript('() => document.activeElement?.textContent.trim()', 'Account recovery');
    $page->page()->locator(':focus')->press('Enter');
    $page->waitForText('Account recovery')->assertPathIs('/settings/passkeys/recover')
        ->assertSee('Contact your Instituta administrator to restore a confirmation method.');
})->with(['light', 'dark']);

it('keeps the consent controls unmounted inside a frame', function (): void {
    config([
        'security.x_frame_options' => 'SAMEORIGIN',
        'security.csp' => "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'",
    ]);
    // A fixture page mounts the real component separately from the package's protected route.
    Route::middleware('web')->get('/consent-frame-fixture', fn () => Inertia::render('oauth/authorize', [
        'authToken' => 'fixture',
        'client' => ['name' => 'Example app', 'redirectHost' => 'example.test', 'isNameSelfAsserted' => false, 'isRedirectLoopback' => false],
        'requestedProductScopes' => [],
        'options' => [
            'canGrant' => true, 'scopes' => [], 'organisations' => [], 'resources' => [],
            'notices' => [], 'workspaceName' => null, 'effectiveAccessUrl' => null,
        ],
    ]));
    Route::get('/frame-test', fn (): string => '<iframe src="/consent-frame-fixture"></iframe>');

    visit('/frame-test')->assertScript(<<<'JS'
        () => {
            const body = document.querySelector('iframe').contentDocument?.body;
            return Boolean(body?.textContent.includes('Start authorization in a top-level browser tab.'))
                && body.querySelector('[data-test="mcp-oauth-consent"]') === null;
        }
        JS, true);
});

it('shows a refused authorization request as a page, never JSON', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(User::factory()->create());
    [, $authorize] = loopbackAuthorization();

    visit(str_replace('response_type=code', 'response_type=token', $authorize))
        ->assertSee('Bad Request')
        ->assertDontSee('error_description');
});

it('shows a stale consent form as the refusal page, never JSON', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $code = browserAuthenticatorCode($owner);
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    $page->script(str_replace('AUTHORIZE_URL', json_encode($authorize, JSON_THROW_ON_ERROR), <<<'JS'
        () => {
            const open = XMLHttpRequest.prototype.open;
            const send = XMLHttpRequest.prototype.send;
            const approvals = new WeakSet();
            XMLHttpRequest.prototype.open = function (method, url, ...args) {
                if (method === 'POST' && new URL(url, location.origin).pathname === '/oauth/authorize') {
                    approvals.add(this);
                }
                return open.call(this, method, url, ...args);
            };
            XMLHttpRequest.prototype.send = function (body) {
                if (approvals.has(this)) {
                    // A second authorization replaces the pending request after confirmation.
                    void fetch(AUTHORIZE_URL).then(() => send.call(this, body));
                    return;
                }
                return send.call(this, body);
            };
        }
        JS));

    $page->click('button[type="submit"]')->waitForText('Confirm it’s you')
        ->fill('[role="alertdialog"] input[type="password"]', 'password')
        ->fill('[role="alertdialog"] input[autocomplete="one-time-code"]', $code)
        ->click('[role="alertdialog"] button[type="submit"]')
        ->waitForText('You do not have permission')
        ->assertPathIs('/oauth/authorize')
        ->assertDontSee('error_description')
        ->assertDontSee('Loopback callback');
});

it('keeps a pending Connected app visible and updates its reason after refresh', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    [$client] = loopbackAuthorization();
    $credential = ApiKey::factory()->create(['created_by' => $user->id, 'oauth_client_id' => $client]);
    $page = visit('/settings/connected-apps')->waitForText('Loopback client');

    $grant = app(GrantStoreContract::class)->find($credential->id);
    PendingRevocationsService::ensureClientLock($client);
    PendingRevocationsService::claim($grant, RevocationReasonEnum::User, fn (): bool => true);
    $page->click('button[aria-label="Revoke access for Loopback client"]')->click('[data-test="confirm-destructive"]');
    confirmBrowserIdentity($page)
        ->waitForText('Revocation pending')->assertSee('Credentials are disabled.')
        ->assertSee('Loopback client')->assertDontSee('Revoked · Revoked by you');

    $this->travel(6)->minutes();
    $this->artisan('mcp-oauth:complete-revocations')->assertSuccessful();
    $page->click('Refresh list')->waitForText('Revoked · Revoked by you')
        ->assertSee('Loopback client')->assertDontSee('Revocation pending');
});

it('lets an organisation owner open grant oversight and confirm a revocation', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    $code = browserAuthenticatorCode($owner);
    $organisation = Organisation::factory()->create(['name' => 'Team workspace']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->actingAs($owner);
    $user = User::factory()->create(['first_name' => 'Test', 'last_name' => 'Account']);
    [$client] = loopbackAuthorization();
    $grant = ApiKey::factory()->create([
        'name' => 'Workspace reader', 'organisation_id' => $organisation->id,
        'created_by' => $user->id, 'oauth_client_id' => $client,
    ]);

    $workspace = Selector::getByRoleSelector('option', ['name' => 'Team workspace', 'exact' => true]);
    $page = visit('/settings/connected-apps')->click(Selector::getByRoleSelector('tab', ['name' => 'Organisation grants']))
        ->click('#grant-organisation')->click($workspace)
        ->waitForText('1 active · 0 revoked')
        ->assertSee('Team workspace')->assertSee('Workspace reader')->assertSee('Test Account');
    $page->click(Selector::getByRoleSelector('button', ['name' => 'Revoke access', 'exact' => true]))
        ->waitForText('Confirm it’s you')
        ->fill('[role="alertdialog"] input[type="password"]', 'password')
        ->fill('[role="alertdialog"] input[autocomplete="one-time-code"]', $code)
        ->click('[role="alertdialog"] button[type="submit"]')
        ->waitForText('0 active · 1 revoked')->assertSee('Revoked by an administrator');

    expect($grant->fresh()->oauth_revocation_reason)->toBe('admin_grant');
});
