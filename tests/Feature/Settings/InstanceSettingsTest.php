<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\ThemePresetEnum;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use App\Services\ThemePresetService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

function instanceSettingsSuperAdmin(): User
{
    return grantInstanceSuperAdmin(User::factory()->create());
}

/**
 * @return array<string, mixed>
 */
function generalSettingsPayload(array $overrides = []): array
{
    return [
        'app_name' => 'Acme Brain',
        'description' => 'Company brain for Acme.',
        'report_bug_url' => 'https://example.com/bugs/new',
        'activity_retention_days' => 365,
        'activity_keep_latest' => 2000,
        'activity_max_rows' => 25000,
        ...$overrides,
    ];
}

/**
 * @return array<string, mixed>
 */
function securitySettingsPayload(array $overrides = []): array
{
    return [
        'login_max_attempts' => 3,
        'login_lockout_threshold' => 5,
        'login_lockout_minutes' => 15,
        'two_factor_required' => '0',
        'password_reject_compromised' => '1',
        'ingest_denylist' => "Acme\n globex, Initech\n",
        ...$overrides,
    ];
}

dataset('instance settings pages', [
    'general' => ['instance.edit', 'settings/general'],
    'localization' => ['instance.localization.edit', 'settings/localization'],
    'authentication & security' => ['instance.security.edit', 'settings/authentication-security'],
]);

dataset('instance settings writes', [
    'general' => 'instance.update',
    'localization' => 'instance.localization.update',
    'authentication & security' => 'instance.security.update',
    'appearance' => 'appearance.update',
]);

it('renames the owner organisation from instance settings', function (): void {
    $owner = instanceSettingsSuperAdmin();
    $organisation = Organisation::factory()->create(['name' => 'First Studio']);
    $otherOrganisation = Organisation::factory()->create(['name' => 'Other Studio']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, BrainRoleEnum::Owner);

    $this->actingAs($owner)->get(route('instance.edit'))
        ->assertInertia(fn (Assert $page) => $page->where('organisationName', 'First Studio'));
    $this->put(route('instance.update'), generalSettingsPayload(['organisation_name' => 'Renamed Studio']))
        ->assertRedirect(route('instance.edit'));
    $this->put(route('instance.update'), generalSettingsPayload())
        ->assertRedirect(route('instance.edit'));

    expect($organisation->refresh()->name)->toBe('Renamed Studio')
        ->and($otherOrganisation->refresh()->name)->toBe('Other Studio');
});

it('shows every instance settings page to the instance super-admin', function (string $route, string $component): void {
    $this->actingAs(instanceSettingsSuperAdmin())->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with('instance settings pages');

it('shows appearance with theme presets to the instance super-admin', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())->get(route('appearance.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/appearance')
            ->where('auth.canManageSettings', true)
            ->where('appearance.theme_preset', 'salvia')
            ->has('appearance.theme_presets', count(ThemePresetEnum::cases())));
});

it('offers only Salvia and the generic presets, never a sibling product colour', function (): void {
    $catalog = app(ThemePresetService::class)->catalog();

    expect(array_column($catalog, 'slug'))->toBe(['salvia', 'indaco', 'ametista', 'robbia', 'ardesia'])
        ->and(array_column($catalog, 'swatchLight'))->not->toContain('#0E7C86', '#1375A7');
});

it('names every preset with a translation key filled in every locale', function (): void {
    $catalog = app(ThemePresetService::class)->catalog();

    foreach (['en', 'it', 'de'] as $locale) {
        $translations = json_decode((string) file_get_contents(resource_path("js/locales/{$locale}.json")), true);

        foreach ($catalog as $preset) {
            expect($preset['name'])->toStartWith('settings.appearance.themePreset')
                ->and(data_get($translations, $preset['name']))->toBeString()->not->toBeEmpty();
        }
    }
});

it('keeps the colour values of the renamed presets', function (string $slug, string $primaryLight, string $primaryDark): void {
    $themeCss = app(ThemePresetService::class)->resolve($slug, null, null);

    expect($themeCss['themePreset'])->toBe($slug)
        ->and($themeCss['light']['primary'])->toBe($primaryLight)
        ->and($themeCss['dark']['primary'])->toBe($primaryDark);
})->with([
    'indaco (was indigo)' => ['indaco', '#6259C7', '#B1B7FF'],
    'ametista (was violet)' => ['ametista', '#7E4BC0', '#C7ADFE'],
    'robbia (was rose)' => ['robbia', '#AF3774', '#F79FC1'],
    'ardesia (was slate)' => ['ardesia', '#48586D', '#B1BFD1'],
]);

