<?php

declare(strict_types=1);

use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

require_once __DIR__.'/BrowserIdentityConfirmation.php';

it('starts every settings page trail at a linked Settings crumb', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(grantInstanceSuperAdmin(User::factory()->create(['locale' => 'en'])));

    $parentCrumb = 'nav[aria-label="Breadcrumb"] li:first-child a[href="'.route('profile.edit', absolute: false).'"]';
    $currentCrumb = 'nav[aria-label="Breadcrumb"] li:last-child [aria-current="page"]';
    $pages = [
        'profile.edit' => 'Profile',
        'security.edit' => 'Security',
        'sessions.index' => 'Sessions',
        'mcp-oauth.connected-apps.index' => 'Connected apps',
        'instance.edit' => 'General',
        'instance.localization.edit' => 'Localization',
        'instance.security.edit' => 'Authentication & Security',
        'instance.mail.edit' => 'Mail',
        'appearance.edit' => 'Appearance',
        'instance.sidebar.edit' => 'Sidebar',
        'instance.performance.edit' => 'Performance',
        'instance.integrations.edit' => 'Integrations',
        'jobs.index' => 'Jobs',
        'system.index' => 'System',
        'ai-settings.models.edit' => 'Models',
        'ai-settings.tools.edit' => 'Tools',
    ];

    foreach ($pages as $routeName => $title) {
        $pending = visit(route($routeName, absolute: false));
        $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

        if ($routeName === 'security.edit') {
            confirmBrowserIdentity($page, isDialog: false); // Lasts for the remaining pages.
        }

        $page->assertSeeIn($parentCrumb, 'Settings')
            ->assertSeeIn($currentCrumb, $title)
            ->assertNoJavaScriptErrors();
    }
})->with(['light', 'dark']);
