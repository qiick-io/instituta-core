<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureActiveBrowserSessionMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetSecurityHeadersMiddleware;
use App\Models\User;
use Illuminate\Foundation\Vite as ViteRenderer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Vite;
use Inertia\Ssr\Gateway;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Ssrf\UnsafeUrlException;
use Qiick\Outbound\Testing\FakeHostResolver;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/**
 * Run the middleware on a bare HTML response and return its headers.
 */
function securityHeadersForWebPage(): ResponseHeaderBag
{
    return app(SetSecurityHeadersMiddleware::class)
        ->handle(request()->create('/login', 'GET'), fn () => response('<html></html>'))
        ->headers;
}

beforeEach(function (): void {
    Vite::useHotFile(storage_path('framework/testing/missing-vite-hot-file'));
});

test('defense headers are set on web HTML responses', function (): void {
    $this->withoutVite();

    $response = $this->get('/login');

    $response->assertOk();
    $response->assertHeader('X-Content-Type-Options', 'nosniff');
    $response->assertHeader('X-Frame-Options', 'DENY');
    $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
    expect($response->headers->get('Permissions-Policy'))->toContain('camera=()')
        ->and($response->headers->get('Permissions-Policy'))->toContain('microphone=(self)')
        ->and($response->headers->get('Content-Security-Policy'))->toContain("default-src 'self'")
        ->and($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
});

test('private Inertia pages are not cached and sign-out rotates their history key', function (): void {
    $this->actingAs(User::factory()->create())
        ->withSession(['private_session_marker' => true]);
    $inertiaHeaders = [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];

    $this->get(route('profile.edit'))->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
    $this->get(route('profile.edit'), $inertiaHeaders)->assertOk()
        ->assertHeaderContains('Cache-Control', 'private')
        ->assertHeaderContains('Cache-Control', 'no-store')
        ->assertJsonPath('encryptHistory', true)
        ->assertJsonMissingPath('clearHistory');

    $this->post(route('logout'))->assertRedirect()->assertSessionMissing('private_session_marker');
    $this->assertGuest();
    $this->get(route('login'), $inertiaHeaders)->assertOk()->assertJsonPath('clearHistory', true);
    $this->get(route('login'), $inertiaHeaders)->assertOk()->assertJsonMissingPath('clearHistory');
});

test('revoked Inertia sessions are redirected to sign-in with private history cleared', function (): void {
    $this->actingAs(User::factory()->create())
        ->withSession([EnsureActiveBrowserSessionMiddleware::VERSION => 'revoked-version']);
    $inertiaHeaders = [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];

    $this->get(route('profile.edit'), $inertiaHeaders)->assertRedirect(route('login'))->assertStatus(303);
    $this->assertGuest();
    $this->get(route('login'), $inertiaHeaders)->assertOk()->assertJsonPath('clearHistory', true);
});

test('a protected Inertia visit without a live session clears private history at sign-in', function (): void {
    $inertiaHeaders = [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];

    $this->get(route('profile.edit'), $inertiaHeaders)->assertRedirect(route('login'));
    $this->get(route('login'), $inertiaHeaders)->assertOk()->assertJsonPath('clearHistory', true);
});

test('one fresh response nonce covers every rendered script and the page cannot be cached', function (): void {
    app()->instance(HostResolverContract::class, new FakeHostResolver(['vite.example.test' => ['127.0.0.1']]));
    app()->forgetInstance(RemoteUrlGuard::class);
    Http::preventStrayRequests()->fake(function (Request $request, array $options) {
        expect($request->url())->toBe('https://vite.example.test:5173/__inertia_ssr')
            ->and($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::127.0.0.1:5173']);

        return Http::response([]);
    });

    $hotFile = tempnam(sys_get_temp_dir(), 'instituta-vite-');
    File::put($hotFile, 'https://vite.example.test:5173');
    Vite::swap((new ViteRenderer)->useHotFile($hotFile));

    try {
        $nonces = [];

        for ($requestIndex = 0; $requestIndex < 2; $requestIndex++) {
            $response = $this->get('https://instituta.lucagiardi.com/login')->assertOk();
            $policy = (string) $response->headers->get('Content-Security-Policy');
            preg_match('/script-src ([^;]+)/', $policy, $directives);
            preg_match("/'nonce-([a-zA-Z0-9]+)'/", $directives[1], $nonceMatch);
            $nonce = $nonceMatch[1];

            expect($directives[1])->toContain("'strict-dynamic'")
                ->not->toContain("'unsafe-inline'", "'unsafe-eval'")
                ->and($response->headers->get('Cache-Control'))->toContain('private', 'no-store');

            preg_match_all('/<script\b[^>]*>/', (string) $response->getContent(), $tags);
            expect(count($tags[0]))->toBeGreaterThan(2);

            foreach ($tags[0] as $tag) {
                expect($tag)->toContain('nonce="'.$nonce.'"');
            }

            $nonces[] = $nonce;
        }

        expect($nonces[0])->not->toBe($nonces[1]);
        Http::assertSentCount(2);
    } finally {
        File::delete($hotFile);
    }
});

test('the SSR gateway can reach its configured loopback server without a general loopback allowance', function (): void {
    Http::preventStrayRequests()->fake(function (Request $request, array $options) {
        expect($request->url())->toBe('http://127.0.0.1:13714/health')
            ->and($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::127.0.0.1:13714']);

        return Http::response();
    });

    expect(app(Gateway::class)->isHealthy())->toBeTrue();
    expect(fn () => Http::get('http://127.0.0.1:13714/health'))->toThrow(UnsafeUrlException::class);

    config(['inertia.ssr.url' => 'http://169.254.169.254']);
    expect(app(Gateway::class)->isHealthy())->toBeFalse();

    Http::assertSentCount(1);
});

test('the default script policy requires a nonce without unsafe script fallbacks', function (): void {
    $policy = (string) securityHeadersForWebPage()->get('Content-Security-Policy');
    preg_match('/(?:^|; )script-src ([^;]+)/', $policy, $directives);

    expect($directives[1])->toContain("'nonce-".Vite::cspNonce()."'", "'strict-dynamic'")
        ->not->toContain("'unsafe-inline'", "'unsafe-eval'");
});

test('an Inertia error outside the web route group has a matching nonce and CSP', function (): void {
    $this->actingAs(User::factory()->create());
    $response = $this->get('/missing-page')->assertNotFound();
    preg_match("/'nonce-([a-zA-Z0-9]+)'/", (string) $response->headers->get('Content-Security-Policy'), $nonceMatch);

    expect($response->getContent())->toContain('<script nonce="'.$nonceMatch[1].'">');
});

test('defense headers are not applied to public API JSON', function (): void {
    $response = $this->getJson('/api/v1/openapi.json');

    expect($response->headers->has('Content-Security-Policy'))->toBeFalse()
        ->and($response->headers->has('X-Frame-Options'))->toBeFalse();
});

test('an existing Content-Security-Policy header is not overwritten', function (): void {
    $response = response('bytes', 200, [
        'Content-Security-Policy' => "default-src 'none'",
    ]);

    $out = app(SetSecurityHeadersMiddleware::class)->handle(
        request()->create('/login', 'GET'),
        fn () => $response,
    );

    expect($out->headers->get('Content-Security-Policy'))->toBe("default-src 'none'")
        ->and($out->headers->get('X-Frame-Options'))->toBe('DENY');
});

test('SECURITY_CSP override is returned verbatim', function (): void {
    config(['security.csp' => "  default-src 'none'  "]);

    expect(securityHeadersForWebPage()->get('Content-Security-Policy'))->toBe("default-src 'none'");
});

test('a configured CSP can include the response nonce', function (): void {
    config(['security.csp' => "script-src 'nonce-{nonce}'; object-src 'none'"]);

    $headers = securityHeadersForWebPage();

    expect($headers->get('Content-Security-Policy'))->toBe("script-src 'nonce-".Vite::cspNonce()."'; object-src 'none'");
});

test('security headers have no off switch', function (): void {
    config(['security.enabled' => false]);

    expect(securityHeadersForWebPage()->get('X-Frame-Options'))->toBe('DENY')
        ->and(require base_path('config/security.php'))->not->toHaveKey('enabled');
});
