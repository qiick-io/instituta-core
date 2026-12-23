<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use App\Models\OrganisationInvitation;
use App\Models\Principal;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Invitation accept page in light, dark, and a 390px viewport (#500).
 */
it('renders the invitation accept states for screenshots', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);
    $organisationId = Principal::query()->where('user_id', $admin->id)->value('organisation_id');
    $plainToken = 'browserinvitetoken'.$scheme;

    OrganisationInvitation::query()->create([
        'organisation_id' => $organisationId,
        'email' => 'browser-invitee@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', $plainToken),
        'invited_by_user_id' => $admin->id,
        'expires_at' => now()->addDay(),
    ]);

    $pending = visit(route('invitations.accept', ['token' => $plainToken], absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();

    $page->assertSee('Invitation')
        ->assertSee('Accept invitation')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'invitation-accept-'.$scheme);

    $page->resize(390, 844)
        ->assertSee('Invitation')
        ->assertSee('Accept invitation')
        ->screenshot(fullPage: true, filename: 'invitation-accept-'.$scheme.'-390');
})->with(['light', 'dark']);

it('renders the unavailable invitation state at 390px', function (): void {
    $pending = visit(route('invitations.accept', ['token' => 'missingtoken'], absolute: false));

    $pending->inLightMode()
        ->resize(390, 844)
        ->assertSee('Invitation')
        ->assertSee('This invitation is no longer available.')
        ->assertNoJavaScriptErrors()
        ->screenshot(fullPage: true, filename: 'invitation-unavailable-light-390');
});

it('starts a new invitation with the reader role only', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value));

    $page = visit(route('invitations.index', absolute: false));

    $page->assertSee('admin')->assertNoJavaScriptErrors();
    expect($page->script('Array.from(document.querySelectorAll("input[name=\'roles[]\']"), (input) => input.value)'))->toBe(['reader']);
});
