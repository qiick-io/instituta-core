<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireIdentityConfirmationMiddleware;
use App\Http\Middleware\RequireRecentIdentityMiddleware;
use App\Models\Role;
use App\Models\User;
use App\Services\StepUp\InstitutaStepUpService;
use App\Services\StepUp\StepUpActionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Routing\RedirectController;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use PragmaRX\Google2FA\Google2FA;
use Qiick\Access\StepUp\StepUpService;

const IDENTITY_PROOF = RequireIdentityConfirmationMiddleware::PROOF;

it('requires identity confirmation for client exports, erasure and source deletion', function (): void {
    foreach (['clients.export.erase', 'clients.export.store', 'clients.export.download', 'profile.export', 'instance.mail.update', 'repositories.destroy'] as $name) {
        expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain(RequireIdentityConfirmationMiddleware::class);
    }
});

/** Authenticated browser writes that deliberately run without identity confirmation. */
const UNCONFIRMED_BROWSER_WRITES = [
    'ai-settings.models.update', 'ai.chat', 'appearance.update',
    // Names of areas, like those of clients and products: no access or content changes.
    'areas.store', 'areas.update',
    'clients.products.store', 'clients.products.update',
    'clients.store', 'clients.update',
    'agent-lessons.update',
    // A recovery-code sign-in restores a factor here: confirmation is unavailable until it does.
    'identity-confirmation.begin-recovered-totp', 'identity-confirmation.complete-recovered-passkey',
    'identity-confirmation.complete-recovered-totp',
    'instance.localization.update', 'instance.sidebar.update', 'instance.update',
    // An ephemeral probe: the secret it carries is never stored.
    'integrations.git-credentials.test',
    'invitations.destroy', 'invitations.passkey.store', 'invitations.password',
    'locale.update', 'logout', 'notification-preferences.update', 'notifications.read', 'notifications.unread',
    // Fortify's confirmation endpoints, served by the shared verifier.
    'passkey.confirm', 'password.confirm.store',
    'passport.authorizations.deny',
    'phones.current', 'phones.destroy', 'phones.test',
    'repositories.sync',
    // Checks an action and stores nothing. POST keeps the description out of URLs.
    'resolved.check',
    'review.gaps.destroy',
    // Only stops a waiting set: nothing is applied.
    'review.decisions.cancel',
    // Collects a selection into a set. Confirming that set asks for the strong step-up.
    'review.decisions.store',
    'review.proposals.retry', 'review.proposals.store',
    // An upload is an ordinary native proposal: the scope's publishing rule decides, like the editor.
    'review.proposals.documents.store',
    // Renders the editor's text and stores nothing.
    'review.proposals.preview',
    'scope.update', 'verification.send',
];

beforeEach(function (): void {
    $this->withoutAutomaticIdentityConfirmation();
});

function profileDraft(string $email): array
{
    return ['first_name' => 'Updated', 'last_name' => 'Name', 'email' => $email, 'username' => 'updated', 'locale' => 'en', 'timezone' => 'UTC'];
}

it('classifies every authenticated browser write in the route table', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes());
    $isSignedInBrowserRoute = fn (RoutingRoute $route): bool => in_array('web', $route->gatherMiddleware(), true)
        && collect($route->gatherMiddleware())->contains(fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'auth'));

    $writes = $routes->filter(fn (RoutingRoute $route): bool => $isSignedInBrowserRoute($route)
        && array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== []
        && ! str_contains($route->getActionName(), class_basename(RedirectController::class)));
    $names = $writes->map(fn (RoutingRoute $route): ?string => $route->getName());

    expect($names->filter(fn (?string $name): bool => $name === null)->all())->toBe([])
        ->and($names->reject(fn (string $name): bool => in_array($name, StepUpActionService::PROTECTED, true))->values()->all())
        ->toEqualCanonicalizing(UNCONFIRMED_BROWSER_WRITES);

    // Secret reads are GET routes, so they are checked by name.
    $secretReads = $routes->filter(fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'two-factor.')
        && ! str_starts_with((string) $route->getName(), 'two-factor.login'))->map->getName();
    expect($secretReads->diff(StepUpActionService::PROTECTED)->all())->toBe([]);

    foreach ([RequireIdentityConfirmationMiddleware::class => StepUpActionService::PROTECTED, RequireRecentIdentityMiddleware::class => StepUpActionService::RECENT] as $middleware => $protected) {
        foreach ($protected as $name) {
            expect(Route::getRoutes()->getByName($name)?->gatherMiddleware())->toContain($middleware);
        }
    }
});

