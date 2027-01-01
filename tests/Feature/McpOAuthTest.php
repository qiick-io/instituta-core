<?php

declare(strict_types=1);

use App\Actions\CreateApiKeyAction;
use App\Actions\GrantOrganisationAccessAction;
use App\Actions\ProvisionNativeSourceAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Item;
use App\Models\Organisation;
use App\Models\Product;
use App\Models\Source;
use App\Models\User;
use App\Services\AgentLessonService;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\StepUp\StepUpFactorsService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\Fluent\AssertableJson;
use Inertia\Testing\AssertableInertia;
use Laravel\Mcp\Enums\ProtocolVersion;
use Qiick\Access\Testing\PerimeterConformanceService;
use Qiick\ApiKeys\Enums\CredentialKindEnum;
use Qiick\McpOAuth\Contracts\AdminSwitchContract;
use Qiick\McpOAuth\Contracts\ClientMetadataDocumentFetcherContract;
use Qiick\McpOAuth\Data\ClientMetadataDocumentData;
use Qiick\McpOAuth\Enums\ClientMetadataFetchStatusEnum;
use Qiick\McpOAuth\McpOAuthServer;
use Qiick\McpOAuth\Testing\FakeAdminSwitch;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\ScopeRef;
use Tests\Support\LessonEvidenceFixture;
use Tests\Support\PendingOAuthRevocationFixtureService;

function oauthMcpHeaders(?string $token = null): array
{
    return [
        'Accept' => 'application/json, text/event-stream',
        'MCP-Protocol-Version' => ProtocolVersion::initializeSupported()[0] ?? '2025-11-25',
        ...($token === null ? [] : ['Authorization' => 'Bearer '.$token]),
    ];
}

function mcpOAuthCall(string $method, array $parameters): array
{
    return ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $parameters];
}

// Client registration opens with the first account of the install.
beforeEach(fn () => User::factory()->create());

it('requires a dated CI API key on MCP and keeps REST key lifetime compatibility', function (): void {
    $this->app->instance(AdminSwitchContract::class, new FakeAdminSwitch(false));
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'CI', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted,
    );
    $issued['key']->forceFill(['expires_at' => null])->save();
    $request = mcpOAuthCall('tools/list', []);

    $this->postJson('/mcp', $request, oauthMcpHeaders($issued['plain']))->assertUnauthorized()
        ->assertJsonPath('error.data.error', 'unauthenticated');
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])->assertOk();

    $issued['key']->forceFill(['expires_at' => now()->addDay()])->save();
    $this->postJson('/mcp', $request, oauthMcpHeaders($issued['plain']))->assertOk();

    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertNotFound();
});

it('limits the original lifetime of MCP API keys and lets operators lower it', function (): void {
    $this->freezeSecond();
    $issuedAt = now();
    config(['instituta.mcp.enabled' => true]);
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'CI', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted,
    );
    $issued['key']->forceFill(['expires_at' => now()->addYears(100)])->save();
    $request = mcpOAuthCall('tools/list', []);
    $headers = oauthMcpHeaders($issued['plain']);

    $this->postJson('/mcp', $request, $headers)->assertUnauthorized()->assertJsonPath('error.data.error', 'unauthenticated');
    $this->getJson('/api/v1/scopes', ['Authorization' => 'Bearer '.$issued['plain']])->assertOk();

    $issued['key']->forceFill(['expires_at' => now()->addDays(365)])->save();
    $this->postJson('/mcp', $request, $headers)->assertOk();

    config(['instituta.mcp.api_key_max_lifetime_days' => 30]);
    $this->travelTo($issuedAt->addDays(340));
    $this->postJson('/mcp', $request, $headers)->assertUnauthorized()->assertJsonPath('error.data.error', 'unauthenticated');

    $this->travelTo($issuedAt);
    $issued['key']->forceFill(['expires_at' => $issuedAt->addDays(30)])->save();
    $this->postJson('/mcp', $request, $headers)->assertOk();
});

