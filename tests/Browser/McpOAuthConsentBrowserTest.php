<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Pest\Browser\Support\Selector;
use Qiick\McpOAuth\McpOAuthServer;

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
        'scope' => 'mcp:use brain:write',
    ]);

    $page = visit($authorize)->waitForText('This client can read the brain, report gaps and open or edit its change proposals.');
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

it('connects a loopback client and returns a code the client exchanges for a token', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [$client, $authorize, $verifier, $callback] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    $page->click('button[type="submit"]')->waitForText('Loopback callback');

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
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $this->actingAs($owner);
    [, $authorize] = loopbackAuthorization();

    $page = visit($authorize)->waitForText('This client can read the brain and report gaps.');
    // A second authorization in the same session replaces the pending request.
    $page->script('async () => { await fetch(location.href); }');

    $page->click('button[type="submit"]')->waitForText('You do not have permission')
        ->assertPathIs('/oauth/authorize')
        ->assertDontSee('error_description')
        ->assertDontSee('Loopback callback');
});