it('requires a method-bearing confirmation for security, sessions and the export at the five-minute boundary', function (): void {
    $this->freezeSecond();
    $this->signInForConfirmation(User::factory()->create());
    // Laravel's own password timestamp alone no longer opens a protected page.
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->getJson(route('sessions.index'))->assertStatus(423)->assertJsonPath('context', 'recent');
    $this->getJson(route('profile.export'))->assertStatus(423);

    $this->identityProof('recent');
    $this->get(route('security.edit'))->assertOk();
    $this->getJson(route('profile.export'))->assertStatus(423)->assertJsonPath('purpose', 'profile.export');
    $this->travel(299)->seconds();
    $this->get(route('sessions.index'))->assertOk();
    $this->travel(1)->seconds();
    $this->getJson(route('sessions.index'))->assertStatus(423);
});

it('clears private history when the verifier ends the browser session', function (bool $isInertia): void {
    $this->signInForConfirmation(User::factory()->create());

    for ($failure = 1; $failure <= 5; $failure++) {
        $attempt = $this->postJson(route('access.step-up.begin'), ['context' => 'recent', 'method' => 'password'])
            ->assertOk()->json('attempt');
        $response = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'incorrect'],
            $isInertia ? ['X-Inertia' => 'true'] : []);

        if ($failure < 5) {
            $response->assertUnprocessable();
        } elseif ($isInertia) {
            $response->assertRedirect(route('login'))->assertStatus(303);
        } else {
            $response->assertUnauthorized()->assertJsonPath('code', 'step_up_session_terminated');
        }
    }

    $this->assertGuest();
    $this->get(route('login'), [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ])->assertOk()->assertJsonPath('clearHistory', true);
})->with(['JSON' => false, 'Inertia' => true]);

it('binds a password-only proof to one email change and leaves other profile edits unprompted', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $url = route('profile.update');
    $draft = profileDraft('new@example.test');

    $this->patch($url, profileDraft($user->email))->assertRedirect(route('profile.edit'));
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');
    expect($user->fresh()->email)->toBe($user->email);
    $headers = [IDENTITY_PROOF => $this->identityProof($context)['proof']];

    $this->patchJson($url, profileDraft('different@example.test'), $headers)->assertStatus(423);
    $this->patch($url, $draft, $headers)->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe('new@example.test');
    $this->patchJson($url, profileDraft('third@example.test'), $headers)->assertStatus(423);
});

it('confirms although a request that started earlier writes its old session back', function (): void {
    $this->signInForConfirmation(User::factory()->create());
    $this->get(route('profile.edit'))->assertOk();
    $olderSession = session()->all();
    $context = $this->patchJson(route('profile.update'), profileDraft('new@example.test'))->assertStatus(423)->json('context');

    session()->flush();
    session()->put($olderSession);
    session()->save();

    expect($this->identityProof($context))->toHaveKey('proof');
});

it('lets only the same account confirm a pending action in another browser', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $url = route('profile.update');
    $draft = profileDraft('new@example.test');
    $context = $this->patchJson($url, $draft)->assertStatus(423)->json('context');

    session()->migrate();
    $this->withCookie(config('session.cookie'), session()->getId());
    $this->signInForConfirmation(User::factory()->create());
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();

    $this->signInForConfirmation($user);
    // A different serving process does not share the default in-memory cache.
    Cache::forgetDriver('array');
    $proof = $this->identityProof($context)['proof'];
    $this->patch($url, $draft, [IDENTITY_PROOF => $proof])->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe($draft['email']);
});

