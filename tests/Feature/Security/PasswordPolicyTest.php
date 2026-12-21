<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\ProvisionFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\CreateSuperAdminSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Features;
use Qiick\Outbound\Contracts\HostResolverContract;
use Qiick\Outbound\Ssrf\RemoteUrlGuard;
use Qiick\Outbound\Testing\FakeHostResolver;

/**
 * Instituta registers the qiick/laravel-access password rule (NIST SP 800-63B-4) with its own
 * breach-check setting, routes every password writer through it, and stores Argon2id. The
 * rule's details (blocklist, length in characters, HIBP request) are the package's tests.
 */
function passesPasswordDefaults(string $password): bool
{
    return validator(['password' => $password], ['password' => Password::defaults()])->passes();
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('uses the strong 15-character policy in every environment with the breach check off', function (): void {
    app()->detectEnvironment(fn (): string => 'local');

    expect(app(SettingsRepositoryService::class)->isPasswordRejectCompromised())->toBeFalse()
        ->and(passesPasswordDefaults('lantern-meadow'))->toBeFalse()
        ->and(passesPasswordDefaults('lantern-meadows'))->toBeTrue()
        ->and(passesPasswordDefaults('1q2w3e4r5t6y7u8i'))->toBeFalse();

    Http::assertNothingSent();
});

it('checks Have I Been Pwned only when the instance setting is on', function (): void {
    $password = 'lantern-meadows-river';
    $hash = strtoupper(sha1($password));
    app()->instance(HostResolverContract::class, new FakeHostResolver(['api.pwnedpasswords.com' => ['93.184.215.14']]));
    app()->forgetInstance(RemoteUrlGuard::class);
    Http::fake(function (Request $request, array $options) use ($hash) {
        expect($request->url())->toBe('https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5))
            ->and($options['curl'][CURLOPT_CONNECT_TO])->toBe(['::93.184.215.14:443']);

        return Http::response(substr($hash, 5).':42');
    });

    app(SettingsRepositoryService::class)->save(['password_reject_compromised' => true]);

    expect(passesPasswordDefaults($password))->toBeFalse();
    Http::assertSentCount(1);
});

it('applies the policy when a person changes their password', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'lantern-meadow',
        'password_confirmation' => 'lantern-meadow',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});

it('applies the policy when an administrator creates a user and stores Argon2id', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->create());
    $payload = [
        'first_name' => 'Grace',
        'email' => 'grace@example.com',
        'roles' => [RoleEnum::SuperAdmin->value],
        'is_active' => true,
    ];

    $this->actingAs($admin)->post(route('users.store'), [...$payload, 'password' => 'lantern-meadow'])
        ->assertSessionHasErrors('password');
    $this->actingAs($admin)->post(route('users.store'), [...$payload, 'password' => Hash::make('lantern-meadows')])
        ->assertSessionHasErrors('password');
    $this->actingAs($admin)->post(route('users.store'), [...$payload, 'password' => 'lantern-meadows'])
        ->assertSessionHasNoErrors();

    $stored = User::query()->where('email', 'grace@example.com')->sole()->password;
    expect(password_get_info($stored)['algoName'])->toBe('argon2id')
        ->and(Hash::check('lantern-meadows', $stored))->toBeTrue();
});

it('validates passwords set outside a form request', function (Closure $write): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $usersBefore = User::query()->count();

    expect(fn () => DB::transaction(fn () => $write('lantern-meadow')))->toThrow(ValidationException::class)
        ->and(User::query()->count())->toBe($usersBefore);
})->with([
    'console and MCP user creation' => [fn (string $password) => app(CreateUserAction::class)
        ->execute('Grace', null, null, 'grace@example.com', $password, [RoleEnum::SuperAdmin->value])],
    'first owner provisioning' => [fn (string $password) => app(ProvisionFirstOwnerAction::class)
        ->execute(new FirstOwnerData('Acme', 'acme', 'Acme', 'Grace', null, 'grace@example.com', $password))],
]);

it('moves a legacy bcrypt hash to Argon2id at the next password sign-in', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy-password', PASSWORD_BCRYPT)]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'legacy-password']);

    $this->assertAuthenticatedAs($user);
    $stored = $user->refresh()->password;
    expect(password_get_info($stored)['algoName'])->toBe('argon2id')
        ->and(Hash::check('legacy-password', $stored))->toBeTrue();
});

it('refuses a legacy bcrypt match on 72 bytes or more', function (): void {
    $password = str_repeat('a', 72);
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash($password, PASSWORD_BCRYPT)]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => $password.'-anything']);

    $this->assertGuest();
});

it('moves a legacy bcrypt hash to Argon2id before the two-factor challenge', function (): void {
    $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());
    $user = User::factory()->withTwoFactor()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy-password', PASSWORD_BCRYPT)]);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'legacy-password'])
        ->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
    $stored = $user->refresh()->password;
    expect(password_get_info($stored)['algoName'])->toBe('argon2id')
        ->and(Hash::check('legacy-password', $stored))->toBeTrue();
});

