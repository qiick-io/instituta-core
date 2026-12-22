<?php

declare(strict_types=1);

use App\Actions\GrantOrganisationAccessAction;
use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Enums\ProposalStatusEnum;
use App\Models\Organisation;
use App\Models\Proposal;
use App\Models\Source;
use App\Models\User;
use App\Notifications\SyncFinishedNotification;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * Deferred sidebar counts stay on screen while Inertia remounts the shell, and
 * the unread badges sit on the same centre line as their labels (#761).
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