it('falls back to Salvia for a removed sibling preset', function (string $removedSlug): void {
    expect(app(ThemePresetService::class)->resolve($removedSlug, null, null)['themePreset'])->toBe('salvia');

    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('appearance.update'), [
            'theme_preset' => $removedSlug,
            'project_color' => '',
            'project_color_dark' => '',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasErrors(['theme_preset']);
})->with(['teal', 'blue']);

it('redirects personal appearance bookmarks to Profile for organisation roles', function (RoleEnum $role): void {
    $user = assignOrganisationRole(User::factory()->create(), $role);

    $this->actingAs($user)->get(route('appearance.edit'))
        ->assertRedirect(route('profile.edit').'#appearance');

    $this->get(route('profile.edit'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('settings/profile')
            ->where('auth.canManageSettings', false)
            ->missing('appearance'));
})->with([RoleEnum::Admin, RoleEnum::Reader]);

it('keeps every instance settings page from organisation roles', function (string $route, string $component, RoleEnum $role): void {
    $user = assignOrganisationRole(User::factory()->create(), $role);

    $this->actingAs($user)->get(route($route))->assertForbidden();
})->with('instance settings pages')->with([RoleEnum::Admin, RoleEnum::Reader]);

it('keeps every instance settings write from organisation roles', function (string $route, RoleEnum $role): void {
    $payload = [...generalSettingsPayload(), ...securitySettingsPayload(), 'default_language' => 'de', 'default_appearance' => 'dark'];

    $this->actingAs(assignOrganisationRole(User::factory()->create(), $role))
        ->put(route($route), $payload)->assertForbidden();
    $this->putJson(route($route), $payload)->assertForbidden();

    expect(Setting::query()->count())->toBe(0);
})->with('instance settings writes')->with([RoleEnum::Admin, RoleEnum::Reader]);

it('requires instance authority for JSON writes even with a legacy settings permission', function (): void {
    Role::findByName(RoleEnum::Admin->value)->givePermissionTo(PermissionEnum::CanManageSettings->value);
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin);
    app(SettingsRepositoryService::class)->save(['app_name' => 'Existing instance']);

    $this->actingAs($admin)->putJson(route('instance.update'), generalSettingsPayload())->assertForbidden();
    $this->get(route('appearance.edit'))
        ->assertRedirect(route('profile.edit').'#appearance');
    $this->get(route('profile.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('auth.canManageSettings', false)
            ->missing('appearance'));

    expect(app(SettingsRepositoryService::class)->appName())->toBe('Existing instance');
});

it('sends guests to the login page', function (string $route): void {
    $this->get(route($route))->assertRedirect(route('login'));
})->with('instance settings pages');

it('shows the defaults until a value is saved', function (): void {
    $manager = instanceSettingsSuperAdmin();

    $this->actingAs($manager)->get(route('instance.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('instance.app_name', null)
            ->where('instance.description', null)
            ->where('instance.report_bug_url', null));

    $this->actingAs($manager)->get(route('instance.security.edit'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('instance.login_max_attempts', 5)
            ->where('instance.two_factor_required', false)
            ->where('instance.password_reject_compromised', false));
});

it('denies an inactive super-admin an instance settings write and ends the session', function (): void {
    $user = instanceSettingsSuperAdmin();
    $user->update(['is_active' => false]);

    $this->actingAs($user)->putJson(route('instance.update'), generalSettingsPayload())->assertForbidden();
    $this->assertGuest();
});

it('saves the general settings and the app uses them', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.update'), generalSettingsPayload())
        ->assertRedirect(route('instance.edit'))
        ->assertInertiaFlashMissing('toast');

    $settings = app(SettingsRepositoryService::class);

    expect($settings->appName())->toBe('Acme Brain')
        ->and($settings->reportBugUrl())->toBe('https://example.com/bugs/new')
        ->and($settings->all()['description'])->toBe('Company brain for Acme.');

    $this->get(route('dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('name', 'Acme Brain')
        ->where('instanceSettings.reportBugUrl', 'https://example.com/bugs/new'));
});

it('validates the general settings', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.update'), generalSettingsPayload([
            'app_name' => str_repeat('a', 101),
            'description' => str_repeat('a', 1001),
            'report_bug_url' => 'not a url',
        ]))
        ->assertSessionHasErrors(['app_name', 'description', 'report_bug_url']);
});

