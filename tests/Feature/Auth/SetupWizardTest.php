<?php

declare(strict_types=1);

use App\Actions\CreateFirstOwnerAction;
use App\Brain\Enums\RoleEnum;
use App\Data\FirstOwnerData;
use App\Enums\CompanyKindEnum;
use App\Models\ApiKey;
use App\Models\Company;
use App\Models\Organisation;
use App\Models\Setting;
use App\Models\User;
use App\Models\UserGroup;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\SetupTokenService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    Password::defaults(fn (): Password => Password::min(12)->mixedCase()->numbers());
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
});

it('prints a fragment-only link and renders setup without disclosing the token', function (): void {
    expect(Artisan::call('instituta:setup-link'))->toBe(0);
    $matched = preg_match('/^'.preg_quote(route('setup.show'), '/').'#token=([A-Za-z0-9]{48})$/m', Artisan::output(), $link);
    expect($matched)->toBe(1);
    $token = $link[1];

    $state = Setting::query()->where('group', 'setup')->firstOrFail()->value;
    expect($state['hash'])->toBe(hash('sha256', $token));

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup')->missing('setupToken'))
        ->assertDontSee($token);
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
    $this->assertDatabaseCount('users', 0);
});

it('rejects unusable setup tokens at both verification and submission', function (string $tokenState): void {
    $this->freezeTime();
    $tokens = app(SetupTokenService::class);
    $token = $tokens->issue();

    match ($tokenState) {
        'expired' => $this->travel(1)->hour(),
        'replaced' => $tokens->issue(),
        'wrong' => $token = str_repeat('z', 48),
        'missing' => $token = null,
    };

    $payload = ['setup_token' => $token];
    $this->postJson(route('setup.validate'), $payload)->assertForbidden();
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('organisations', 0);
})->with(['expired', 'replaced', 'wrong', 'missing']);

it('shares a rate limit between link checks and setup submissions', function (): void {
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('setup.validate'))->assertForbidden();
    }

    $this->postJson(route('setup.store'))->assertTooManyRequests();
});

it('shares the package password guidance and its minimum with the setup page', function (): void {
    app(SetupTokenService::class)->issue();

    // @qiick/password-input reads both top-level props under every new-password field.
    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/setup')
            ->where('passwordGuidance', __('access::passwords.guidance', ['min' => 15, 'max' => 128]))
            ->where('passwordMinLength', 15));
});

it('locks setup for an existing account including a soft-deleted account', function (bool $isDeleted): void {
    $token = app(SetupTokenService::class)->issue();
    User::factory()->create(['deleted_at' => $isDeleted ? now() : null]);

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('auth/setup-closed')
            ->missing('passwordRules')
            ->missing('setupToken'))
        ->assertDontSee($token);
    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertForbidden();
    $this->postJson(route('setup.store'), ['setup_token' => $token])->assertForbidden();
    $this->artisan('instituta:setup-link')->assertFailed();
})->with([false, true]);

it('keeps setup closed when a closure marker is all that remains', function (bool|array $closure): void {
    $tokens = app(SetupTokenService::class);
    $token = $tokens->issue();
    Setting::query()->where('group', 'setup')->sole()->update(['value' => $closure]);

    expect($tokens->isClosed())->toBeTrue()
        ->and($tokens->isValid($token))->toBeFalse()
        ->and($tokens->issue())->toBeNull()
        ->and($tokens->claimFromInstaller(fn () => throw new LogicException('Setup is closed.')))->toBeNull();
})->with([
    'legacy marker during upgrade' => [true],
    'current marker' => [['is_closed' => true]],
]);

it('checks the instance password policy and keeps the token out of flashed input', function (): void {
    $token = app(SetupTokenService::class)->issue();

    $this->from(route('setup.show'))
        ->post(route('setup.store'), [
            'setup_token' => $token,
            'organisation_name' => 'First Studio',
            'first_name' => 'Ada',
            'email' => 'owner@example.test',
            'password' => 'weak',
            'password_confirmation' => 'weak',
        ])
        ->assertRedirect(route('setup.show'))
        ->assertSessionHasErrors('password')
        ->assertSessionMissingInput('setup_token');

    $this->postJson(route('setup.validate'), ['setup_token' => $token])->assertNoContent();
});