it('requires the typed account name and a matching proof to delete a password-only account', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $url = route('profile.destroy');

    $context = $this->deleteJson($url)->assertStatus(423)->assertJsonPath('typed_name', $user->name)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->json('attempt');
    $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password', 'typed_name' => 'Wrong name'])
        ->assertUnprocessable();
    $proof = $this->identityProof($context, credentials: ['password' => 'password', 'typed_name' => $user->name])['proof'];

    $this->delete($url, ['typed_name' => $user->name], [IDENTITY_PROOF => $proof])->assertRedirect('/');
    expect(User::withTrashed()->findOrFail($user->id)->trashed())->toBeTrue();
});

it('never offers a password alone to a passkey holder changing email, deleting the account or removing a passkey', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    $this->signInForConfirmation($user);

    $contexts = [
        $this->patchJson(route('profile.update'), profileDraft('other@example.test'))->assertStatus(423)->json('context'),
        $this->deleteJson(route('profile.destroy'))->assertStatus(423)->json('context'),
        $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)->json('context'),
    ];

    foreach ($contexts as $context) {
        $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertExactJson(['methods' => ['passkey']]);
        $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    }
});

it('orders passkey before authenticator code before password for an ordinary sensitive action', function (): void {
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_confirmed_at' => now(),
    ]);
    $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    $this->signInForConfirmation($user);

    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])
        ->assertOk()->assertExactJson(['methods' => ['passkey', 'totp', 'password']]);
});

it('denies protected pages, writes and confirmation itself during impersonation', function (): void {
    $this->signInForConfirmation(User::factory()->create());
    $this->withSession([InstitutaStepUpService::IMPERSONATOR_SESSION_KEY => User::factory()->create()->id]);

    $this->postJson(route('access.step-up.begin'), ['context' => 'recent'])->assertForbidden();
    $this->getJson(route('security.edit'))->assertForbidden();
    $this->patchJson(route('profile.update'), profileDraft('other@example.test'))->assertForbidden();
});

it('claims a saved recovery code once, only for the replacement passkey enrollment', function (): void {
    $user = User::factory()->create();
    $user->passkeys()->create(['name' => 'Lost', 'credential_id' => 'lost-passkey', 'credential' => []]);
    app(GenerateNewRecoveryCodes::class)($user);
    $code = $user->refresh()->recoveryCodes()[0];
    $this->signInForConfirmation($user);

    $context = $this->postJson(route('passkey.store'), ['name' => 'Replacement', 'replace_lost_passkey' => true])
        ->assertStatus(423)->json('context');
    $confirmation = $this->identityProof($context, 'recovery_code', ['code' => $code]);
    $next = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'recovery_code'])->json('attempt');

    $this->postJson(route('access.step-up.verify'), ['attempt' => $next, 'code' => $code])->assertUnprocessable();
    $this->getJson(route('security.edit'))->assertStatus(423);
    $this->deleteJson(route('profile.destroy'), headers: [IDENTITY_PROOF => $confirmation['proof']])->assertStatus(423);
    expect($user->fresh()->trashed())->toBeFalse();
});

it('requires a strong method when a passkey-holding admin edits their own account or another account’s credentials', function (bool $editsSelf, string $field): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $actor = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin);
    $target = $editsSelf ? $actor : assignOrganisationRole(User::factory()->create(), RoleEnum::Reader);
    $actor->passkeys()->create(['name' => 'Admin key', 'credential_id' => 'admin-key', 'credential' => []]);
    $this->signInForConfirmation($actor);

    $context = $this->putJson(route('users.update', $target), [$field => $field === 'email' ? 'changed@example.test' : 'different-long-password'])
        ->assertStatus(423)->json('context');

    $this->postJson(route('access.step-up.begin'), ['context' => $context])->assertOk()->assertExactJson(['methods' => ['passkey']]);
    $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'])->assertForbidden();
    expect($target->fresh()->email)->toBe($target->email)->and($target->fresh()->password)->toBe($target->password);
})->with([[true, 'email'], [true, 'password'], [false, 'email'], [false, 'password']]);