it('refuses activity retention outside the package limits', function (array $values, string $field): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.update'), generalSettingsPayload($values))
        ->assertSessionHasErrors([$field]);

    expect(Setting::query()->where('key', $field)->exists())->toBeFalse();
})->with([
    'age below the minimum' => [['activity_retention_days' => 364], 'activity_retention_days'],
    'age above the maximum' => [['activity_retention_days' => 365001], 'activity_retention_days'],
    'negative newest entries' => [['activity_keep_latest' => -1], 'activity_keep_latest'],
    'missing newest entries' => [['activity_keep_latest' => ''], 'activity_keep_latest'],
    'zero entry limit' => [['activity_max_rows' => 0], 'activity_max_rows'],
    'text entry limit' => [['activity_max_rows' => 'many'], 'activity_max_rows'],
]);

it('saves activity retention and audits the old and new values', function (): void {
    $admin = instanceSettingsSuperAdmin();

    $this->actingAs($admin)
        ->put(route('instance.update'), generalSettingsPayload(['activity_keep_latest' => 0, 'activity_max_rows' => '']))
        ->assertRedirect(route('instance.edit'))
        ->assertSessionHasNoErrors();

    expect(app(SettingsRepositoryService::class)->activityRetention())->toBe([
        'activity_retention_days' => 365, 'activity_keep_latest' => 0, 'activity_max_rows' => null,
    ]);

    $activity = Activity::query()->where('event', 'settings_updated')->sole();
    expect($activity->causer?->is($admin))->toBeTrue()
        ->and($activity->properties['changes'])->toEqual([
            'activity_keep_latest' => ['from' => 2000, 'to' => 0],
            'activity_max_rows' => ['from' => 25000, 'to' => null],
        ]);
});

it('saves the authentication and security settings and the app uses them', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload())
        ->assertRedirect(route('instance.security.edit'))
        ->assertInertiaFlashMissing('toast');

    $settings = app(SettingsRepositoryService::class);

    expect($settings->isPasswordRejectCompromised())->toBeTrue()
        ->and($settings->loginMaxAttempts())->toBe(3)
        ->and($settings->isTwoFactorRequired())->toBeFalse()
        ->and($settings->ingestDenylist())->toBe(['acme', 'globex', 'initech']);
});

it('audits a denylist change with the saved keys but never the tokens', function (): void {
    $admin = instanceSettingsSuperAdmin();

    $this->actingAs($admin)
        ->put(route('instance.security.update'), securitySettingsPayload())
        ->assertRedirect(route('instance.security.edit'));

    $activity = Activity::query()->where('event', 'settings_updated')->sole();

    expect($activity->causer?->is($admin))->toBeTrue()
        ->and($activity->properties['section'])->toBe('security')
        ->and($activity->properties['keys'])->toContain(SettingsRepositoryService::INGEST_DENYLIST)
        ->and(Activity::query()->get()->toJson())->not->toContain('globex');
});

it('clears the denylist when the field is saved empty', function (): void {
    setIngestDenylist(['acme']);

    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload(['ingest_denylist' => '']))
        ->assertRedirect(route('instance.security.edit'));

    expect(app(SettingsRepositoryService::class)->ingestDenylist())->toBe([]);
});

it('refuses a denylist that is not a string or is too long', function (mixed $denylist): void {
    setIngestDenylist(['acme']);

    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload(['ingest_denylist' => $denylist]))
        ->assertSessionHasErrors(['ingest_denylist']);

    expect(app(SettingsRepositoryService::class)->ingestDenylist())->toBe(['acme']);
})->with([
    'array' => [['acme', 'globex']],
    'too long' => [str_repeat('a', 10001)],
]);

it('validates the authentication and security settings', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload([
            'password_reject_compromised' => 'maybe',
            'login_max_attempts' => 0,
            'login_lockout_threshold' => 0,
            'login_lockout_minutes' => 0,
            'two_factor_required' => 'maybe',
        ]))
        ->assertSessionHasErrors([
            'password_reject_compromised',
            'login_max_attempts',
            'login_lockout_threshold',
            'login_lockout_minutes',
            'two_factor_required',
        ]);
});

it('uses the saved login attempts for the login rate limit', function (): void {
    app(SettingsRepositoryService::class)->save(['login_max_attempts' => 2]);
    $user = User::factory()->create();

    RateLimiter::increment(md5('login'.implode('|', [$user->email, '127.0.0.1'])), amount: 2);

    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
        ->assertTooManyRequests();
});

it('sends users without 2FA to their security page when 2FA is required', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.security.update'), securitySettingsPayload(['two_factor_required' => '1']))
        ->assertRedirect(route('instance.security.edit'));

    expect(app(SettingsRepositoryService::class)->isTwoFactorRequired())->toBeTrue();

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertRedirect(route('security.edit'));

    $this->actingAs(User::factory()->withTwoFactor()->create())
        ->get(route('dashboard'))
        ->assertOk();
});

