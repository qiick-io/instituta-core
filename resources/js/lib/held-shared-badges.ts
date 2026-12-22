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
let heldReviewScopeKey: string | null = null;
let heldReview: ReviewShare | undefined;
let heldNotifications: NotificationsShare | undefined;

function syncHeldUser(userId: string | null): void {
    if (heldUserId === userId) {
        return;
    }

    heldUserId = userId;
    heldReviewScopeKey = null;
    heldReview = undefined;
    heldNotifications = undefined;
}

/**
 * Returns the deferred review counts, or the last ones for this user and scope
 * while Inertia reloads them.
 */
export function heldReviewShare(
    userId: string | null,
    scopeKey: string | null,
    review: ReviewShare | undefined,
): ReviewShare | undefined {
    syncHeldUser(userId);

    if (userId === null || scopeKey === null) {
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
 * Returns the deferred notifications share, or the last one for this user while
 * Inertia reloads it.
 */
export function heldNotificationsShare(
    userId: string | null,
    notifications: NotificationsShare | undefined,
): NotificationsShare | undefined {
    syncHeldUser(userId);

    if (notifications !== undefined) {
        heldNotifications = notifications;
    }

    return notifications ?? heldNotifications;
}

/** Clears the cache between unit tests. */
export function resetHeldSharedBadges(): void {
    heldUserId = null;
    heldReviewScopeKey = null;
    heldReview = undefined;
    heldNotifications = undefined;
}