it('keeps working behind an HTTP Basic proxy while refusing bearer and API key callers', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $basic = ['Authorization' => 'Basic '.base64_encode('proxy:fixture')];
    $url = route('profile.update');
    $draft = profileDraft('basic@example.test');

    $this->patchJson($url, $draft, ['Authorization' => 'Bearer fixture'])->assertForbidden();
    $this->patchJson($url, $draft, [...$basic, 'X-Api-Key' => 'fixture'])->assertForbidden();

    $context = $this->patchJson($url, $draft, $basic)->assertStatus(423)->json('context');
    $attempt = $this->postJson(route('access.step-up.begin'), ['context' => $context, 'method' => 'password'], $basic)->assertOk()->json('attempt');
    $proof = $this->postJson(route('access.step-up.verify'), ['attempt' => $attempt, 'password' => 'password'], $basic)->assertOk()->json('proof');
    $this->patch($url, $draft, [...$basic, IDENTITY_PROOF => $proof])->assertRedirect(route('profile.edit'));
    expect($user->fresh()->email)->toBe('basic@example.test');
});

it('claims an authenticator code once across sign-in and confirmation', function (): void {
    $this->freezeSecond();
    $secret = 'JBSWY3DPEHPK3PXP';
    $user = User::factory()->create([
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->signInForConfirmation($user);
    $code = (new Google2FA)->oathTotp($secret, intdiv(now()->getTimestamp(), 30));

    $this->identityProof('recent', 'totp', ['code' => $code]);
    expect(app(StepUpService::class)->verifySignInTotp(request(), $user, $code))->toBeFalse();
});

it('refuses a password proof once a new passkey raises the account assurance floor', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $draft = profileDraft('new@example.test');
    $context = $this->patchJson(route('profile.update'), $draft)->assertStatus(423)->json('context');
    $proof = $this->identityProof($context)['proof'];

    $user->passkeys()->create(['name' => 'Security key', 'credential_id' => 'new-passkey', 'credential' => []]);
    $this->patchJson(route('profile.update'), $draft, [IDENTITY_PROOF => $proof])->assertStatus(423);
    expect($user->fresh()->email)->toBe($user->email);
});

it('keeps the Fortify password confirmation endpoint on the shared verifier', function (): void {
    $this->signInForConfirmation(User::factory()->create());

    $this->post(route('password.confirm.store'), ['password' => 'incorrect'])->assertSessionHasErrors('password');
    $this->getJson(route('sessions.index'))->assertStatus(423);
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect();
    $this->get(route('sessions.index'))->assertOk();
});

it('returns a later back redirect to the confirmed page, not to the confirmation page', function (): void {
    $this->signInForConfirmation(User::factory()->create());
    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))->assertOk();

    // The Inertia visit to the page itself is not tracked as the previous URL.
    $this->get(route('identity-confirmation.finish'), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertRedirect(route('security.edit'));

    expect(session()->previousUrl())->toBe(route('security.edit'));
});

it('asks for a proof to read authenticator setup secrets only once an enrollment exists', function (): void {
    $user = User::factory()->create();
    $this->signInForConfirmation($user);

    $this->getJson(route('two-factor.secret-key'))->assertNotFound();

    $user->forceFill(['two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP')])->save();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
});

