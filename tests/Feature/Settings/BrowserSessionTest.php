<?php

declare(strict_types=1);

use App\Actions\RevokeBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use App\Services\BrowserSessionService;
use App\Services\StepUp\SessionConfirmationRevocationService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Access\StepUp\StepUpService;
use Spatie\Activitylog\Models\Activity;

const STEP_UP_ACCOUNT_STATE_TABLE = 'access_step_up_states';

/**
 * Insert a session row as the database session driver would.
 */
function insertSessionRow(User $user, string $sessionId, string $userAgent, int $lastActivity): void
{
    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '203.0.113.7',
        'user_agent' => $userAgent,
        'payload' => '',
        'last_activity' => $lastActivity,
    ]);
}

/** The revoked browser's confirmations are ended in the state the consumed proof was written to. */
function beginConfirmationFromBrowser(User $user, string $sessionId): int
{
    $session = clone session()->driver();
    $session->setId($sessionId);
    $session->put(Auth::guard('web')->getName(), $user->getKey());
    $request = Request::create('/identity-confirmation', 'POST', ['context' => 'recent']);
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn (): User => $user);

    return app(StepUpService::class)->begin($request)->status;
}

beforeEach(function () {
    config(['session.driver' => 'database']);

    $this->user = User::factory()->create();
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
});

test('the sessions page needs a recent identity confirmation', function () {
    // Laravel's password timestamp alone no longer opens the page.
    $this->withoutAutomaticIdentityConfirmation()->get(route('sessions.index'))
        ->assertRedirect(route('password.confirm'));
});

test('the sessions page lists the user browsers without raw session ids', function () {
    insertSessionRow($this->user, 'other-session-id', 'Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/130.0 Safari/537.36', time() - 60);
    insertSessionRow(User::factory()->create(), 'someone-else', 'Mozilla/5.0 (Macintosh) Firefox/130.0', time());

    $response = $this->get(route('sessions.index'))->assertOk();

    $response->assertInertia(fn ($page) => $page
        ->component('settings/sessions')
        // The browser that confirmed its identity is listed next to the other one.
        ->has('sessions', 2)
        ->where('sessions', fn ($sessions): bool => collect($sessions)->contains(fn (array $session): bool => $session['browser'] === 'Chrome'
            && $session['platform'] === 'Windows' && $session['ipAddress'] === '203.0.113.7'
            && $session['publicId'] === hash('sha256', 'other-session-id'))));

    expect($response->getContent())->not->toContain('other-session-id')
        ->and($response->getContent())->not->toContain('someone-else');
});

test('a user signs out one of their other browsers', function () {
    $otherBrowser = Str::random(40);
    insertSessionRow($this->user, $otherBrowser, 'Firefox/130.0', time());
    expect(beginConfirmationFromBrowser($this->user, $otherBrowser))->toBe(200);

    $this->delete(route('sessions.destroy', hash('sha256', $otherBrowser)))
        ->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('id', $otherBrowser)->exists())->toBeFalse()
        ->and(beginConfirmationFromBrowser($this->user, $otherBrowser))->toBe(403);
});

test('a signed-out browser cannot sign back in with its remember-me cookie', function () {
    $sessionCookie = config()->string('session.cookie');
    $currentSession = session()->getId();
    $rememberCookie = Auth::guard('web')->getRecallerName();

    Auth::forgetGuards();
    session()->flush();
    $signIn = $this->call('POST', route('login.store'), [
        'email' => $this->user->email,
        'password' => 'password',
        'remember' => true,
    ])->assertRedirect(route('dashboard', absolute: false))->assertCookie($rememberCookie);
    $otherSession = session()->getId();

    Auth::forgetGuards();
    session()->flush();
    $this->delete(route('sessions.destroy', hash('sha256', $otherSession)))
        ->assertRedirect(route('sessions.index'));
    $this->assertDatabaseMissing('sessions', ['id' => $otherSession]);

    Auth::forgetGuards();
    session()->flush();
    $this->call('GET', route('profile.edit'), cookies: [
        $sessionCookie => $signIn->getCookie($sessionCookie, decrypt: false)->getValue(),
        $rememberCookie => $signIn->getCookie($rememberCookie, decrypt: false)->getValue(),
    ])->assertRedirect(route('login'));
    $this->assertGuest('web');

    Auth::forgetGuards();
    session()->flush();
    $this->withCookie($sessionCookie, $currentSession)->get(route('profile.edit'))->assertOk();
    $this->assertAuthenticatedAs($this->user, 'web');
});