it('creates and signs in the first owner, then permanently consumes the link', function (array $organisationInput, string $expectedName): void {
    config(['app.name' => 'Instance Studio']);
    $token = app(SetupTokenService::class)->issue();
    $payload = [
        'setup_token' => $token,
        ...$organisationInput,
        'first_name' => 'Ada',
        'last_name' => 'Owner',
        'email' => 'OWNER@example.test',
        'password' => 'A-random-Password42!',
        'password_confirmation' => 'A-random-Password42!',
    ];

    $this->post(route('setup.store'), $payload)->assertRedirect(route('dashboard'));

    $owner = User::query()->sole();
    $organisation = Organisation::query()->sole();
    $principal = $owner->principals()->sole();
    $this->assertAuthenticatedAs($owner);
    expect($owner->email)->toBe('owner@example.test')
        ->and($owner->email_verified_at)->not->toBeNull()
        ->and(Hash::check($payload['password'], $owner->password))->toBeTrue()
        ->and(app(EffectivePermissionResolverService::class)->isSuperAdmin($owner))->toBeTrue()
        ->and($organisation->name)->toBe($expectedName)
        ->and($organisation->slug)->toBe(Str::slug($expectedName))
        ->and(Company::query()->sole()->kind)->toBe(CompanyKindEnum::Own)
        ->and(Company::query()->sole()->name)->toBe($expectedName)
        ->and($principal->organisation_id)->toBe($organisation->id)
        ->and(brainGrantsFor($principal)->sole()->role)->toBe(RoleEnum::Owner)
        ->and(ApiKey::query()->exists())->toBeFalse()
        ->and(Setting::query()->where('group', 'setup')->sole()->value)->toBe(['is_closed' => true]);

    $this->get(route('setup.show'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('auth/setup-closed'));
    $this->postJson(route('setup.store'), $payload)->assertForbidden();
    $this->artisan('instituta:setup-link')->assertFailed();
    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseHas('sources', ['organisation_id' => $organisation->id, 'scope_type' => 'organisation', 'provider' => 'native']);
    $this->assertDatabaseHas('sources', ['organisation_id' => $organisation->id, 'company_id' => Company::query()->sole()->id, 'scope_type' => 'company', 'provider' => 'native']);
    $this->assertDatabaseHas('activity_log', ['event' => 'source.added', 'causer_id' => (string) $owner->id]);
    $bootstrap = Activity::query()->where('log_name', 'access')->where('event', 'group-membership')->sole();
    expect($bootstrap->properties->get('public_id'))->toBe(UserGroup::query()->where('is_instance', true)->sole()->public_id)
        ->and($bootstrap->properties->get('user_public_id'))->toBe($owner->public_id)
        ->and($bootstrap->properties->get('actor_kind'))->toBe('unattended');
})->with([
    'custom name' => [['organisation_name' => 'First Studio'], 'First Studio'],
    'blank name' => [['organisation_name' => ''], 'Instance Studio'],
    'whitespace name' => [['organisation_name' => '   '], 'Instance Studio'],
    'omitted name' => [[], 'Instance Studio'],
]);

it('excludes a second connection while a claim is provisioning the owner', function (): void {
    $databaseFile = tempnam(sys_get_temp_dir(), 'instituta-setup-');
    expect($databaseFile)->toBeString();
    $originalConnection = DB::getDefaultConnection();
    $connectionSettings = array_replace(config('database.connections.sqlite'), [
        'url' => null,
        'database' => $databaseFile,
        'busy_timeout' => 0,
    ]);
    config(['database.connections.setup_first' => $connectionSettings, 'database.connections.setup_second' => $connectionSettings]);

    try {
        DB::setDefaultConnection('setup_first');
        $this->artisan('migrate', ['--database' => 'setup_first', '--force' => true])->assertSuccessful();
        $tokens = app(SetupTokenService::class);
        $token = $tokens->issue();
        $action = app(CreateFirstOwnerAction::class);
        $firstOwner = new FirstOwnerData('First Studio', 'first-studio', 'First Studio', 'Ada', null, 'ada@example.test', 'A-random-Password42!');
        $secondOwner = new FirstOwnerData('Second Studio', 'second-studio', 'Second Studio', 'Chris', null, 'chris@example.test', 'A-random-Password43!');

        Event::listen('eloquent.creating: '.User::class, function () use ($tokens, $action, $secondOwner, $token): void {
            DB::setDefaultConnection('setup_second');

            try {
                expect($tokens->isValid($token))->toBeTrue();
                expect(fn () => $action->execute($secondOwner, $token))->toThrow(PDOException::class, 'database is locked');
            } finally {
                DB::setDefaultConnection('setup_first');
            }
        });

        expect($action->execute($firstOwner, $token)?->user->email)->toBe('ada@example.test');
        DB::setDefaultConnection('setup_second');
        expect($action->execute($secondOwner, $token))->toBeNull()
            ->and(User::query()->sole()->email)->toBe('ada@example.test')
            ->and(Organisation::query()->sole()->slug)->toBe('first-studio');
    } finally {
        DB::setDefaultConnection($originalConnection);
        DB::purge('setup_first');
        DB::purge('setup_second');
        unlink($databaseFile);
    }
});
