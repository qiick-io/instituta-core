<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\AppBuildService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    $this->withoutVite();

    Route::middleware('web')->get('/__test/http-error/{status}', function (int $status) {
        abort($status);
    });
});

test('a guest 404 on a web route redirects to login', function (): void {
    $this->get('/this-route-does-not-exist')
        ->assertRedirect(route('login'));
});

test('an authenticated 404 renders the inertia error page', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/this-route-does-not-exist')
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 404)
            ->where('homeUrl', route('dashboard')));
});

test('an authenticated 403 renders the inertia error page', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/__test/http-error/403')
        ->assertForbidden()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 403));
});

test('an error page resolves deferred shared props instead of reloading the failed URL', function (): void {
    Route::middleware('web')->post('/__test/http-error/{status}', fn (int $status) => abort($status));

    $this->actingAs(User::factory()->create())
        ->post('/__test/http-error/403', [], ['X-Inertia' => 'true'])
        ->assertForbidden()
        ->assertJsonMissingPath('deferredProps')
        ->assertJsonPath('props.review', fn (mixed $review): bool => is_array($review))
        ->assertJsonPath('props.notifications.unread_count', 0);
});

test('a 503 renders the inertia error page for web requests', function (): void {
    $this->get('/__test/http-error/503')
        ->assertStatus(503)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 503));
});

test('database disconnects return a retry hint in web and API responses', function (): void {
    config(['app.debug' => true]);
    $disconnect = static function (): never {
        $exception = new PDOException('Private database details.');
        $exception->errorInfo = ['HY000', 2002, 'Private database details.'];

        throw $exception;
    };
    Route::get('/__test/database-unavailable', $disconnect);
    Route::get('/api/v1/__test/database-unavailable', $disconnect);

    $this->get('/__test/database-unavailable')->assertStatus(503)->assertHeader('Retry-After', '5')
        ->assertDontSee('Private database details.');
    $this->getJson('/api/v1/__test/database-unavailable')->assertStatus(503)->assertHeader('Retry-After', '5')
        ->assertJsonPath('error', 'request_failed')->assertDontSee('Private database details.');
});

test('json clients keep the default error payload', function (): void {
    $this->getJson('/this-route-does-not-exist')
        ->assertNotFound()
        ->assertJsonStructure(['message']);
});

test('an authenticated 500 renders the inertia error page when debug is off', function (): void {
    config(['app.debug' => false]);

    $this->actingAs(User::factory()->create())
        ->get('/__test/http-error/500')
        ->assertStatus(500)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('status', 500));
});

test('a model-not-found 404 shares auth so the app layout can render', function (): void {
    $user = User::factory()->create();

    // Route matches (session runs) but binding fails before HandleInertiaRequests.
    Route::middleware('web')->get('/__test-users/{user}', function (User $user) {
        return response('ok');
    });

    $this->actingAs($user)
        ->get('/__test-users/999999')
        ->assertNotFound()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('errors/error-page')
            ->where('auth.user.id', $user->public_id));
});

test('an unhandled exception renders the inertia error page outside debug mode', function (bool $isDebug): void {
    config(['app.debug' => $isDebug]);
    Route::middleware('web')->get('/__test/unhandled', static fn () => throw new LogicException('Private detail.'));

    $response = $this->actingAs(User::factory()->create())->get('/__test/unhandled')->assertStatus(500);

    if ($isDebug) {
        $response->assertSee('Private detail.');

        return;
    }

    $response->assertDontSee('Private detail.')
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->where('status', 500));
})->with(['debug' => true, 'production' => false]);

test('an exception while rendering the error page falls back to the default page', function (): void {
    config(['app.debug' => false]);
    Route::middleware('web')->get('/__test/unhandled', static fn () => throw new LogicException('Private detail.'));
    Inertia::share('broken', static fn () => throw new LogicException('Second failure.'));

    $this->get('/__test/unhandled')->assertStatus(500)->assertDontSee('Private detail.')->assertDontSee('Second failure.');
});

test('shared props of one request never reach the next request in the same process', function (string $firstUrl, int $firstStatus): void {
    // Without a session the error page shares nothing, so it shows whatever the previous request left behind.
    Route::get('/__test/without-session', static fn () => abort(503));
    $user = User::factory()->create();

    $this->actingAs($user)->get($firstUrl)->assertStatus($firstStatus)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.user.id', $user->public_id)->etc());

    expect(Inertia::getShared())->toBe([]);

    $this->get('/__test/without-session')->assertStatus(503)
        ->assertDontSee($user->email)
        ->assertInertia(fn (AssertableInertia $page) => $page->component('errors/error-page')->missing('auth')->missing('flash'));
})->with([
    'after an error page' => ['/__test/http-error/403', 403],
    'after a normal page' => ['/dashboard', 200],
]);

test('an inertia request that loses the database gets the inertia error page, not a modal', function (int $driverCode): void {
    config(['app.debug' => false]);
    Route::middleware('web')->get('/__test/inertia-database-unavailable', static function () use ($driverCode): never {
        $exception = new PDOException('Private database details.');
        $exception->errorInfo = ['HY000', $driverCode, 'Private database details.'];

        throw new QueryException('mysql', 'select secret from items', [], $exception);
    });
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/__test/inertia-database-unavailable', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) Inertia::getVersion()])
        ->assertStatus(503)
        ->assertHeader('X-Inertia', 'true')
        ->assertHeader('Retry-After', '5')
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.status', 503)
        ->assertJsonPath('props.homeUrl', route('login'))
        ->assertJsonPath('props.buildId', app(AppBuildService::class)->current()['id'] ?? null)
        // The shared props read the database that just failed.
        ->assertJsonMissingPath('props.auth')
        ->assertDontSee('Private database details.')
        ->assertDontSee('select secret');
})->with(['gone away' => [2006], 'lost connection' => [2013]]);

test('an inertia request whose error page props fail too still gets an inertia page', function (): void {
    config(['app.debug' => false]);
    Route::middleware('web')->post('/__test/unhandled', static fn () => throw new LogicException('Private detail.'));
    Inertia::share('broken', static fn () => throw new LogicException('Second failure.'));

    $this->post('/__test/unhandled', [], ['X-Inertia' => 'true'])
        ->assertStatus(500)
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'errors/error-page')
        ->assertJsonPath('props.status', 500)
        ->assertDontSee('Private detail.')
        ->assertDontSee('Second failure.');
});

test('a json request that loses the database gets a json error', function (): void {
    Route::middleware('web')->get('/__test/json-database-unavailable', static function (): never {
        $exception = new PDOException('Private database details.');
        $exception->errorInfo = ['HY000', 2006, 'Private database details.'];

        throw $exception;
    });

    $this->actingAs(User::factory()->create())
        ->getJson('/__test/json-database-unavailable')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '5')
        ->assertJsonPath('error', 'request_failed')
        ->assertDontSee('Private database details.');
});

test('an expired session goes back with a toast instead of an error page', function (): void {
    Route::middleware('web')->post('/__test/http-error/{status}', fn (int $status) => abort($status));

    $this->actingAs(User::factory()->create())
        ->from('/dashboard')
        ->post('/__test/http-error/419', [], ['X-Inertia' => 'true'])
        ->assertStatus(303)
        ->assertRedirect('/dashboard')
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');
});
