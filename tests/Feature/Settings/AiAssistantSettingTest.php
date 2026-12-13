<?php

declare(strict_types=1);

use App\Actions\UpdateAiAssistantSettingAction;
use App\Actions\UpdateMcpOAuthSettingAction;
use App\Data\McpOAuthSettingsData;
use App\Enums\RoleEnum as AppRoleEnum;
use App\Models\Activity as AppActivity;
use App\Models\Organisation;
use App\Models\User;
use App\Services\SettingsRepositoryService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Spatie\Activitylog\Models\Activity;

/**
 * Team Leader item 250: the assistant switch is an audited instance setting, not an env switch.
 */
beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    config(['ai.daily_prompt_limit' => 0, 'ai.daily_token_budget' => 0]);
});

it('keeps the assistant off on a fresh install and has no env switch left', function (): void {
    Http::fake();
    $user = assignOrganisationRole(User::factory()->create(), AppRoleEnum::Admin->value, Organisation::factory()->create()->id);

    expect(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeFalse()
        ->and(config('ai.assistant'))->not->toHaveKey('enabled');

    $this->actingAs($user)->postJson(route('ai.chat'), ['message' => 'Hello'])->assertStatus(503);
    Http::assertNothingSent();
});

it('lets a super-admin turn the assistant on and off, and audits each change', function (): void {
    $administrator = grantInstanceSuperAdmin(User::factory()->create());
    $url = route('ai-settings.models.update');

    $this->actingAs($administrator)->put($url, ['is_enabled' => true])->assertRedirect(route('ai-settings.models.edit'));

    expect(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeTrue()
        ->and(Activity::query()->where('event', 'ai_assistant_enabled')->sole()->causer?->is($administrator))->toBeTrue();
    $this->get(route('ai-settings.models.edit'))->assertInertia(fn (AssertableInertia $page) => $page
        ->component('settings/models')
        ->where('assistant.enabled', true));

    $this->put($url, ['is_enabled' => false])->assertRedirect(route('ai-settings.models.edit'));

    expect(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeFalse()
        ->and(Activity::query()->where('event', 'ai_assistant_disabled')->sole()->causer?->is($administrator))->toBeTrue();
});

it('refuses the switch to anyone but a super-admin', function (): void {
    $organisationAdmin = assignOrganisationRole(User::factory()->create(), AppRoleEnum::Admin->value, Organisation::factory()->create()->id);

    $this->actingAs($organisationAdmin)->putJson(route('ai-settings.models.update'), ['is_enabled' => true])->assertForbidden();
    auth()->logout();
    $this->putJson(route('ai-settings.models.update'), ['is_enabled' => true])->assertUnauthorized();

    expect(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeFalse()
        ->and(Activity::query()->where('event', 'ai_assistant_enabled')->exists())->toBeFalse();
});

it('requires a boolean', function (): void {
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->putJson(route('ai-settings.models.update'), ['is_enabled' => 'maybe'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('is_enabled');

    expect(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeFalse();
});

it('writes the audit entry of a security setting even when activity logging is off or buffered', function (Closure $muteActivityLog, Closure $change, string $event): void {
    $muteActivityLog();
    $administrator = grantInstanceSuperAdmin(User::factory()->create());

    $change($administrator);

    expect(Activity::query()->where('event', $event)->sole()->causer?->is($administrator))->toBeTrue();
})->with([
    'logging disabled' => [fn () => activity()->disableLogging()],
    'logging buffered' => [fn () => config(['activitylog.buffer.enabled' => true])],
])->with([
    'assistant' => [fn (User $user) => app(UpdateAiAssistantSettingAction::class)->execute(true, $user), 'ai_assistant_enabled'],
    'MCP OAuth' => [fn (User $user) => app(UpdateMcpOAuthSettingAction::class)->execute(new McpOAuthSettingsData(isAllowed: false), $user), 'mcp_oauth_disabled'],
    'CIMD' => [fn (User $user) => app(UpdateMcpOAuthSettingAction::class)->updateCimd(false, $user), 'mcp_cimd_disabled'],
]);

it('keeps the assistant setting unchanged when its audit entry cannot be written', function (): void {
    AppActivity::creating(static fn (): never => throw new RuntimeException('audit store down'));

    expect(fn () => app(UpdateAiAssistantSettingAction::class)->execute(true, grantInstanceSuperAdmin(User::factory()->create())))
        ->toThrow(RuntimeException::class, 'audit store down')
        ->and(app(SettingsRepositoryService::class)->isAiAssistantEnabled())->toBeFalse();
});

it('keeps the request IP address and user agent on a durable setting audit entry', function (): void {
    activity()->disableLogging();

    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->withHeader('User-Agent', 'audit-check/1.0')
        ->put(route('ai-settings.models.update'), ['is_enabled' => true])
        ->assertRedirect(route('ai-settings.models.edit'));

    $properties = Activity::query()->where('event', 'ai_assistant_enabled')->sole()->properties;

    expect($properties?->get('ip'))->toBe('203.0.113.7')
        ->and($properties?->get('user_agent'))->toBe('audit-check/1.0');
});
