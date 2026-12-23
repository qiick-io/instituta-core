<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

dataset('settings map v2 pages', [
    'mail' => ['instance.mail.edit', 'settings/mail'],
    'sidebar' => ['instance.sidebar.edit', 'settings/sidebar'],
    'performance' => ['instance.performance.edit', 'settings/performance'],
    'integrations' => ['instance.integrations.edit', 'settings/integrations'],
    'jobs' => ['jobs.index', 'settings/jobs'],
    'system' => ['system.index', 'settings/system'],
    'ai models' => ['ai-settings.models.edit', 'settings/models'],
    'ai tools' => ['ai-settings.tools.edit', 'settings/tools'],
]);

it('shows every settings map v2 page to the instance super-admin', function (string $route, string $component): void {
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create()))
        ->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component($component));
})->with('settings map v2 pages');

it('keeps the settings map v2 pages from organisation roles', function (string $route): void {
    $user = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin);

    $this->actingAs($user)->get(route($route))->assertForbidden();
})->with([
    'instance.mail.edit',
    'instance.sidebar.edit',
    'instance.performance.edit',
    'instance.integrations.edit',
    'jobs.index',
    'system.index',
    'ai-settings.models.edit',
    'ai-settings.tools.edit',
]);

it('places API keys under Account in the settings navigation manifest', function (): void {
    $navigation = json_decode(
        (string) file_get_contents(resource_path('js/layouts/settings/settings-navigation.json')),
        true,
    );

    expect($navigation['apiKeyLocation'])->toBe('account')
        ->and(collect($navigation['groups'])->pluck('id')->all())->toBe([
            'account',
            'instance',
            'access',
            'system',
            'ai',
            'domain',
        ]);

    $accountItems = collect($navigation['groups'])
        ->firstWhere('id', 'account')['items'];
    $domainItems = collect($navigation['groups'])
        ->firstWhere('id', 'domain')['items'];
    $accessItems = collect($navigation['groups'])
        ->firstWhere('id', 'access')['items'];
    $instanceItems = collect($navigation['groups'])
        ->firstWhere('id', 'instance')['items'];
    $aiItems = collect($navigation['groups'])
        ->firstWhere('id', 'ai')['items'];

    expect(collect($accountItems)->pluck('id')->all())->toBe([
        'profile',
        'security',
        'sessions',
        'connected-apps',
        'api-keys',
    ])
        ->and(collect($instanceItems)->pluck('id')->all())->toBe([
            'general',
            'localization',
            'authentication-security',
            'mail',
            'appearance',
            'sidebar',
            'performance',
            'integrations',
        ])
        ->and(collect($domainItems)->pluck('id')->all())->toBe(['repositories', 'agent-lessons'])
        ->and(collect($accessItems)->pluck('id')->all())->toBe(['roles', 'permissions'])
        ->and(collect($aiItems)->pluck('label')->all())->toBe(['Models', 'Tools']);
});
