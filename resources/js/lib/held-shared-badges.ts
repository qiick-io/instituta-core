type ReviewShare = {
    open_proposals: number;
    open_gaps: number;
};

type NotificationsShare = {
    unread_count: number;
    sound_enabled: boolean;
};

/**
 * Last resolved sidebar badge props. The authenticated shell remounts on every
 * Inertia visit, and deferred `review` / `notifications` are absent until the
 * follow-up request, so a module cache is what keeps the counts on screen.
 */
let heldUserId: string | null = null;
let heldReviewPermissionKey: string | null = null;
let heldReviewScopeKey: string | null = null;
let heldReview: ReviewShare | undefined;
let heldNotifications: NotificationsShare | undefined;
let lastNotificationsProp: NotificationsShare | undefined;
let notificationsPropAtConfirmation: NotificationsShare | undefined;

function notificationsSharesEqual(
    left: NotificationsShare,
    right: NotificationsShare,
): boolean {
    return (
        left.unread_count === right.unread_count &&
        left.sound_enabled === right.sound_enabled
    );
}

function clearHeldReview(): void {
    heldReviewScopeKey = null;
    heldReview = undefined;
}

function clearHeldNotifications(): void {
    heldNotifications = undefined;
    lastNotificationsProp = undefined;
    notificationsPropAtConfirmation = undefined;
}

function clearHeldShares(): void {
    clearHeldReview();
    clearHeldNotifications();
}

function syncHeldUser(userId: string | null): void {
    if (heldUserId === userId) {
        return;
    }

    heldUserId = userId;
    heldReviewPermissionKey = null;
    clearHeldShares();
}

function syncHeldReviewIdentity(
    userId: string | null,
    permissionKey: string | null,
): void {
    syncHeldUser(userId);

    if (heldReviewPermissionKey === permissionKey) {
        return;
    }

    heldReviewPermissionKey = permissionKey;
    clearHeldReview();
}

/**
 * Fingerprint of the grants that decide which review counts the actor may see.
 * A same-scope role downgrade must drop owner-only held counts.
 */
export function heldBadgePermissionKey(
    role: string | null,
    permissions: readonly string[],
): string | null {
    if (role === null) {
        return null;
    }

    return `${role}:${[...permissions].sort().join('\0')}`;
}

/**
 * Returns the deferred review counts, or the last ones for this user, scope and
 * permission set while Inertia reloads them.
 */
export function heldReviewShare(
    userId: string | null,
    scopeKey: string | null,
    permissionKey: string | null,
    review: ReviewShare | undefined,
): ReviewShare | undefined {
    syncHeldReviewIdentity(userId, permissionKey);

    if (userId === null || scopeKey === null || permissionKey === null) {
        return review;
    }

    if (heldReviewScopeKey !== scopeKey) {
        heldReviewScopeKey = scopeKey;
        heldReview = undefined;
    }

    if (review !== undefined) {
        heldReview = review;
    }

    return review ?? heldReview;
}

/**
 * Returns the deferred notifications share, or the last one for this signed-in
 * user while Inertia reloads it. Retention is user-scoped: a missing review
 * perimeter must not drop unread counts.
 */
export function heldNotificationsShare(
    userId: string | null,
    notifications: NotificationsShare | undefined,
): NotificationsShare | undefined {
    syncHeldUser(userId);

    if (userId === null) {
        return notifications;
    }

    if (notifications !== undefined) {
        lastNotificationsProp = notifications;

        // A partial reload can still carry the prop from before mark-read.
        // Keep the confirmed count until that prop actually changes.
        if (
            notificationsPropAtConfirmation !== undefined &&
            heldNotifications !== undefined &&
            notificationsSharesEqual(
                notifications,
                notificationsPropAtConfirmation,
            )
        ) {
            return heldNotifications;
        }

        heldNotifications = notifications;
        notificationsPropAtConfirmation = undefined;
    }

    return notifications ?? heldNotifications;
}

/**
 * Writes a confirmed unread count into the held share so the next visit does
 * not restore the count from before mark-read.
 */
export function rememberHeldNotificationsUnreadCount(
    userId: string | null,
    unreadCount: number,
    notificationsProp: NotificationsShare | undefined = lastNotificationsProp,
): void {
    syncHeldUser(userId);

    if (userId === null) {
        return;
    }

    const propAtConfirmation = notificationsProp ?? lastNotificationsProp;

    notificationsPropAtConfirmation = propAtConfirmation;
    lastNotificationsProp = propAtConfirmation ?? lastNotificationsProp;

    heldNotifications = {
        unread_count: unreadCount,
        sound_enabled:
            heldNotifications?.sound_enabled ??
            propAtConfirmation?.sound_enabled ??
            false,
    };
}

/** Clears the cache between unit tests. */
export function resetHeldSharedBadges(): void {
    heldUserId = null;
    heldReviewPermissionKey = null;
    clearHeldShares();
}