it('lets one confirmation cover authenticator setup reads and confirm', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $this->freezeSecond();
    $user = User::factory()->create();
    $this->signInForConfirmation($user);

    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));

    $this->getJson(route('two-factor.qr-code'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonStructure(['svg']);
    $secret = $this->getJson(route('two-factor.secret-key'))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('secretKey');
    $this->from(route('security.edit'))->post(route('two-factor.confirm'), ['code' => (new Google2FA)->getCurrentOtp($secret)])
        ->assertRedirect(route('security.edit'));
    expect($user->refresh()->two_factor_confirmed_at)->not->toBeNull();

    // Confirm carries no proof of its own. Its Security redirect still loads once.
    $this->get(route('security.edit'))->assertOk();

    // After confirm the cover ends with the credential change. A later secret read asks again.
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('does not let another browser use an authenticator setup cover', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));

    $this->app['session.store']->setId(null);
    $this->signInForConfirmation($user);
    $this->getJson(route('two-factor.qr-code'))->assertStatus(423);
});

it('ends authenticator setup coverage when the pending secret changes', function (?string $replacementSecret, int $secretReadStatus): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $this->freezeSecond();
    $user = User::factory()->create();
    $this->signInForConfirmation($user);

    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));
    $this->getJson(route('two-factor.secret-key'))->assertOk();

    $user->forceFill([
        'two_factor_secret' => $replacementSecret === null ? null : Fortify::currentEncrypter()->encrypt($replacementSecret),
    ])->save();

    $this->getJson(route('two-factor.secret-key'))->assertStatus($secretReadStatus);
    $this->postJson(route('two-factor.confirm'), ['code' => '000000'])->assertStatus(423);
})->with([
    'replaced' => ['JBSWY3DPEHPK3PXP', 423],
    'cleared' => [null, 404],
]);

it('expires authenticator setup at the freshness boundary', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    Features::twoFactorAuthentication(['confirm' => true, 'confirmPassword' => true]);
    $this->freezeSecond();
    $this->signInForConfirmation(User::factory()->create());

    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));

    $this->travel(299)->seconds();
    $this->getJson(route('two-factor.secret-key'))->assertOk();
    $this->travel(1)->seconds();
    $this->getJson(route('two-factor.secret-key'))->assertStatus(423);
});

it('lets only the redirect of a factor change load Security, once, with its deferred props once', function (): void {
    $this->freezeSecond();
    $this->signInForConfirmation(User::factory()->create());

    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));

    $deferred = [
        'X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'settings/security',
        'X-Inertia-Partial-Data' => implode(',', RequireRecentIdentityMiddleware::DEFERRED_SHARED_PROPS),
    ];

    // An unrelated visit cannot take the allowance, and deferred props are not served before the page.
    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->get(route('security.edit'), $deferred)->assertStatus(423);

    // The browser follows the redirect with the headers of the request that carried the proof.
    $page = $this->get(route('security.edit'), $proof)->assertOk();
    expect($page->viewData('page')['deferredProps']['default'])->toEqualCanonicalizing(RequireRecentIdentityMiddleware::DEFERRED_SHARED_PROPS);
    $this->get(route('security.edit'), $deferred)->assertOk();

    // Neither claim can be repeated, and the page's own data is never part of it.
    $this->get(route('security.edit'), $proof)->assertRedirect(route('password.confirm'));
    $this->get(route('security.edit'), $deferred)->assertStatus(423);
    $this->get(route('security.edit'), [...$deferred, 'X-Inertia-Partial-Data' => 'passkeys'])->assertStatus(423);
});

it('does not let another browser, another account or a later moment use a factor change’s Security allowance', function (): void {
    $this->freezeSecond();
    $user = User::factory()->create();
    $this->signInForConfirmation($user);
    $context = $this->from(route('security.edit'))->postJson(route('two-factor.enable'))->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];
    $this->from(route('security.edit'))->post(route('two-factor.enable'), [], $proof)->assertRedirect(route('security.edit'));

    // Another browser of the same person cannot use it, and neither can another account.
    $this->app['session.store']->setId(null);
    $this->signInForConfirmation($user);
    $this->get(route('security.edit'), $proof)->assertRedirect(route('password.confirm'));
    $this->signInForConfirmation(User::factory()->create());
    $this->get(route('security.edit'), $proof)->assertRedirect(route('password.confirm'));

    $this->travel(RequireRecentIdentityMiddleware::SECURITY_CONTINUATION_SECONDS)->seconds();
    expect(Cache::get(RequireRecentIdentityMiddleware::SECURITY_CONTINUATION.':'.hash('sha256', $proof[IDENTITY_PROOF])))->toBeNull();
});

