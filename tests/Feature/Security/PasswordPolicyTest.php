<?php

declare(strict_types=1);

use App\Actions\CreateUserAction;
use App\Actions\ProvisionFirstOwnerAction;
use App\Data\FirstOwnerData;
use App\Enums\RoleEnum;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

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
    Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5).':42')]);

    app(SettingsRepositoryService::class)->save(['password_reject_compromised' => true]);

    expect(passesPasswordDefaults($password))->toBeFalse();
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5)));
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
