<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Pest\Browser\Support\Selector;
use Qiick\McpOAuth\McpOAuthServer;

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