test('a user cannot sign out a browser of another user', function () {
    $otherUser = User::factory()->create();
    insertSessionRow($otherUser, 'foreign-session-id', 'Firefox/130.0', time());

    $this->delete(route('sessions.destroy', hash('sha256', 'foreign-session-id')))
        ->assertNotFound();

    expect(DB::table('sessions')->where('id', 'foreign-session-id')->exists())->toBeTrue();
});

test('deleting a user removes their database sessions', function () {
    $removedUser = User::factory()->create();
    insertSessionRow($removedUser, 'removed-user-session', 'Firefox/130.0', time());
    insertSessionRow($this->user, 'retained-user-session', 'Firefox/130.0', time());

    $removedUser->forceDelete();

    expect(DB::table('sessions')->where('id', 'removed-user-session')->exists())->toBeFalse()
        ->and(DB::table('sessions')->where('id', 'retained-user-session')->exists())->toBeTrue();
});

test('signing out all other browsers keeps the current one and cycles the remember token', function () {
    $firefox = Str::random(40);
    $chrome = Str::random(40);
    insertSessionRow($this->user, $firefox, 'Firefox/130.0', time());
    insertSessionRow($this->user, $chrome, 'Chrome/130.0', time());
    $this->user->forceFill(['remember_token' => 'old-remember-token'])->save();

    $this->delete(route('sessions.destroy-others'))->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->whereIn('id', [$firefox, $chrome])->exists())->toBeFalse()
        ->and($this->user->refresh()->remember_token)->not->toBe('old-remember-token')
        ->and(beginConfirmationFromBrowser($this->user, $firefox))->toBe(403)
        ->and(beginConfirmationFromBrowser($this->user, $chrome))->toBe(403);
});

test('the user agent is reduced to browser and platform', function (string $userAgent, string $browser, string $platform) {
    insertSessionRow($this->user, 'agent-session', $userAgent, time());

    // The signed-in test browser has its own row, so find the inserted one.
    $session = collect(app(BrowserSessionService::class)->sessionsFor($this->user, 'current'))
        ->firstWhere('publicId', hash('sha256', 'agent-session'));

    expect($session->browser)->toBe($browser)
        ->and($session->platform)->toBe($platform);
})->with([
    'edge on windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36 Edg/130.0', 'Edge', 'Windows'],
    'safari on iphone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile Safari/604.1', 'Safari', 'iOS'],
    'firefox on linux' => ['Mozilla/5.0 (X11; Linux x86_64; rv:130.0) Gecko/20100101 Firefox/130.0', 'Firefox', 'Linux'],
    'unknown' => ['curl/8.0', 'Unknown', 'Unknown'],
]);

test('a refused proof stays in the audit trail, on a browser revocation as on any other action', function (string $route) {
    $this->withoutAutomaticIdentityConfirmation()
        ->deleteJson(route($route), [], [RequireIdentityConfirmationMiddleware::PROOF => str_repeat('a', 64)])
        ->assertStatus(423);

    expect(Activity::query()->where('event', 'identity_confirmation')->get()
        ->where('properties.outcome', 'protected.proof_denied')->where('properties.purpose', $route)->count())->toBe(1);
})->with(['sessions.destroy-others', 'profile.destroy']);

test('a revocation deletes the session rows inside the transaction of its proof', function () {
    $previousRememberToken = Str::random(60);
    $this->user->forceFill(['remember_token' => $previousRememberToken])->save();
    insertSessionRow($this->user, 'one-browser', 'Firefox/130.0', time());
    insertSessionRow($this->user, 'another-browser', 'Chrome/130.0', time());
    $remaining = fn (): int => DB::table('sessions')->whereIn('id', ['one-browser', 'another-browser'])->count();
    $revoke = function (bool $fails) use ($remaining, $previousRememberToken): void {
        DB::transaction(function () use ($fails, $remaining, $previousRememberToken): void {
            app(RevokeBrowserSessionAction::class)->execute($this->user, 'one-browser');
            expect($this->user->refresh()->remember_token)->not->toBe($previousRememberToken);
            app(RevokeBrowserSessionsAction::class)->execute($this->user, 'current-browser', $this->user);
            // Nothing is left to do after the commit, so nothing can fail there with the proof spent.
            expect($remaining())->toBe(0);
            throw_if($fails, RuntimeException::class, 'The proof transaction failed after the revocation ran.');
        });
    };

    expect(fn () => $revoke(true))->toThrow(RuntimeException::class)
        ->and($remaining())->toBe(2)
        ->and($this->user->refresh()->remember_token)->toBe($previousRememberToken)
        ->and(Activity::query()->where('event', 'browser_sessions_revoked')->exists())->toBeFalse();

    $revoke(false);
    expect($remaining())->toBe(0);
});

