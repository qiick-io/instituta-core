import { getInitialPageFromDOM } from '@inertiajs/core';
import {
    CheckCircle2,
    CircleHelp,
    FilePenLine,
    KeyRound,
    ListChecks,
    Smartphone,
    Snowflake,
    XCircle,
} from 'lucide-react';
import {
    createNotificationsSource,
    unknownNotificationItem,
} from '@/lib/notifications-api';
import type {
    DatabaseNotificationRow,
    NotificationItem,
} from '@/lib/notifications-api';
import { formatDateTime } from '@/lib/format';
import { rememberHeldNotificationsUnreadCount } from '@/lib/held-shared-badges';
import i18n from '@/lib/i18n';
import notifications from '@/routes/notifications';
import { index as sources } from '@/routes/repositories';

type SharedNotificationProps = {
    auth?: {
        user?: { id?: string; timezone?: string | null };
    };
    notifications?: {
        unread_count: number;
        sound_enabled: boolean;
        resolved_at?: string;
    };
};

/**
 * Current shared Inertia props outside React. `@inertiajs/core` keeps the live
 * page on `history.state` after the first visit; the DOM script is the bootstrap.
 */
function sharedProps(): SharedNotificationProps {
    if (typeof window !== 'undefined') {
        const fromHistory = (
            window.history.state as {
                page?: { props?: SharedNotificationProps };
            } | null
        )?.page?.props;

        if (fromHistory) {
            return fromHistory;
        }
    }

    return (
        getInitialPageFromDOM<{ props: SharedNotificationProps }>('app')
            ?.props ?? {}
    );
}

/**
 * Account IANA zone from shared Inertia props (browser zone when unset).
 */
function accountTimeZone(): string | null {
    return sharedProps().auth?.user?.timezone ?? null;
}

/**
 * Writes a server-confirmed unread count into the held sidebar share so the
 * next Inertia visit does not restore the count from before mark-read.
 */
function rememberConfirmedUnreadCount(unreadCount: number): void {
    const props = sharedProps();

    rememberHeldNotificationsUnreadCount(
        props.auth?.user?.id ?? null,
        unreadCount,
        props.notifications,
    );
}

/** Server `ProposalStatusEnum` values; anything else uses the generic fallback. */
const PROPOSAL_STATUS_KEYS = new Set(['open', 'accepted', 'rejected']);

/**
 * Localised proposal status for notification titles. Never interpolates the raw
 * enum (`accepted` / `rejected` / `open`); unknown values use a generic label.
 */
export function localisedProposalStatus(status: string): string {
    if (PROPOSAL_STATUS_KEYS.has(status)) {
        return i18n.t(`brain.proposals.status.${status}`);
    }

    return i18n.t('notifications.types.proposalResolved.statusFallback');
}

/**
 * Sync failure codes stored on `SyncFailedNotification` (SourceSyncService).
 * Free-text reasons (for example a human freeze note mis-routed into the
 * payload) stay as written; snake_case codes never appear raw in the drawer.
 */
const SYNC_FAILURE_REASON_KEYS = new Set([
    'sync_failed',
    'sync_not_supported',
    'quota_exceeded',
    'denylist_hit',
    'auth_required',
    'database_connection_lost',
    'sync_in_progress',
    'sync_restarting',
]);

const SERVER_REASON_CODE = /^[a-z][a-z0-9_]{0,63}$/;

/**
 * Localised sync-failure reason for the notification body.
 */
export function localisedSyncFailureReason(reason: string): string {
    if (reason === '') {
        return i18n.t('notifications.reasons.generic');
    }

    if (SYNC_FAILURE_REASON_KEYS.has(reason)) {
        return i18n.t(`notifications.reasons.${reason}`);
    }

    if (SERVER_REASON_CODE.test(reason)) {
        return i18n.t('notifications.reasons.generic');
    }

    return reason;
}

/**
 * Maps Instituta notification types to drawer items (icons, i18n titles, links).
 * Titles and bodies stay out of the database payload so en/it/de stay in locales.
 * Unknown types use {@link unknownNotificationItem}, never raw server copy.
 */
