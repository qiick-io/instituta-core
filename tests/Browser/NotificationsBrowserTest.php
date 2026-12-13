<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\ApiKey;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\ApiKeyExpiringNotification;
use App\Notifications\ProposalResolvedNotification;
use App\Notifications\SyncFinishedNotification;
use DateTimeImmutable;
use Illuminate\Support\Str;
use IntlDateFormatter;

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

it('refuses javascript and protocol-relative notification links', function (string $unsafeUrl): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $this->actingAs($user);
    $user->notifications()->create([
        'id' => (string) Str::uuid(),
        'type' => 'App\\Notifications\\DoesNotExistNotification',
        'data' => [
            'type' => 'does_not_exist',
            'url' => $unsafeUrl,
        ],
        'read_at' => null,
    ]);

    visit(route('dashboard', absolute: false))
        ->click('[data-test="notifications-bell"]')
        ->assertPresent('[data-test="notifications-item"]')
        ->assertNotPresent('[data-test="notifications-item"] a')
        ->assertDontSee('evil.example')
        ->assertDontSee('javascript:')
        ->assertNoJavaScriptErrors();
})->with([
    'javascript' => 'javascript:alert(1)',
    'protocol-relative' => '//evil.example/phish',
]);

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

it('renders proposal_resolved with a localised status label', function (): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create(['locale' => 'en']);
    app(GrantOrganisationAccessAction::class)->execute($user, $organisation, RoleEnum::Owner);
    $this->actingAs($user);
    $proposal = Proposal::factory()->for($organisation)->create([
        'title' => 'Localised status proposal',
        'status' => ProposalStatusEnum::Accepted,
    ]);
    $user->notifyNow(new ProposalResolvedNotification(
        proposal: $proposal,
        status: ProposalStatusEnum::Accepted,
    ));

    visit(route('dashboard', absolute: false))
        ->click('[data-test="notifications-bell"]')
        ->assertSee('Proposal Accepted')
        ->assertSee('Localised status proposal')
        ->assertNoJavaScriptErrors();
});

it('formats api_key_expiring expiry in the account time zone', function (): void {
    $organisation = Organisation::factory()->create();
    $user = User::factory()->create([
        'locale' => 'en',
        'timezone' => 'America/New_York',
    ]);
    $principal = app(GrantOrganisationAccessAction::class)->execute(
        $user,
        $organisation,
        RoleEnum::Owner,
    );
    $this->actingAs($user);

    $apiKey = ApiKey::factory()->create([
        'owner_principal_id' => $principal->id,
        'name' => 'Wave Two Key',
        'revoked_at' => null,
    ]);
    $expiresAtIso = '2026-06-15T16:00:00.000Z';
    $user->notifyNow(new ApiKeyExpiringNotification(
        apiKey: $apiKey,
        expiresAtIso: $expiresAtIso,
    ));

    $expectedExpiry = (new IntlDateFormatter(
        'en_US',
        IntlDateFormatter::MEDIUM,
        IntlDateFormatter::SHORT,
        'America/New_York',
    ))->format(new DateTimeImmutable($expiresAtIso));

    visit(route('dashboard', absolute: false))
        ->click('[data-test="notifications-bell"]')
        ->assertSee('API key expiring: Wave Two Key')
        ->assertSee($expectedExpiry)
        ->assertDontSee($expiresAtIso)
        ->assertNoJavaScriptErrors();
});
