<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\GapReportKindEnum;
use App\Enums\GapReportStatusEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Company;
use App\Models\GapReport;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\SyncFinishedNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Queue;

/**
 * Deferred sidebar counts stay on screen while Inertia remounts the shell, and
 * the unread badges sit on the same centre line as their labels. Mutations,
 * scope changes and a same-scope role downgrade must not restore a stale hold
 * (#761). In the icon-only sidebar the badge sits on the icon corner.
 */
beforeEach(function (): void {
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);
});

/**
 * Sample badge presence and vertical alignment during a client-side visit.
 *
 * @return array{reviewKept: bool, notificationsKept: bool, reviewCentred: bool, notificationsCentred: bool}
 */
function sidebarBadgeVisitSample(mixed $page, string $nextPath): array
{
    /** @var array{reviewKept: bool, notificationsKept: bool, reviewCentred: bool, notificationsCentred: bool} $sample */
    $sample = $page->script(<<<JS
        async () => {
            const reviewBadge = () => document.querySelector('[data-test="review-unread-badge"]');
            const notificationsBadge = () => document.querySelector('[data-test="notifications-bell"]')
                ?.closest('[data-slot="sidebar-menu-item"]')
                ?.querySelector('[data-sidebar="menu-badge"]');
            const isCentred = (badge) => {
                if (!(badge instanceof HTMLElement)) {
                    return false;
                }

                const item = badge.closest('[data-slot="sidebar-menu-item"]');
                const label = item?.querySelector('span');

                if (!(label instanceof HTMLElement)) {
                    return false;
                }

                const badgeBox = badge.getBoundingClientRect();
                const labelBox = label.getBoundingClientRect();
                const badgeCentre = badgeBox.top + badgeBox.height / 2;
                const labelCentre = labelBox.top + labelBox.height / 2;

                return Math.abs(badgeCentre - labelCentre) <= 2;
            };

            const started = {
                review: reviewBadge() !== null,
                notifications: notificationsBadge() !== null,
            };
            let reviewKept = started.review;
            let notificationsKept = started.notifications;
            const link = document.querySelector('[data-slot="sidebar"] a[href$="{$nextPath}"]');

            if (!(link instanceof HTMLAnchorElement) || !started.review || !started.notifications) {
                return {
                    reviewKept: false,
                    notificationsKept: false,
                    reviewCentred: isCentred(reviewBadge()),
                    notificationsCentred: isCentred(notificationsBadge()),
                };
            }

            link.click();

            const deadline = Date.now() + 1500;

            while (Date.now() < deadline) {
                if (reviewBadge() === null) {
                    reviewKept = false;
                }

                if (notificationsBadge() === null) {
                    notificationsKept = false;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 16));
            }

            return {
                reviewKept,
                notificationsKept,
                reviewCentred: isCentred(reviewBadge()),
                notificationsCentred: isCentred(notificationsBadge()),
            };
        }
    JS);

    return $sample;
}

/**
 * Wait until a sidebar badge shows the given count, or is gone when the count is 0.
 */
function waitForSidebarBadgeCount(mixed $page, string $kind, int $expectedCount): bool
{
    $isReview = $kind === 'review' ? 'true' : 'false';

    /** @var bool $matched */
    $matched = $page->script(<<<JS
        async () => {
            const expected = {$expectedCount};
            const isReview = {$isReview};
            const badge = () => {
                if (isReview) {
                    return document.querySelector('[data-test="review-unread-badge"]');
                }

                return document.querySelector('[data-test="notifications-bell"]')
                    ?.closest('[data-slot="sidebar-menu-item"]')
                    ?.querySelector('[data-sidebar="menu-badge"]');
            };
            const deadline = Date.now() + 4000;

            while (Date.now() < deadline) {
                const current = badge();
                const text = current instanceof HTMLElement ? current.textContent?.trim() ?? '' : '';
                const count = current === null ? 0 : Number.parseInt(text, 10);

                if (count === expected) {
                    return true;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 50));
            }

            return false;
        }
    JS);

    return $matched;
}