test('session rows on another connection are neither listed nor revoked, and no proof is spent on them', function () {
    config(['database.connections.browser_sessions' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'session.connection' => 'browser_sessions']);
    Schema::connection('browser_sessions')->create('sessions', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('user_id')->nullable();
        $table->string('ip_address')->nullable();
        $table->text('user_agent')->nullable();
        $table->integer('last_activity')->default(0);
    });
    $sessions = DB::connection('browser_sessions')->table('sessions');
    $sessions->insert(['id' => 'one-browser', 'user_id' => $this->user->getKey()]);
    $this->user->forceFill(['remember_token' => 'kept-remember-token'])->save();
    $other = User::factory()->create();

    expect(app(BrowserSessionService::class)->isManageable())->toBeFalse()
        ->and(app(BrowserSessionService::class)->sessionsFor($this->user, 'current'))->toBe([])
        ->and($other->can('revokeSessions', $this->user))->toBeFalse();

    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->deleteJson(route('sessions.destroy-others'))->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];
    $this->deleteJson(route('sessions.destroy-others'), [], $proof)->assertStatus(503);

    expect((clone $sessions)->count())->toBe(1)
        ->and($this->user->refresh()->remember_token)->toBe('kept-remember-token')
        ->and(Activity::query()->where('event', 'browser_sessions_revoked')->exists())->toBeFalse();

    // The refusal rolled the proof back with everything else: it is still unspent.
    config(['session.connection' => null]);
    $this->deleteJson(route('sessions.destroy-others'), [], $proof)->assertRedirect(route('sessions.index'));
});

test('a browser whose session row is gone cannot use the proof it still holds', function () {
    $this->user->forceFill(['remember_token' => 'kept-remember-token'])->save();
    insertSessionRow($this->user, 'other-session-id', 'Firefox/130.0', time());
    $this->withoutAutomaticIdentityConfirmation();
    $context = $this->deleteJson(route('sessions.destroy-others'))->assertStatus(423)->json('context');
    $proof = [RequireIdentityConfirmationMiddleware::PROOF => $this->identityProof($context)['proof']];

    // Another browser signed this one out while its request was on the way.
    DB::table('sessions')->where('id', $this->app['session.store']->getId())->delete();

    $this->deleteJson(route('sessions.destroy-others'), [], $proof)->assertForbidden();
    expect(DB::table('sessions')->where('id', 'other-session-id')->exists())->toBeTrue()
        ->and($this->user->refresh()->remember_token)->toBe('kept-remember-token');
});

test('a revocation takes the account’s confirmation lock before it touches the session rows', function (string $route) {
    $target = User::factory()->create();
    $targetBrowser = Str::random(40);
    insertSessionRow($target, $targetBrowser, 'Firefox/130.0', time());
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    // As on the routes that revoke a browser: the confirmations are ended after the proof.
    app(SessionConfirmationRevocationService::class)->afterProof(fn () => $route === 'one browser'
        ? app(RevokeBrowserSessionAction::class)->execute($target, $targetBrowser)
        : app(RevokeBrowserSessionsAction::class)->execute($target, null, $this->user));

    // Every protected request of that account takes the same two locks in this order.
    $lock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, STEP_UP_ACCOUNT_STATE_TABLE));
    $delete = collect($statements)->search(fn (string $sql): bool => str_starts_with($sql, 'delete from "sessions"'));
    $this->actingAs($target);
    expect($lock)->toBeInt()->and($delete)->toBeInt()->and($lock)->toBeLessThan($delete)
        ->and(DB::table('sessions')->where('id', $targetBrowser)->exists())->toBeFalse()
        ->and(beginConfirmationFromBrowser($target, $targetBrowser))->toBe(403);
})->with(['one browser', 'all browsers']);
