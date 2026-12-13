<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Models\Organisation;
use App\Models\Source;
use App\Models\User;
use App\Notifications\SyncFinishedNotification;
use Illuminate\Support\Str;

/**
 * Notification centre Wave 2: unknown types never show raw server copy, and
 * external links are refused so the drawer cannot become an open redirect.
 */
it('renders unknown types with the generic title and refuses external links', function (string $mode): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $this->actingAs($user);
    $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\DoesNotExistNotification',
        'data' => [
            'type' => 'does_not_exist',
            'title' => 'Raw title must not appear',
            'body' => 'Raw body must not appear',
            'url' => 'https://evil.example/phish',
        ],
        'read_at' => null,
    ]);

    $page = $mode === 'dark'
        ? visit(route('dashboard', absolute: false))->inDarkMode()
        : visit(route('dashboard', absolute: false))->inLightMode();

    $page->click('[data-test="notifications-bell"]')
        ->assertSee('Notification')
        ->assertDontSee('Raw title must not appear')
        ->assertDontSee('Raw body must not appear')
        ->assertDontSee('evil.example')
        ->assertNotPresent('[data-test="notifications-item"] a')
        ->assertPresent('[data-test="notifications-item"]')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('renders a typed sync-finished notification with client-localised copy', function (string $mode): void {
    $organisation = Organisation::factory()->create();
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Wave Two Source',
    ]);
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $this->actingAs($user);
    $user->notifyNow(new SyncFinishedNotification(source: $source, itemsUpserted: 4));

    $page = $mode === 'dark'
        ? visit(route('dashboard', absolute: false))->inDarkMode()
        : visit(route('dashboard', absolute: false))->inLightMode();

    $page->click('[data-test="notifications-bell"]')
        ->assertSee('Sync finished: Wave Two Source')
        ->assertPresent('[data-test="notifications-item"] a')
        ->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
