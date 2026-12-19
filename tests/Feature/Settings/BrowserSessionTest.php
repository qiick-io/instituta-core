<?php

declare(strict_types=1);

use App\Actions\RevokeBrowserSessionAction;
use App\Actions\RevokeBrowserSessionsAction;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Models\User;
use App\Services\BrowserSessionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Access\StepUp\StepUpSessionService;
use Qiick\Access\StepUp\StepUpStateService;
use Qiick\Access\StepUp\StepUpStoreService;
use Spatie\Activitylog\Models\Activity;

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
function hasEndedConfirmations(User $user, string $sessionId): bool
{
    return app(StepUpStoreService::class)->write(
        (string) $user->getKey(),
        fn (StepUpStateService $state): bool => $state->get(StepUpSessionService::prefix($sessionId).'terminated') === true,
    );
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
    insertSessionRow($this->user, 'other-session-id', 'Firefox/130.0', time());

    $this->delete(route('sessions.destroy', hash('sha256', 'other-session-id')))
        ->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('id', 'other-session-id')->exists())->toBeFalse()
        ->and(hasEndedConfirmations($this->user, 'other-session-id'))->toBeTrue();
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
    insertSessionRow($this->user, 'other-session-a', 'Firefox/130.0', time());
    insertSessionRow($this->user, 'other-session-b', 'Chrome/130.0', time());
    $this->user->forceFill(['remember_token' => 'old-remember-token'])->save();

    $this->delete(route('sessions.destroy-others'))->assertRedirect(route('sessions.index'));

    expect(DB::table('sessions')->where('user_id', $this->user->getKey())->whereIn('id', ['other-session-a', 'other-session-b'])->exists())->toBeFalse()
        ->and($this->user->refresh()->remember_token)->not->toBe('old-remember-token')
        ->and(hasEndedConfirmations($this->user, 'other-session-a'))->toBeTrue()
        ->and(hasEndedConfirmations($this->user, 'other-session-b'))->toBeTrue();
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

test('a separate session connection keeps the browser signed in when its revocation is rolled back', function () {
    config(['database.connections.browser_sessions' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], 'session.connection' => 'browser_sessions']);
    Schema::connection('browser_sessions')->create('sessions', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('user_id')->nullable();
    });
    $sessions = DB::connection('browser_sessions')->table('sessions');
    $sessions->insert([['id' => 'one-browser', 'user_id' => $this->user->getKey()], ['id' => 'another-browser', 'user_id' => $this->user->getKey()]]);
    $revoke = function (bool $fails): void {
        DB::transaction(function () use ($fails): void {
            app(RevokeBrowserSessionAction::class)->execute($this->user, 'one-browser');
            app(RevokeBrowserSessionsAction::class)->execute($this->user, 'current-browser', $this->user);
            throw_if($fails, RuntimeException::class, 'The proof transaction failed after the revocation ran.');
        });
    };

    expect(fn () => $revoke(true))->toThrow(RuntimeException::class)
        ->and((clone $sessions)->count())->toBe(2);

    $revoke(false);
    expect((clone $sessions)->count())->toBe(0);
});