it('removes a passkey with a proof although confirming with it rewrote its stored counter', function (): void {
    $user = User::factory()->create();
    $passkey = $user->passkeys()->create(['name' => 'Work', 'credential_id' => 'work-passkey', 'credential' => []]);
    $this->signInForConfirmation($user);

    $context = $this->deleteJson(route('passkey.destroy', $passkey))->assertStatus(423)->json('context');
    $proof = $this->identityProofWithAuthenticator($context, $user)['proof'];
    // Laravel Passkeys writes the assertion counter and the last use on every verification.
    $passkey->forceFill(['credential' => ['counter' => 9], 'last_used_at' => now()])->save();

    $this->deleteJson(route('passkey.destroy', $passkey), [], [IDENTITY_PROOF => $proof])->assertSuccessful();
    expect($user->passkeys()->exists())->toBeFalse();
});

it('keeps the only passkey of an account that has no password', function (): void {
    $user = User::factory()->create(['password' => null]);
    $only = $user->passkeys()->create(['name' => 'Only', 'credential_id' => 'only-passkey', 'credential' => []]);

    expect(fn () => app(DeletePasskey::class)($user, $only))->toThrow(ValidationException::class)
        ->and($user->passkeys()->count())->toBe(1);

    $user->passkeys()->create(['name' => 'Spare', 'credential_id' => 'spare-passkey', 'credential' => []]);
    app(DeletePasskey::class)($user, $only);
    expect($user->passkeys()->pluck('name')->all())->toBe(['Spare']);
});

it('refuses a role assignment proof once the role it names grants something else', function (bool $isReplaced): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $actor = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin);
    $target = assignOrganisationRole(User::factory()->create(), RoleEnum::Reader);
    $this->signInForConfirmation($actor);
    $draft = ['roles' => [RoleEnum::Reader->value]];

    $context = $this->putJson(route('users.update', $target), $draft)->assertStatus(423)->json('context');
    $proof = [IDENTITY_PROOF => $this->identityProof($context)['proof']];

    $role = Role::query()->where('name', RoleEnum::Reader->value)->firstOrFail();
    if ($isReplaced) {
        // Another definition now answers to the confirmed name.
        $role->forceFill(['name' => 'former-reader'])->save();
        Role::query()->create(['name' => RoleEnum::Reader->value, 'guard_name' => 'web', 'organisation_id' => getPermissionsTeamId()]);
    } else {
        $role->givePermissionTo(PermissionEnum::CanManageGitCredentials->value);
    }

    $this->putJson(route('users.update', $target), $draft, $proof)->assertStatus(423);
})->with([[true], [false]]);

it('hands a confirmed personal data export back to the profile page for a native download', function (): void {
    $this->signInForConfirmation(User::factory()->create());

    $this->get(route('profile.export'))->assertRedirect(route('password.confirm'));
    $context = session(RequireIdentityConfirmationMiddleware::DOWNLOAD_CONTEXT.'.reference');
    $this->get(route('password.confirm'))->assertInertia(fn ($page) => $page->where('context', $context));
    $proof = $this->identityProof($context)['proof'];

    // The confirmation page continues with an Inertia visit, which cannot save a file.
    $this->get(route('identity-confirmation.finish'), ['X-Requested-With' => 'XMLHttpRequest', IDENTITY_PROOF => $proof])
        ->assertRedirect(route('profile.edit'))->assertSessionHas('status', ProfileController::EXPORT_READY);
    $this->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('status', ProfileController::EXPORT_READY));
    $this->get(route('profile.export'))->assertOk()->assertDownload();
    $this->getJson(route('profile.export'), [IDENTITY_PROOF => $proof])->assertStatus(423);
});