it('never overwrites a password reset committed during a legacy sign-in', function (): void {
    $user = User::factory()->create();
    DB::table('users')->where('id', $user->id)->update(['password' => password_hash('legacy-password', PASSWORD_BCRYPT)]);
    $resetHash = Hash::make('lantern-meadows-reset');
    $isReset = false;

    // The reset commits right after the sign-in has read the old hash.
    DB::listen(function (QueryExecuted $query) use ($user, $resetHash, &$isReset): void {
        if (! $isReset && str_starts_with($query->sql, 'select * from "users" where "email"')) {
            $isReset = true;
            DB::table('users')->where('id', $user->id)->update(['password' => $resetHash]);
        }
    });

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'legacy-password']);

    $this->assertGuest();
    expect($isReset)->toBeTrue()
        ->and($user->refresh()->password)->toBe($resetHash);
});

it('stores an explicit Argon2id hash on a password reset', function (): void {
    $user = User::factory()->create();

    app(ResetUserPassword::class)->reset($user, ['password' => 'lantern-meadows', 'password_confirmation' => 'lantern-meadows']);

    $stored = $user->refresh()->password;
    expect(password_get_info($stored)['algoName'])->toBe('argon2id')
        ->and(Hash::check('lantern-meadows', $stored))->toBeTrue();

    expect(fn () => app(ResetUserPassword::class)->reset($user, ['password' => 'lantern-meadow', 'password_confirmation' => 'lantern-meadow']))
        ->toThrow(ValidationException::class);
});

it('refuses the product words and the current Application Name, and accepts a passphrase that only contains one', function (): void {
    expect(passesPasswordDefaults('InStItUtA-2026-2027'))->toBeFalse()
        ->and(passesPasswordDefaults('QIICK-2026-2027-!!'))->toBeFalse()
        ->and(passesPasswordDefaults('Instituta2026!harbour'))->toBeTrue()
        ->and(passesPasswordDefaults('harbour_lights_2026'))->toBeTrue();

    app(SettingsRepositoryService::class)->save(['app_name' => 'Harbour Lights']);

    expect(passesPasswordDefaults('harbour_lights_2026'))->toBeFalse();
});

it('checks the new account\'s words when an administrator creates a user, never the administrator\'s', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = grantInstanceSuperAdmin(User::factory()->create(['first_name' => 'Margaret', 'last_name' => 'Hamilton']));
    $payload = [
        'first_name' => 'Grace',
        'last_name' => 'Hopper',
        'email' => 'grace@example.com',
        'roles' => [RoleEnum::SuperAdmin->value],
        'is_active' => true,
    ];

    $this->actingAs($admin)->post(route('users.store'), [...$payload, 'password' => 'Grace-Hopper-1906!'])
        ->assertSessionHasErrors(['password' => __('access::passwords.context_specific')]);
    $this->actingAs($admin)->post(route('users.store'), [...$payload, 'password' => 'Margaret-Hamilton-1936'])
        ->assertSessionHasNoErrors();
});

it('checks the password owner in writers outside a form request', function (Closure $write): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    expect(fn () => DB::transaction(fn () => $write('Harbourmaster-2026!')))
        ->toThrow(ValidationException::class, __('access::passwords.context_specific'));
})->with([
    'a reset, for the account the broker resolved' => [fn (string $password) => app(ResetUserPassword::class)
        ->reset(User::factory()->create(['first_name' => 'Harbourmaster']), ['password' => $password, 'password_confirmation' => $password])],
    'console and MCP user creation' => [fn (string $password) => app(CreateUserAction::class)
        ->execute('Harbourmaster', null, null, 'grace@example.com', $password, [RoleEnum::SuperAdmin->value])],
    'first owner provisioning' => [fn (string $password) => app(ProvisionFirstOwnerAction::class)
        ->execute(new FirstOwnerData('Acme', 'acme', 'Acme', 'Harbourmaster', null, 'grace@example.com', $password))],
]);

it('skips the initial super admin whose password is built from its own name', function (): void {
    config(['super_admin.first_name' => 'Harbourmaster', 'super_admin.password' => 'Harbourmaster-2026!']);

    $this->seed([PermissionSeeder::class, RoleSeeder::class, CreateSuperAdminSeeder::class]);

    expect(User::query()->where('email', config('super_admin.email'))->exists())->toBeFalse();
});

it('answers a validation error, not 500, when a name used for the password words is not a string', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))->post(route('users.store'), [
        'first_name' => 'Grace',
        'last_name' => ['Hopper'],
        'email' => ['grace@example.com'],
        'roles' => [RoleEnum::SuperAdmin->value],
        'password' => 'lantern-meadows',
    ])->assertSessionHasErrors(['last_name', 'email']);
});
