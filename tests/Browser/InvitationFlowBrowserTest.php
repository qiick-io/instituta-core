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

it('names the scope field and shows when an invitation expires as a date', function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = assignOrganisationRole(User::factory()->create(['first_name' => str_repeat('W', 90)]), RoleEnum::Admin->value);
    OrganisationInvitation::query()->create([
        'organisation_id' => Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
        'email' => 'invitee@example.test',
        'roles' => [RoleEnum::Reader->value],
        'token_hash' => hash('sha256', 'expiry'),
        'invited_by_user_id' => $admin->id,
        'expires_at' => '2030-05-04 10:00:00',
    ]);
    $this->actingAs($admin);

    visit(route('invitations.index', absolute: false))
        ->assertSee('May 4, 2030')->assertDontSee('2030-05-04T')
        ->assertPresent('button[aria-label="Scope"]')
        ->assertNoAccessibilityIssues();

    // A long unbroken name stays inside its own column.
    $overflow = visit(route('users.index', absolute: false))->assertSee('WWW')
        ->script('(() => { const cell = document.querySelector("tbody td .truncate").closest("td"); return cell.querySelector(".truncate").getBoundingClientRect().right - cell.getBoundingClientRect().right; })()');
    expect($overflow)->toBeLessThanOrEqual(0);
});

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

it('names a passkey in a standard form when an invitee enrols one', function (string $scheme): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
    $admin = assignOrganisationRole(User::factory()->create(), RoleEnum::Admin->value);
    OrganisationInvitation::query()->create([
        'organisation_id' => Principal::query()->where('user_id', $admin->id)->value('organisation_id'),
        'email' => 'passkey@example.test', 'roles' => [RoleEnum::Reader->value], 'token_hash' => hash('sha256', 'passkey'),
        'invited_by_user_id' => $admin->id, 'expires_at' => now()->addDay(),
    ]);
    $this->post(route('invitations.accept.store', ['token' => 'passkey']));
    $this->actingAs(User::query()->where('email', 'passkey@example.test')->firstOrFail());

    $pending = visit(route('invitations.passkey', ['token' => 'passkey'], absolute: false));
    $page = $scheme === 'dark' ? $pending->inDarkMode() : $pending->inLightMode();
    $page->press('Add passkey')
        ->assertSee('A name helps you identify this passkey later.')
        ->assertAttribute('#passkey-name', 'aria-describedby', 'passkey-name-hint')
        ->assertNoAccessibilityIssues()
        ->screenshot(false, 'invitation-passkey-'.$scheme)
        ->fill('#passkey-name', ' ')
        ->assertDisabled('form button[type="submit"]')
        ->press('Cancel')
        ->assertNotPresent('#passkey-name')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