it('keeps sidebar badges visible while navigating and centres them on the label', function (string $mode): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->count(2)->create([
        'proposed_by_principal_id' => $owner->principals()->sole()->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $owner->notifyNow(new SyncFinishedNotification(source: $source, itemsUpserted: 1));
    $this->actingAs($owner);

    $dashboardPath = route('dashboard', absolute: false);
    $clientsPath = route('clients.index', absolute: false);
    $page = $mode === 'dark'
        ? visit($dashboardPath)->inDarkMode()
        : visit($dashboardPath)->inLightMode();

    $page->assertPresent('[data-test="review-unread-badge"]')
        ->assertPresent('[data-sidebar="menu-badge"]');

    $sample = sidebarBadgeVisitSample($page, $clientsPath);

    expect($sample['reviewKept'])->toBeTrue()
        ->and($sample['notificationsKept'])->toBeTrue()
        ->and($sample['reviewCentred'])->toBeTrue()
        ->and($sample['notificationsCentred'])->toBeTrue();

    $page->assertPathIs($clientsPath)->assertNoJavaScriptErrors();
})->with(['light', 'dark']);

it('keeps a confirmed mark-read count after the next navigation', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->create([
        'proposed_by_principal_id' => $owner->principals()->sole()->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $owner->notifyNow(new SyncFinishedNotification(source: $source, itemsUpserted: 1));
    $this->actingAs($owner);

    $clientsPath = route('clients.index', absolute: false);
    $page = visit(route('dashboard', absolute: false))->inLightMode();

    $page->assertPresent('[data-test="notifications-bell"]')
        ->click('[data-test="notifications-bell"]')
        ->assertPresent('[data-test="notifications-mark-all-read"]')
        ->click('[data-test="notifications-mark-all-read"]');

    expect(waitForSidebarBadgeCount($page, 'notifications', 0))->toBeTrue();

    /** @var bool $staleCountReturned */
    $staleCountReturned = $page->script(<<<JS
        async () => {
            const notificationsBadge = () => document.querySelector('[data-test="notifications-bell"]')
                ?.closest('[data-slot="sidebar-menu-item"]')
                ?.querySelector('[data-sidebar="menu-badge"]');
            const link = document.querySelector('[data-slot="sidebar"] a[href$="{$clientsPath}"]');

            if (!(link instanceof HTMLAnchorElement)) {
                return true;
            }

            link.click();

            const deadline = Date.now() + 1500;
            let stale = false;

            while (Date.now() < deadline) {
                if (notificationsBadge() !== null) {
                    stale = true;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 16));
            }

            return stale;
        }
    JS);

    expect($staleCountReturned)->toBeFalse();
    $page->assertPathIs($clientsPath)->assertNoJavaScriptErrors();
});

it('keeps the review badge at the count after a proposal is accepted', function (): void {
    Queue::fake();
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    $source = Source::factory()->create([
        'organisation_id' => $organisation->id,
        'local_path' => base_path('tests/Unit/Brain/Fixtures/native'),
        'path' => null,
    ]);
    $proposals = Proposal::factory()->count(2)->create([
        'proposed_by_principal_id' => $principal->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'source_id' => $source->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $this->actingAs($owner);

    $clientsPath = route('clients.index', absolute: false);
    $page = visit(route('review.proposals.show', $proposals->first(), absolute: false))
        ->inLightMode()
        ->assertPresent('[data-test="review-unread-badge"]');

    expect(waitForSidebarBadgeCount($page, 'review', 2))->toBeTrue();

    $page->press('Accept');

    expect(waitForSidebarBadgeCount($page, 'review', 1))->toBeTrue();

    /** @var bool $staleCountReturned */
    $staleCountReturned = $page->script(<<<JS
        async () => {
            const reviewBadge = () => document.querySelector('[data-test="review-unread-badge"]');
            const link = document.querySelector('[data-slot="sidebar"] a[href$="{$clientsPath}"]');

            if (!(link instanceof HTMLAnchorElement)) {
                return true;
            }

            link.click();

            const deadline = Date.now() + 1500;
            let stale = false;

            while (Date.now() < deadline) {
                const badge = reviewBadge();
                const text = badge instanceof HTMLElement ? badge.textContent?.trim() ?? '' : '';

                if (text === '2') {
                    stale = true;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 16));
            }

            return stale;
        }
    JS);

    expect($staleCountReturned)->toBeFalse()
        ->and($proposals->first()->fresh()?->status)->toBe(ProposalStatusEnum::Accepted);
    $page->assertPathIs($clientsPath)->assertNoJavaScriptErrors();
});

it('drops owner-only review counts after a same-scope role downgrade', function (): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->count(2)->create([
        'proposed_by_principal_id' => $principal->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    GapReport::query()->create([
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'kind' => GapReportKindEnum::Missing,
        'status' => GapReportStatusEnum::Open,
        'summary' => 'Owner-only gap',
        'related' => [],
        'reported_by_principal_id' => $principal->id,
    ]);
    $this->actingAs($owner);

    $clientsPath = route('clients.index', absolute: false);
    $page = visit(route('dashboard', absolute: false))->inLightMode();

    expect(waitForSidebarBadgeCount($page, 'review', 3))->toBeTrue();

    app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Member);

    /** @var bool $ownerCountReturned */
    $ownerCountReturned = $page->script(<<<JS
        async () => {
            const reviewBadge = () => document.querySelector('[data-test="review-unread-badge"]');
            const link = document.querySelector('[data-slot="sidebar"] a[href$="{$clientsPath}"]');

            if (!(link instanceof HTMLAnchorElement)) {
                return true;
            }

            link.click();

            const deadline = Date.now() + 1500;
            let stale = false;

            while (Date.now() < deadline) {
                const badge = reviewBadge();
                const text = badge instanceof HTMLElement ? badge.textContent?.trim() ?? '' : '';

                if (text === '3') {
                    stale = true;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 16));
            }

            return stale;
        }
    JS);

    expect($ownerCountReturned)->toBeFalse();
    expect(waitForSidebarBadgeCount($page, 'review', 2))->toBeTrue();
    $page->assertPathIs($clientsPath)->assertNoJavaScriptErrors();
});

it('drops held review counts when the session scope changes', function (): void {
    $organisation = Organisation::factory()->create();
    $client = Company::factory()->client()->create([
        'organisation_id' => $organisation->id,
        'name' => 'Acme Client',
    ]);
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->count(2)->create([
        'proposed_by_principal_id' => $principal->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $this->actingAs($owner);

    $page = visit(route('dashboard', absolute: false))->inLightMode();

    expect(waitForSidebarBadgeCount($page, 'review', 2))->toBeTrue();

    $page->click('[data-test="scope-switcher"]')
        ->assertPresent('[role="menuitemradio"][aria-label="Acme Client, Client"]')
        ->click('[role="menuitemradio"][aria-label="Acme Client, Client"]');

    /** @var bool $organisationCountReturned */
    $organisationCountReturned = $page->script(<<<'JS'
        async () => {
            const reviewBadge = () => document.querySelector('[data-test="review-unread-badge"]');
            const deadline = Date.now() + 1500;
            let stale = false;

            while (Date.now() < deadline) {
                const badge = reviewBadge();
                const text = badge instanceof HTMLElement ? badge.textContent?.trim() ?? '' : '';

                if (text === '2') {
                    stale = true;
                }

                await new Promise((resolve) => window.setTimeout(resolve, 16));
            }

            return stale;
        }
    JS);

    expect($organisationCountReturned)->toBeFalse();
    expect(waitForSidebarBadgeCount($page, 'review', 0))->toBeTrue();
    $page->assertNoJavaScriptErrors();
});

it('places the collapsed sidebar badge on the icon corner', function (string $mode): void {
    $organisation = Organisation::factory()->create();
    $owner = User::factory()->create();
    $principal = app(GrantOrganisationAccessAction::class)->execute($owner, $organisation, RoleEnum::Owner);
    Proposal::factory()->count(2)->create([
        'proposed_by_principal_id' => $principal->id,
        'organisation_id' => $organisation->id,
        'scope_type' => ScopeTypeEnum::Organisation,
        'scope_id' => $organisation->id,
        'status' => ProposalStatusEnum::Open,
    ]);
    $source = Source::factory()->create(['organisation_id' => $organisation->id]);
    $owner->notifyNow(new SyncFinishedNotification(source: $source, itemsUpserted: 1));
    $this->actingAs($owner);

    $page = $mode === 'dark'
        ? visit(route('dashboard', absolute: false))->inDarkMode()
        : visit(route('dashboard', absolute: false))->inLightMode();

    $page->assertPresent('[data-test="review-unread-badge"]')
        ->click('[data-sidebar="trigger"]')
        ->wait(1);

    /** @var array{isCollapsed: bool, reviewOnCorner: bool, notificationsOnCorner: bool, reviewOverlap: int, notificationsOverlap: int} $sample */
    $sample = $page->script(<<<'JS'
        () => {
            const sidebar = document.querySelector('[data-slot="sidebar"]');
            const reviewBadge = document.querySelector('[data-test="review-unread-badge"]');
            const notificationsBadge = document.querySelector('[data-test="notifications-bell"]')
                ?.closest('[data-slot="sidebar-menu-item"]')
                ?.querySelector('[data-sidebar="menu-badge"]');
            const overlapArea = (badge) => {
                if (!(badge instanceof HTMLElement)) {
                    return 9999;
                }

                const icon = badge.closest('[data-slot="sidebar-menu-item"]')
                    ?.querySelector('svg');

                if (!(icon instanceof SVGElement)) {
                    return 9999;
                }

                const badgeBox = badge.getBoundingClientRect();
                const iconBox = icon.getBoundingClientRect();
                const width = Math.max(0, Math.min(badgeBox.right, iconBox.right) - Math.max(badgeBox.left, iconBox.left));
                const height = Math.max(0, Math.min(badgeBox.bottom, iconBox.bottom) - Math.max(badgeBox.top, iconBox.top));

                return Math.round(width * height);
            };
            const isOnCorner = (badge) => {
                if (!(badge instanceof HTMLElement)) {
                    return false;
                }

                const item = badge.closest('[data-slot="sidebar-menu-item"]');
                const button = item?.querySelector('[data-sidebar="menu-button"]')
                    ?? item?.querySelector('[data-test="notifications-bell"]');

                if (!(button instanceof HTMLElement)) {
                    return false;
                }

                const badgeBox = badge.getBoundingClientRect();
                const buttonBox = button.getBoundingClientRect();
                const badgeCentre = badgeBox.top + badgeBox.height / 2;
                const buttonCentre = buttonBox.top + buttonBox.height / 2;

                return badgeBox.top <= buttonBox.top + 4
                    && badgeBox.right >= buttonBox.right - 4
                    && Math.abs(badgeCentre - buttonCentre) > 4;
            };

            return {
                isCollapsed: sidebar?.getAttribute('data-collapsible') === 'icon',
                reviewOnCorner: isOnCorner(reviewBadge),
                notificationsOnCorner: isOnCorner(notificationsBadge),
                reviewOverlap: overlapArea(reviewBadge),
                notificationsOverlap: overlapArea(notificationsBadge),
            };
        }
    JS);

    expect($sample['isCollapsed'])->toBeTrue()
        ->and($sample['reviewOnCorner'])->toBeTrue()
        ->and($sample['notificationsOnCorner'])->toBeTrue()
        ->and($sample['reviewOverlap'])->toBeLessThanOrEqual(112)
        ->and($sample['notificationsOverlap'])->toBeLessThanOrEqual(112);

    $page->assertNoJavaScriptErrors();
})->with(['light', 'dark']);
