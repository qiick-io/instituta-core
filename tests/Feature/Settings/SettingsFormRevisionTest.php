<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\EmailTemplateTypeEnum;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Qiick\Settings\Contracts\SettingsContract;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

const GENERAL_SETTINGS_FORM = ['app_name' => 'Acme', 'activity_retention_days' => 365, 'activity_keep_latest' => 2000, 'activity_max_rows' => 25000];

dataset('settings forms', [
    'general' => ['instance.edit', 'instance.update', GENERAL_SETTINGS_FORM],
    'localization' => ['instance.localization.edit', 'instance.localization.update', ['default_language' => 'de']],
    'authentication & security' => ['instance.security.edit', 'instance.security.update', [
        'login_max_attempts' => 3, 'login_lockout_threshold' => 5, 'login_lockout_minutes' => 15,
        'two_factor_required' => '0', 'password_reject_compromised' => '0', 'ingest_denylist' => '',
    ]],
    'appearance' => ['appearance.edit', 'appearance.update', ['default_appearance' => 'dark']],
    'sidebar' => ['instance.sidebar.edit', 'instance.sidebar.update', ['sidebar_modules' => array_map(
        static fn (array $module): array => ['id' => $module['id'], 'enabled' => true], SettingsRepositoryService::SIDEBAR_MODULES,
    )]],
    'mail' => ['instance.mail.edit', 'instance.mail.update', ['templates' => array_fill_keys(
        EmailTemplateTypeEnum::values(), array_fill_keys(['en', 'it', 'de'], ['subject' => 'Acme', 'body' => '', 'action_label' => '']),
    )]],
]);

it('refuses to overwrite settings that changed after the form was opened', function (string $editRoute, string $updateRoute, array $payload): void {
    $store = app(SettingsContract::class);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()));
    $openedRevision = $this->get(route($editRoute))->assertOk()->inertiaProps('settingsRevision');
    expect($openedRevision)->toBe($store->revision('app'));

    // Another administrator saves meanwhile.
    app(SettingsRepositoryService::class)->save(['app_name' => 'Saved by someone else']);
    $changedRevision = $store->revision('app');

    $this->put(route($updateRoute), [...$payload, 'settings_revision' => $openedRevision])
        ->assertSessionHasErrors(['settings_revision' => 'The settings changed after you opened this page. Reload the page, check the values and save again.']);
    expect($store->revision('app'))->toBe($changedRevision);

    // After a reload the form carries the new revision.
    $this->put(route($updateRoute), [...$payload, 'settings_revision' => (string) $changedRevision])->assertSessionHasNoErrors();
    expect($store->revision('app'))->toBeGreaterThan($changedRevision);
})->with('settings forms');

it('keeps the organisation name when the general settings are refused', function (): void {
    $owner = grantInstanceSuperAdmin(User::factory()->create());
    $organisation = Organisation::factory()->create(['name' => 'First Studio']);
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    app(SettingsRepositoryService::class)->save(['app_name' => 'Saved by someone else']);

    $this->actingAs($owner)
        ->put(route('instance.update'), [...GENERAL_SETTINGS_FORM, 'organisation_name' => 'Renamed Studio', 'settings_revision' => 0])
        ->assertSessionHasErrors('settings_revision');

    expect($organisation->refresh()->name)->toBe('First Studio');
});