it('preserves API-key contract errors and the discovery challenge when OAuth is enabled', function (): void {
    config([
        'app.url' => 'https://brain.example.com',
    ]);
    $organisation = Organisation::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute(User::factory()->create(), $organisation, RoleEnum::Owner);
    $issued = app(CreateApiKeyAction::class)->execute(
        $principal, 'CI', ScopeTypeEnum::Organisation, $organisation->id, RoleEnum::Owner, VisibilityEnum::Restricted,
        expiresAt: now()->addDay(),
    );
    $request = mcpOAuthCall('tools/list', []);
    $headers = oauthMcpHeaders($issued['plain']);
    $metadata = 'https://brain.example.com/.well-known/oauth-protected-resource/mcp';

    $issued['key']->forceFill(['scopes' => []])->save();
    $this->postJson('/mcp', $request, $headers)->assertForbidden()
        ->assertJsonPath('error.data.error', 'ability_missing')
        ->assertJsonPath('error.data.oauth_error', 'insufficient_scope')
        ->assertJsonPath('error.data.scope', 'brain:read')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="insufficient_scope", scope="brain:read", resource_metadata="'.$metadata.'"');

    $issued['key']->forceFill(['revoked_at' => now()])->save();
    $this->postJson('/mcp', $request, $headers)->assertUnauthorized()
        ->assertJsonPath('error.data.error', 'unauthenticated')
        ->assertJsonPath('error.data.oauth_error', 'invalid_token')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", error="invalid_token", resource_metadata="'.$metadata.'"');
});

it('preserves secure browser-bound consent through trusted ingress', function (bool $isCloud): void {
    $host = 'brain.example.com';
    $proxy = '192.0.2.31';
    config(['app.url' => 'https://'.$host, 'trustedproxy.proxies' => $isCloud ? null : [$proxy]]);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Test MCP client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
    ])->assertCreated()->json('client_id');
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, Organisation::factory()->create(), RoleEnum::Owner);
    $query = http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
    ]);

    $platform = $_SERVER['LARAVEL_CLOUD'] ?? null;
    try {
        $_SERVER['LARAVEL_CLOUD'] = $isCloud ? '1' : '0';
        $forwarded = ['X-Forwarded-Proto' => 'https'];
        $binding = $this->actingAs($owner)->withServerVariables(['REMOTE_ADDR' => $proxy])
            ->get('http://'.$host.'/oauth/authorize?'.$query, $forwarded)->assertRedirect();
        $cookie = $binding->getCookie('__Host-mcp-oauth-consent');
        $location = $binding->headers->get('Location');
        expect(request()->isSecure())->toBeTrue()
            ->and($location)->toStartWith('https://'.$host.'/oauth/authorize?')
            ->and($cookie?->isSecure())->toBeTrue()
            ->and($cookie?->isHttpOnly())->toBeTrue()
            ->and($cookie?->getDomain())->toBeNull();

        $upstream = 'http://'.substr($location, strlen('https://'));
        $this->get($upstream, $forwarded)->assertForbidden();
        $this->withCookie($cookie->getName(), $cookie->getValue())->get($upstream, $forwarded)->assertOk();
    } finally {
        if ($platform === null) {
            unset($_SERVER['LARAVEL_CLOUD']);
        } else {
            $_SERVER['LARAVEL_CLOUD'] = $platform;
        }
    }
})->with(['self-hosted reverse proxy' => [false], 'Laravel Cloud ingress' => [true]]);

it('requires the secure browser binding to continue consent on the Docker example URL', function (): void {
    config(['app.url' => 'http://localhost:8080', 'trustedproxy.proxies' => ['192.0.2.31']]);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Test MCP client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
    ])->assertCreated()->json('client_id');
    $query = http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
    ]);
    $binding = $this->actingAs(User::factory()->create())->withServerVariables(['REMOTE_ADDR' => '192.0.2.42'])
        ->get('http://localhost:8080/oauth/authorize?'.$query, ['X-Forwarded-Proto' => 'https'])->assertRedirect();
    expect(request()->isSecure())->toBeFalse()
        ->and($binding->getCookie('__Host-mcp-oauth-consent')?->isSecure())->toBeTrue();
    $this->get($binding->headers->get('Location'))->assertForbidden();
});

