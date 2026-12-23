<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Actions\SaveRoleAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Notification;

require_once __DIR__.'/BrowserIdentityConfirmation.php';
require_once __DIR__.'/../Support/admin-tools.php';

/** The full path of #812: the agent prepares over MCP, the person sees the access and confirms once in the browser. */
it('shows who gets which access and confirms with one second factor', function (string $scheme): void {
    config(['instituta.mcp.enabled' => true]);
    Notification::fake();
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->organisation = Organisation::factory()->create();
    $this->owner = User::factory()->create(['locale' => 'en', 'email' => 'olivia@harbor.test']);
    app(GrantOrganisationAccessAction::class)->execute($this->owner, $this->organisation, RoleEnum::Owner);
    assignOrganisationRole($this->owner, 'admin', $this->organisation->id);
    $role = new Role;
    $role->organisation_id = $this->organisation->id;
    app(SaveRoleAction::class)->execute($role, 'Editor', ['can-show-users', 'can-use-ai']);
    $this->plain = adminKey(scopes: ['brain:read', 'admin:write']);
    $prepared = adminTool(['kind' => 'invite_user', 'entries' => [
        ['email' => 'nora@harbor.test', 'roles' => ['Editor']], ['email' => 'stranger@elsewhere.test', 'roles' => ['reader']],
    ]], tool: 'instituta_admin_prepare');
    app('request')->attributes->remove('instituta.api_key');

    $code = browserAuthenticatorCode($this->owner);
    $this->actingAs($this->owner);
    $pending = visit(parse_url($prepared['confirm_url'], PHP_URL_PATH));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Nothing has changed yet')
        ->assertSee('nora@harbor.test')
        ->assertSee('can-show-users, can-use-ai')
        ->assertSee('The whole organisation')
        ->assertSee('Nobody in your organisation uses this email domain')
        ->click('li:has-text("elsewhere.test") button[role="checkbox"]')
        ->assertNoAccessibilityIssues()
        ->click('button:has-text("Apply 1 change")');
    confirmBrowserIdentityStrongly($page, $code);

    $page->waitForText('Entries marked as done were applied')->assertSee('Left open')->assertDontSee('elsewhere.test')->assertNoJavaScriptErrors();
    expect(OrganisationInvitation::query()->sole()->email)->toBe('nora@harbor.test');
})->with(['light', 'dark']);