it('saves the default language and uses it after the user and cookie choice', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.localization.update'), ['default_language' => 'de'])
        ->assertRedirect(route('instance.localization.edit'))
        ->assertInertiaFlashMissing('toast');

    auth()->logout();

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page->where('locale', 'de'));
    $this->withUnencryptedCookie('locale', 'it')->get(route('login'))
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'it'));

    $this->actingAs(User::factory()->create(['locale' => 'en']))
        ->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('locale', 'en'));
});

it('validates the default language', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('instance.localization.update'), ['default_language' => 'fr'])
        ->assertSessionHasErrors('default_language');
});

it('saves the default appearance and uses it when there is no appearance cookie', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('appearance.update'), ['default_appearance' => 'dark'])
        ->assertRedirect(route('appearance.edit'))
        ->assertInertiaFlashMissing('toast');

    expect(app(SettingsRepositoryService::class)->defaultAppearance())->toBe('dark');

    auth()->logout();

    $this->get(route('login'))->assertSee("const appearance = 'dark';", false);
    $this->withUnencryptedCookie('appearance', 'light')->get(route('login'))
        ->assertSee("const appearance = 'light';", false);
});

it('saves the theme preset and brand colours', function (): void {
    $manager = instanceSettingsSuperAdmin();

    $this->actingAs($manager)
        ->put(route('appearance.update'), [
            'theme_preset' => 'indaco',
            'project_color' => '#123456',
            'project_color_dark' => '',
            'default_appearance' => 'system',
        ])
        ->assertRedirect(route('appearance.edit'))
        ->assertSessionHasNoErrors();

    $settings = app(SettingsRepositoryService::class);

    expect($settings->themePreset())->toBe('indaco')
        ->and($settings->projectColor())->toBe('#123456')
        ->and($settings->projectColorDark())->toBeNull();

    $this->actingAs($manager)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('projectAppearance.themePreset', 'indaco')
            ->where('projectAppearance.themeCss.brandPrimary', '#123456')
            ->where('projectAppearance.themeCss.brandPrimaryDark', '#123456'));
});

it('rejects an unknown theme preset and invalid brand colours', function (): void {
    $this->actingAs(instanceSettingsSuperAdmin())
        ->put(route('appearance.update'), [
            'theme_preset' => 'neon',
            'project_color' => 'red',
            'project_color_dark' => '#12345',
            'default_appearance' => 'system',
        ])
        ->assertSessionHasErrors(['theme_preset', 'project_color', 'project_color_dark']);

    expect(app(SettingsRepositoryService::class)->themePreset())->toBe('salvia');
});

it('merges the shared base with the preset brand colours', function (): void {
    $default = app(ThemePresetService::class)->resolve(null, null, null);
    $ametista = app(ThemePresetService::class)->resolve('ametista', null, null);

    expect($default['themePreset'])->toBe('salvia')
        ->and($default['light']['primary'])->toBe('#5C7653')
        ->and($default['light']['sidebar'])->toBe(config('theme-presets.base.light.sidebar'))
        ->and($ametista['light']['ai'])->toBe(config('theme-presets.ai_override_light.ai'));
});

it('renders the theme variables of a non-default preset in the HTML', function (): void {
    app(SettingsRepositoryService::class)->save(['theme_preset' => 'indaco']);
    $indaco = config('theme-presets.presets.indaco');

    $this->get(route('login'))
        ->assertSee('<style id="instance-theme-css">', false)
        ->assertSee('--primary: '.$indaco['light']['primary'].';', false)
        ->assertSee('--primary: '.$indaco['dark']['primary'].';', false)
        ->assertDontSee('--brand-primary:', false);
});

it('keeps a contrast-safe focus ring for a low-contrast brand colour', function (): void {
    $themeCss = app(ThemePresetService::class)->resolve('robbia', '#0F172A', null);

    expect($themeCss['light']['ring'])->toBe('#0F172A')
        ->and($themeCss['dark']['ring'])->toBe('var(--color-teal-400)');
});

it('keeps phone notifications on until an administrator turns them off', function (): void {
    $settings = app(SettingsRepositoryService::class);
    $this->actingAs(instanceSettingsSuperAdmin());

    $this->get(route('instance.edit'))->assertInertia(fn (Assert $page) => $page
        ->where('instance.is_push_enabled', true)->where('isPushConfigured', false));
    // A form without the switch leaves it as it is.
    $this->put(route('instance.update'), generalSettingsPayload())->assertSessionHasNoErrors();
    expect($settings->isPushEnabled())->toBeTrue();
    $this->put(route('instance.update'), generalSettingsPayload(['is_push_enabled' => '0']))->assertSessionHasNoErrors();
    expect($settings->isPushEnabled())->toBeFalse();
});