it('confirms MCP consent with the methods allowed by the owner’s enrolled factors and browser session', function (array $methods, ?string $restrictedSession = null): void {
    config(['app.url' => 'https://brain.example.com']);
    $callback = 'https://client.example.com/callback';
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Test MCP client',
        'redirect_uris' => [$callback],
        'token_endpoint_auth_method' => 'none',
    ])->assertCreated()->json('client_id');

    $hasTotp = in_array('password_and_totp', $methods, true);
    $owner = ($hasTotp ? User::factory()->withTwoFactor() : User::factory())->create();
    if (in_array('passkey', $methods, true)) {
        $owner->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    }

    $organisation = Organisation::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($owner);

    $binding = $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => app(McpOAuthServer::class)->resourceIdentifier(),
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
        'scope' => 'mcp:use',
    ]))->assertRedirect();
    $cookie = $binding->getCookie('__Host-mcp-oauth-consent');
    $continuation = $binding->headers->get('Location');
    $page = $this->withCookie($cookie->getName(), $cookie->getValue())->get($continuation, [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(Request::create($continuation)) ?? '',
    ])->assertOk();
    $pageCookie = $page->getCookie($cookie->getName());
    $this->withCookie($pageCookie->getName(), $pageCookie->getValue());

    $draft = [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['brain:read'],
        'resources' => ['organisation:'.$organisation->id],
    ];
    $context = $this->postJson('/oauth/authorize', $draft)->assertStatus(423)->json('context');
    $begin = route('access.step-up.begin');
    $this->postJson($begin, ['context' => $context])
        ->assertOk()->assertExactJson(['methods' => $methods]);

    if ($methods !== ['password']) {
        $this->postJson($begin, ['context' => $context, 'method' => 'password'])->assertForbidden();
        $this->postJson($begin, ['context' => $context, 'method' => 'recovery_code'])->assertForbidden();
    }

    if ($methods === ['passkey']) {
        expect(DB::table('oauth_auth_codes')->exists())->toBeFalse();

        return;
    }

    $proof = $hasTotp ? $this->identityProofWithAuthenticator($context, $owner) : $this->identityProof($context);
    $headers = [RequireIdentityConfirmationMiddleware::PROOF => $proof['proof']];

    if ($restrictedSession !== null) {
        $isImpersonated = $restrictedSession === 'impersonated';
        $this->withSession($isImpersonated
            ? [InstitutaStepUpService::IMPERSONATOR_SESSION_KEY => User::factory()->create()->id]
            : [StepUpFactorsService::RECOVERED_SIGN_IN => true]);
        session()->save();
        $this->postJson($begin, ['context' => $context])->assertForbidden();
        $this->postJson('/oauth/authorize', $draft, $headers)->assertStatus($isImpersonated ? 403 : 423);
        $this->assertDatabaseCount('oauth_auth_codes', 0);

        return;
    }

    $this->post('/oauth/authorize', $draft, $headers)->assertRedirectContains($callback.'?code=');
})->with([
    'password-only owner' => [['password']],
    'passkey owner' => [['passkey']],
    'TOTP owner' => [['password_and_totp']],
    'passkey and TOTP owner' => [['passkey', 'password_and_totp']],
    'impersonated session' => [['password'], 'impersonated'],
    'recovered session' => [['password_and_totp'], 'recovered'],
]);

