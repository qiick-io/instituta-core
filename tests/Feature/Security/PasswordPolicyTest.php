<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\SettingsRepositoryService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rules\Password;

/**
 * The instance password rule (`Password::defaults()`) follows NIST SP 800-63B-4 §3.1.1.2:
 * a length minimum, no composition rules, a local blocklist, bcrypt's 72-byte ceiling, and the
 * Have I Been Pwned range check only when an admin turns it on.
 */
function passesPasswordDefaults(string $password): bool
{
    return validator(['password' => $password], ['password' => Password::defaults()])->passes();
}

function usePasswordSettings(array $values): void
{
    app(SettingsRepositoryService::class)->save($values);
}

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('defaults to the 15-character policy in production with the breach check off', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    expect(app(SettingsRepositoryService::class)->defaults())
        ->toMatchArray(['password_policy' => 'strong', 'password_reject_compromised' => false]);
});

it('rejects 14 characters and accepts 15 under the strong policy, without composition rules', function (): void {
    usePasswordSettings(['password_policy' => 'strong']);

    expect(passesPasswordDefaults('lantern-meadow'))->toBeFalse()
        ->and(passesPasswordDefaults('lantern-meadows'))->toBeTrue()
        ->and(passesPasswordDefaults('lanternmeadowss'))->toBeTrue();

    Http::assertNothingSent();
});

it('counts the minimum in characters, not bytes', function (): void {
    usePasswordSettings(['password_policy' => 'strong']);

    expect(passesPasswordDefaults(str_repeat('é', 14)))->toBeFalse()
        ->and(passesPasswordDefaults(str_repeat('é', 15)))->toBeTrue();
});

it('rejects a blocklisted password in any case, under every policy', function (string $policy): void {
    usePasswordSettings(['password_policy' => $policy]);

    expect(passesPasswordDefaults('1q2w3e4r5t6y7u8i'))->toBeFalse()
        ->and(passesPasswordDefaults('1Q2W3E4R5T6Y7U8I'))->toBeFalse();
})->with(SettingsRepositoryService::PASSWORD_POLICIES);

it('rejects a password longer than the 72 bytes bcrypt reads', function (): void {
    usePasswordSettings(['password_policy' => 'strong']);

    expect(passesPasswordDefaults(str_repeat('a', 64).'-meadows'))->toBeTrue()
        ->and(passesPasswordDefaults(str_repeat('a', 65).'-meadows'))->toBeFalse()
        // 37 characters, 74 bytes: refused on bytes, not characters.
        ->and(passesPasswordDefaults(str_repeat('é', 37)))->toBeFalse();
});

it('checks Have I Been Pwned with a padded range request only when the setting is on', function (): void {
    $password = 'lantern-meadows-river';
    $hash = strtoupper(sha1($password));
    Http::fake(['api.pwnedpasswords.com/*' => Http::response(substr($hash, 5).":42\r\n0000000000000000000000000000000000A:0")]);

    usePasswordSettings(['password_policy' => 'strong', 'password_reject_compromised' => true]);

    expect(passesPasswordDefaults($password))->toBeFalse();

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($hash, 0, 5)
        && $request->hasHeader('Add-Padding', 'true'));
});

it('accepts the password when Have I Been Pwned cannot be reached', function (): void {
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 503)]);

    usePasswordSettings(['password_policy' => 'strong', 'password_reject_compromised' => true]);

    expect(passesPasswordDefaults('lantern-meadows-river'))->toBeTrue();
});

it('applies the policy when a person changes their password', function (): void {
    usePasswordSettings(['password_policy' => 'strong']);
    $user = User::factory()->create();

    $this->actingAs($user)->from(route('security.edit'))->put(route('user-password.update'), [
        'current_password' => 'password',
        'password' => 'lantern-meadow',
        'password_confirmation' => 'lantern-meadow',
    ])->assertSessionHasErrors('password');

    expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
});
