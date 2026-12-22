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
let heldPermissionKey: string | null = null;
let heldReviewScopeKey: string | null = null;
let heldReview: ReviewShare | undefined;
let heldNotifications: NotificationsShare | undefined;

function clearHeldShares(): void {
    heldReviewScopeKey = null;
    heldReview = undefined;
    heldNotifications = undefined;
}

function syncHeldIdentity(
    userId: string | null,
    permissionKey: string | null,
): void {
    if (heldUserId === userId && heldPermissionKey === permissionKey) {
        return;
    }

    heldUserId = userId;
    heldPermissionKey = permissionKey;
    clearHeldShares();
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
    syncHeldIdentity(userId, permissionKey);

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
 * Returns the deferred notifications share, or the last one for this user and
 * permission set while Inertia reloads it.
 */
export function heldNotificationsShare(
    userId: string | null,
    permissionKey: string | null,
    notifications: NotificationsShare | undefined,
): NotificationsShare | undefined {
    syncHeldIdentity(userId, permissionKey);

    if (userId === null || permissionKey === null) {
        return notifications;
    }

    if (notifications !== undefined) {
        heldNotifications = notifications;
    }

    return notifications ?? heldNotifications;
}

/**
 * Writes a confirmed unread count into the held share so the next visit does
 * not restore the count from before mark-read.
 */
export function rememberHeldNotificationsUnreadCount(
    userId: string | null,
    permissionKey: string | null,
    unreadCount: number,
): void {
    syncHeldIdentity(userId, permissionKey);

    if (userId === null || permissionKey === null) {
        return;
    }

    heldNotifications = {
        unread_count: unreadCount,
        sound_enabled: heldNotifications?.sound_enabled ?? false,
    };
}

/** Clears the cache between unit tests. */
export function resetHeldSharedBadges(): void {
    heldUserId = null;
    heldPermissionKey = null;
    clearHeldShares();
}