it('binds a PKCE token to the MCP audience and live human perimeter', function (bool $isCimd): void {
    config(['app.url' => 'https://brain.example.com']);
    $callback = 'https://client.example.com/callback';
    $resource = app(McpOAuthServer::class)->resourceIdentifier();

    if ($isCimd) {
        $signingKey = openssl_pkey_new(['private_key_bits' => 2048]);
        expect($signingKey)->not->toBeFalse();
        expect(openssl_pkey_export($signingKey, $privateKey))->toBeTrue();
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($signingKey)['key'],
        ]);
        $client = 'https://metadata.example.com/metadata.json';
        $fetcher = Mockery::mock(ClientMetadataDocumentFetcherContract::class);
        $fetcher->shouldReceive('fetch')->with($client, null)->once()->andReturn(new ClientMetadataDocumentData(
            ClientMetadataFetchStatusEnum::Fetched,
            [
                'client_id' => $client,
                'client_name' => 'Test MCP client',
                'redirect_uris' => [$callback],
                'token_endpoint_auth_method' => 'none',
                'grant_types' => ['authorization_code', 'refresh_token'],
                'response_types' => ['code'],
            ],
            maxAgeSeconds: 300,
        ));
        app()->instance(ClientMetadataDocumentFetcherContract::class, $fetcher);
    } else {
        $client = $this->postJson('/oauth/register', [
            'client_name' => 'Test MCP client',
            'redirect_uris' => [$callback],
            'token_endpoint_auth_method' => 'none',
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
        ])->assertCreated()->json('client_id');
        $this->getJson('/oauth/jwks')->assertOk()->assertJsonCount(1, 'keys');
    }

    $organisation = Organisation::factory()->create();
    $owner = User::factory()->withTwoFactor()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    Item::factory()->create(['source_id' => $source->id, 'title' => 'Visible internal rule', 'visibility' => VisibilityEnum::Internal]);
    Item::factory()->create(['source_id' => $source->id, 'title' => 'Restricted rule', 'visibility' => VisibilityEnum::Restricted]);

    $this->postJson('/mcp', mcpOAuthCall('tools/list', []), oauthMcpHeaders())->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer realm="mcp", scope="mcp:use", resource_metadata="https://brain.example.com/.well-known/oauth-protected-resource/mcp"');
    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk()->assertJsonPath('resource', $resource);
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('client_id_metadata_document_supported', true);

    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    $authorize = [
        'response_type' => 'code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'resource' => $resource,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'state' => 'test-state',
        'scope' => 'mcp:use brain:write brain-delete:write',
    ];
    $this->actingAs($owner);
    $this->getJson('/oauth/authorize?'.http_build_query([...$authorize, 'resource' => 'https://another.example.com/mcp']))->assertBadRequest();
    $this->getJson('/oauth/authorize?'.http_build_query([...$authorize, 'code_challenge_method' => 'plain']))->assertBadRequest();

    $authorizationUrl = '/oauth/authorize?'.http_build_query($authorize);
    $assetVersion = app(HandleInertiaRequests::class)->version(Request::create($authorizationUrl));
    $binding = $this->get($authorizationUrl)->assertRedirect()
        ->assertCookie('__Host-mcp-oauth-consent');
    $continuation = $binding->headers->get('Location');
    $cookie = $binding->getCookie('__Host-mcp-oauth-consent');
    expect($cookie->isSecure())->toBeTrue()
        ->and($cookie->isHttpOnly())->toBeTrue()
        ->and($cookie->getSameSite())->toBe('lax')
        ->and($cookie->getPath())->toBe('/')
        ->and($cookie->getDomain())->toBeNull();
    $this->get($continuation)->assertForbidden();
    $page = $this->withCookie($cookie->getName(), $cookie->getValue())
        ->get($continuation, ['X-Inertia' => 'true', 'X-Inertia-Version' => $assetVersion ?? ''])->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertJsonPath('component', 'oauth/authorize')
        ->assertJsonPath('props.requestedProductScopes', ['brain:write', 'brain-delete:write'])
        ->assertJsonPath('props.options.organisations.0.label', $organisation->name)
        ->assertJsonPath('props.options.scopes.0.value', 'brain:read')
        ->assertJsonPath('props.options.scopes.1.value', 'brain:write')
        ->assertJsonPath('props.options.scopes.2.isSensitive', true)
        ->assertJsonPath('props.client.redirectHost', 'client.example.com');
    $pageCookie = $page->getCookie($cookie->getName());
    $this->withCredentials()->withCookie($pageCookie->getName(), $pageCookie->getValue());

    if ($isCimd) {
        $page->assertJsonPath('props.client.metadataDocumentHost', 'metadata.example.com');
    } else {
        $page->assertJsonMissingPath('props.client.metadataDocumentHost');
    }

    $this->assertDatabaseHas('oauth_clients', ['name' => 'Test MCP client', 'provider' => 'users']);

    $preview = [
        'organisation' => $organisation->id,
        'resources' => ['organisation:'.$organisation->id],
    ];
    $this->getJson(route('passport.authorizations.effective-access', [...$preview, 'scopes' => ['brain:read']]))
        ->assertOk()->assertJsonPath('can', 'This client can read the brain and report gaps. Access follows the client’s current perimeter and visibility limit.');
    $this->getJson(route('passport.authorizations.effective-access', [...$preview, 'scopes' => ['brain:write']]))
        ->assertOk()->assertJsonPath('can', 'This client can read the brain, report gaps and open or edit its change proposals. Native changes can publish immediately in a Direct scope. Access follows the client’s current perimeter and visibility limit.');
    $this->getJson(route('passport.authorizations.effective-access', [...$preview, 'scopes' => ['sources:read']]))
        ->assertUnprocessable();
    $approval = [
        'auth_token' => $page->json('props.authToken'),
        'scopes' => ['brain:write', 'brain-delete:write'],
        'resources' => ['organisation:'.$organisation->id],
    ];
    // Laravel's password timestamp alone never approves an app.
    $this->withoutAutomaticIdentityConfirmation()->signInForConfirmation($owner);
    $this->withSession(['auth.password_confirmed_at' => time()]);
    /** Each submitted draft is challenged and confirmed with the password and an authenticator code. */
    $confirm = function (array $draft) use ($owner): array {
        $challenge = $this->postJson('/oauth/authorize', $draft)->assertStatus(423)->assertJsonPath('purpose', 'passport.authorizations.approve');
        $this->postJson(route('access.step-up.begin'), ['context' => $challenge->json('context'), 'method' => 'password'])->assertForbidden();

        return [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProofWithAuthenticator($challenge->json('context'), $owner)['proof']];
    };
    $this->postJson('/oauth/authorize', $approval, $confirm($approval))->assertUnprocessable();
    $selected = [...$approval, 'sensitive_scopes' => ['brain-delete:write']];
    // A proof for one draft does not approve another.
    $this->postJson('/oauth/authorize', $selected, $confirm($approval))->assertStatus(423);
    $authorization = $this->post('/oauth/authorize', $selected, $confirm($selected))
        ->assertRedirect()->assertCookieExpired($cookie->getName());
    $this->withoutAutomaticIdentityConfirmation(false);

    parse_str((string) parse_url($authorization->headers->get('Location'), PHP_URL_QUERY), $redirect);
    expect($redirect)->toHaveKeys(['code', 'state', 'iss'])
        ->and($redirect['iss'])->toBe('https://brain.example.com');

    $token = $this->postJson('/oauth/token', [
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => $callback,
        'code' => $redirect['code'],
        'code_verifier' => $verifier,
        'resource' => $resource,
    ])->assertOk()->assertJsonPath('scope', 'mcp:use')
        ->assertJson(fn (AssertableJson $response) => $response->whereType('expires_in', 'integer')->etc());

    expect($token->json('expires_in'))->toBeGreaterThan(890)->toBeLessThanOrEqual(900);
    $tokenHeaders = oauthMcpHeaders($token->json('access_token'));
    $credential = ApiKey::query()->whereNotNull('oauth_client_id')->sole();
    expect($credential->owner_principal_id)->toBe($principal->id)
        ->and($credential->credential_kind)->toBe(CredentialKindEnum::OauthGrant->value)
        ->and($credential->metadata['oauth_sensitive_scopes'])->toBe(['brain-delete:write']);
    expect(DB::table('oauth_access_tokens')->where('api_key_id', $credential->id)->value('audience'))->toBe($resource);

    $feedbackBucket = 'instituta:mcp:feedback-principal:'.$principal->id;
    RateLimiter::increment($feedbackBucket, 3600, 120);
    $this->postJson('/mcp', mcpOAuthCall('tools/call', [
        'name' => 'instituta_feedback', 'arguments' => ['kind' => 'missing', 'summary' => 'The return instructions are missing.'],
    ]), $tokenHeaders)->assertTooManyRequests()->assertHeader('Retry-After')
        ->assertSee('This principal has reached the hourly feedback limit across credentials.');
    RateLimiter::clear($feedbackBucket);

    // An app connection learns its products and limits from the same identity as an API key.
    $product = Product::factory()->for(Company::factory()->for($organisation))->create();
    $identity = json_decode($this->postJson('/mcp', mcpOAuthCall('resources/read', ['uri' => 'instituta://me']), $tokenHeaders)
        ->assertOk()->json('result.contents.0.text'), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($identity['products'], 'id'))->toBe([$product->id])
        ->and(array_column($identity['limits'], 'topic'))->toBe(['lessons']);
    $this->postJson('/mcp', mcpOAuthCall('tools/call', ['name' => 'instituta_context', 'arguments' => ['q' => 'rule', 'product_id' => $product->id]]), $tokenHeaders)
        ->assertOk()->assertJsonPath('result.isError', false);

    $map = function () use ($tokenHeaders): array {
        $contents = $this->postJson('/mcp', mcpOAuthCall('resources/read', ['uri' => 'instituta://map']), $tokenHeaders)
            ->assertOk()->json('result.contents.0.text');

        return json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    };
    app(PerimeterConformanceService::class)->assertHiddenRowsAreUnobservable(
        ['oauth-map'],
        ['oauth-map' => fn (): array => ['count' => array_sum(array_column($map()['areas'], 'count'))]],
        ['oauth-map' => ['count' => 1]],
        fn () => Item::factory()->create(['source_id' => $source->id, 'visibility' => VisibilityEnum::Restricted]),
    );
    // A connection for the organisation proposes a lesson for one of its products.
    $record = LessonEvidenceFixture::create(app(ProvisionNativeSourceAction::class)->execute($product, $owner));
    app(SettingsContract::class)->set([AgentLessonService::CAPTURE_ENABLED => true], ScopeRef::of('product', $product->id, $organisation->id));
    $this->postJson('/mcp', mcpOAuthCall('tools/call', ['name' => 'instituta_propose', 'arguments' => [
        'kind' => 'lesson', 'product_id' => $product->id, 'activity_type' => 'coding', 'outcome_kind' => 'mistake', 'situation' => 'Changing a shared query.',
        'what_happened' => 'One caller was missed.', 'takeaway' => 'List the callers of a shared query before the change.',
        'expires_at' => now('UTC')->addDay()->format('Y-m-d\TH:i:s\Z'), 'evidence' => [$record],
    ]]), $tokenHeaders)->assertOk()->assertJsonPath('result.structuredContent.status', 'open');
    $this->getJson('/api/v1/scopes', $tokenHeaders)->assertUnauthorized();

    if (! $isCimd) {
        $this->seed([PermissionSeeder::class, RoleSeeder::class]);
        $admin = grantInstanceSuperAdmin(User::factory()->create());
        $settingsUrl = route('instance.integrations.mcp-oauth.update');
        $this->actingAs($admin);
        $this->put($settingsUrl, ['is_allowed' => false])->assertRedirect();
        $this->postJson('/mcp', mcpOAuthCall('tools/list', []), $tokenHeaders)->assertUnauthorized();
        $this->postJson('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $token->json('refresh_token')])->assertNotFound();
        $this->put($settingsUrl, ['is_allowed' => true])->assertRedirect();
        $this->actingAs($owner);
        $this->postJson('/mcp', mcpOAuthCall('tools/list', []), $tokenHeaders)->assertOk();
    }

    $refreshedToken = $this->postJson('/oauth/token', [
        'grant_type' => 'refresh_token',
        'client_id' => $client,
        'refresh_token' => $token->json('refresh_token'),
        'resource' => $resource,
    ])->assertOk()->assertJsonPath('scope', 'mcp:use');
    $tokenHeaders = oauthMcpHeaders($refreshedToken->json('access_token'));
    $this->postJson('/mcp', mcpOAuthCall('tools/list', []), $tokenHeaders)->assertOk();

    $connectedApps = route('mcp-oauth.connected-apps.index');
    $connectedAppsWithHistory = route('mcp-oauth.connected-apps.index', ['include_revoked' => 1]);
    $this->getJson($connectedApps)->assertOk()
        ->assertJsonPath('connectedApps.0.id', (string) $credential->id);
    $this->get($connectedApps, ['Accept' => '*/*'])
        ->assertJsonPath('connectedApps.0.id', (string) $credential->id);
    $this->get($connectedApps, ['Accept' => 'text/html'])
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('settings/connected-apps')
            ->where('connectedApps.0.id', (string) $credential->id));

    $revokeUrl = '/settings/connected-apps/'.$credential->id;
    if ($isCimd) {
        $this->deleteJson($revokeUrl)->assertNoContent();
    } else {
        PendingOAuthRevocationFixtureService::interrupt($owner, $credential->id);
        $this->deleteJson($revokeUrl)->assertConflict();
        $this->getJson($connectedAppsWithHistory)->assertJsonPath('pendingGrantIds.0', $credential->id)
            ->assertJsonPath('connectedApps.0.id', $credential->id)->assertJsonCount(0, 'revokedApps');
        $this->postJson('/mcp', mcpOAuthCall('tools/list', []), $tokenHeaders)->assertUnauthorized();
        $this->travel(6)->minutes();
        $this->artisan('mcp-oauth:complete-revocations')->assertSuccessful();
    }

    $this->getJson($connectedApps)->assertExactJson(['connectedApps' => []]);
    $this->getJson($connectedAppsWithHistory)->assertJsonCount(0, 'connectedApps')
        ->assertJsonCount(0, 'pendingGrantIds')
        ->assertJsonPath('revokedApps.0.id', $credential->id)
        ->assertJsonPath('revokedApps.0.revocationReason', 'user');
    $this->postJson('/mcp', mcpOAuthCall('tools/list', []), $tokenHeaders)->assertUnauthorized();
})->with(['CIMD with external keys' => true, 'DCR with managed keys on a fresh install' => false]);