export function toNotificationItem(
    row: DatabaseNotificationRow,
): NotificationItem {
    const type = typeof row.data.type === 'string' ? row.data.type : 'unknown';
    const sourceName =
        typeof row.data.source_name === 'string' ? row.data.source_name : '';
    const proposalTitle =
        typeof row.data.title === 'string' ? row.data.title : '';
    const keyName =
        typeof row.data.key_name === 'string' ? row.data.key_name : '';
    const connectionName =
        typeof row.data.credential_name === 'string'
            ? row.data.credential_name
            : '';
    const connectionId =
        typeof row.data.git_credential_id === 'string'
            ? row.data.git_credential_id
            : '';
    const phoneLabel = typeof row.data.label === 'string' ? row.data.label : '';
    const reason = typeof row.data.reason === 'string' ? row.data.reason : '';
    const status = typeof row.data.status === 'string' ? row.data.status : '';
    const expiresAt =
        typeof row.data.expires_at === 'string' ? row.data.expires_at : '';
    const reference =
        typeof row.data.reference === 'string' ? row.data.reference : '';
    const url = typeof row.data.url === 'string' ? row.data.url : null;
    // Older notifications can still carry the Integrations URL without a connection ID in its query.
    const link =
        type === 'git_credential_expiring' && connectionId
            ? sources.url({ query: { tab: 'connections', edit: connectionId } })
            : url;

    const mapping: Record<
        string,
        {
            icon: NotificationItem['icon'];
            title: string;
            body?: string;
        }
    > = {
        sync_finished: {
            icon: CheckCircle2,
            title: i18n.t('notifications.types.syncFinished.title', {
                name: sourceName,
            }),
            body: i18n.t('notifications.types.syncFinished.body', {
                count: row.data.items_upserted ?? 0,
            }),
        },
        sync_failed: {
            icon: XCircle,
            title: i18n.t('notifications.types.syncFailed.title', {
                name: sourceName,
            }),
            body: i18n.t('notifications.types.syncFailed.body', {
                reason: localisedSyncFailureReason(reason),
            }),
        },
        proposal_opened: {
            icon: FilePenLine,
            title: i18n.t('notifications.types.proposalOpened.title'),
            body: i18n.t('notifications.types.proposalOpened.body', {
                title: proposalTitle,
            }),
        },
        gap_reported: {
            icon: CircleHelp,
            title: i18n.t('notifications.types.gapReported.title'),
            body: i18n.t('notifications.types.gapReported.body', {
                title: proposalTitle,
            }),
        },
        gap_answered: {
            icon: CircleHelp,
            title: i18n.t('notifications.types.gapAnswered.title'),
            body: proposalTitle,
        },
        proposal_resolved: {
            icon: FilePenLine,
            title: i18n.t('notifications.types.proposalResolved.title', {
                status: localisedProposalStatus(status),
            }),
            body: i18n.t('notifications.types.proposalResolved.body', {
                title: proposalTitle,
            }),
        },
        api_key_expiring: {
            icon: KeyRound,
            title: i18n.t('notifications.types.apiKeyExpiring.title', {
                name: keyName,
            }),
            body: i18n.t('notifications.types.apiKeyExpiring.body', {
                expiresAt: formatDateTime(
                    expiresAt,
                    { dateStyle: 'medium', timeStyle: 'short' },
                    i18n.language,
                    accountTimeZone(),
                ),
            }),
        },
        git_credential_expiring: {
            icon: KeyRound,
            title: i18n.t('notifications.types.gitCredentialExpiring.title', {
                name: connectionName,
            }),
        },
        decisions_prepared: {
            icon: ListChecks,
            title: i18n.t('notifications.types.decisionsPrepared.title', {
                count: Number(row.data.count ?? 0),
            }),
            body: i18n.t('notifications.types.decisionsPrepared.body', {
                reference,
            }),
        },
        review_decisions_unapplied: {
            icon: ListChecks,
            title: i18n.t('notifications.types.reviewDecisionsUnapplied.title'),
            body: i18n.t('notifications.types.reviewDecisionsUnapplied.body', {
                reference,
            }),
        },
        phone_added: {
            icon: Smartphone,
            title: i18n.t('notifications.types.phoneAdded.title'),
            body: i18n.t('notifications.types.phoneAdded.body', {
                phone: phoneLabel,
            }),
        },
        phone_taken_over: {
            icon: Smartphone,
            title: i18n.t('notifications.types.phoneTakenOver.title'),
            body: i18n.t('notifications.types.phoneTakenOver.body', {
                phone: phoneLabel,
            }),
        },
        freeze_activated: {
            icon: Snowflake,
            title: i18n.t('notifications.types.freezeActivated.title'),
        },
    };

    const mapped = mapping[type];

    if (mapped === undefined) {
        return unknownNotificationItem(row);
    }

    return {
        id: row.id,
        icon: mapped.icon,
        title: mapped.title || i18n.t('notifications.untitled'),
        body: mapped.body,
        link,
        time: row.created_at,
        isRead: row.read_at !== null,
    };
}

const laravelNotificationsSource = createNotificationsSource(
    {
        index: notifications.index(),
        unreadCount: notifications.unreadCount(),
        read: notifications.read(),
        unread: notifications.unread(),
    },
    toNotificationItem,
);

/** Shared notifications source for the sidebar bell (Laravel contract + Wayfinder). */
export const notificationsSource = {
    ...laravelNotificationsSource,
    fetchUnreadCount: async () => {
        const unreadCount = await laravelNotificationsSource.fetchUnreadCount();
        rememberConfirmedUnreadCount(unreadCount);

        return unreadCount;
    },
    markRead: async (notificationIds: string[] | 'all') => {
        const unreadCount =
            await laravelNotificationsSource.markRead(notificationIds);
        rememberConfirmedUnreadCount(unreadCount);

        return unreadCount;
    },
    markUnread: async (notificationIds: string[]) => {
        const markUnread = laravelNotificationsSource.markUnread;

        if (markUnread === undefined) {
            throw new Error('The unread endpoint is missing.');
        }

        const unreadCount = await markUnread(notificationIds);
        rememberConfirmedUnreadCount(unreadCount);

        return unreadCount;
    },
};
