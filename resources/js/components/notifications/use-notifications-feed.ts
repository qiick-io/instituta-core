import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { notifyNotificationsUpdated } from '@/lib/notifications-api';
import type {
    NotificationItem,
    NotificationsSource,
} from '@/lib/notifications-api';
import { toast } from '@/lib/toast';

type ReadChange = {
    id: string | null;
    isRead: boolean;
    unreadDelta: number;
};

type FeedState = {
    items: NotificationItem[];
    nextPage: number | null;
    loadingPage: number | null;
    failedPage: number | null;
};

const EMPTY_FEED: FeedState = {
    items: [],
    nextPage: null,
    loadingPage: 1,
    failedPage: null,
};

/** Source rows remain authoritative until a write confirms its read state. */
function applyReadChange(items: NotificationItem[], change: ReadChange) {
    return items.map((item) =>
        (change.id === null || item.id === change.id) &&
        item.isRead !== change.isRead
            ? { ...item, isRead: change.isRead }
            : item,
    );
}

/**
 * Loads and retries pages, discards superseded requests, and serializes
 * read-state writes so the last server count always belongs to the last write.
 */
export function useNotificationsFeed({
    source,
    isOpen,
    reloadToken,
    onUnreadCountChange,
    onPendingUnreadDeltaChange,
}: {
    source: NotificationsSource;
    isOpen: boolean;
    reloadToken: number;
    onUnreadCountChange: (count: number) => void;
    onPendingUnreadDeltaChange?: (delta: number) => void;
}) {
    const { t, i18n } = useTranslation();
    const [feed, setFeed] = useState<FeedState>(EMPTY_FEED);
    const [pendingChanges, setPendingChanges] = useState<ReadChange[]>([]);
    const pendingChangesRef = useRef<ReadChange[]>([]);
    const loadRequestRef = useRef<AbortController | null>(null);
    const writesRef = useRef(Promise.resolve());

    const loadPage = useCallback(
        async (page: number) => {
            loadRequestRef.current?.abort();
            const request = new AbortController();
            loadRequestRef.current = request;
            setFeed((current) => ({ ...current, loadingPage: page }));

            try {
                while (!request.signal.aborted) {
                    const writes = writesRef.current;
                    await writes;

                    if (request.signal.aborted) {
                        return;
                    }

                    const result = source.fetchNotificationsPage
                        ? await source.fetchNotificationsPage(page)
                        : {
                              items: await source.fetchNotifications(),
                              nextPage: null,
                          };

                    if (writes !== writesRef.current) {
                        // This response could predate a read-state change.
                        continue;
                    }

                    if (!request.signal.aborted) {
                        setFeed((current) => {
                            const items = page === 1 ? [] : current.items;
                            const itemsById = new Map(
                                [...items, ...result.items].map((item) => [
                                    item.id,
                                    item,
                                ]),
                            );

                            return {
                                items: [...itemsById.values()],
                                nextPage: result.nextPage,
                                loadingPage: null,
                                failedPage: null,
                            };
                        });
                    }

                    return;
                }
            } catch {
                if (!request.signal.aborted) {
                    setFeed((current) => ({
                        ...current,
                        loadingPage: null,
                        failedPage: page,
                    }));
                }
            } finally {
                if (loadRequestRef.current === request) {
                    loadRequestRef.current = null;
                }
            }
        },
        [source],
    );

    useEffect(() => {
        if (!isOpen) {
            return;
        }

        void loadPage(1);

        return () => loadRequestRef.current?.abort();
    }, [isOpen, loadPage, reloadToken, i18n.language]);

    const onReadChange = (id: string | null, isRead: boolean): void => {
        if (pendingChangesRef.current.some((change) => change.id === id)) {
            return;
        }

        const markUnread = source.markUnread;

        if (!isRead && (id === null || !markUnread)) {
            return;
        }

        const change: ReadChange = {
            id,
            isRead,
            unreadDelta: id === null ? 0 : isRead ? -1 : 1,
        };
        const updatePendingChanges = (changes: ReadChange[]) => {
            pendingChangesRef.current = changes;
            setPendingChanges(changes);
            onPendingUnreadDeltaChange?.(
                changes.reduce(
                    (delta, pending) => delta + pending.unreadDelta,
                    0,
                ),
            );
        };
        updatePendingChanges([...pendingChangesRef.current, change]);

        const write = async () => {
            try {
                const count =
                    id !== null && !isRead && markUnread
                        ? await markUnread([id])
                        : await source.markRead(id === null ? 'all' : [id]);
                setFeed((current) => ({
                    ...current,
                    items: applyReadChange(current.items, change),
                }));
                onUnreadCountChange(count);
                notifyNotificationsUpdated();
            } catch {
                toast.error(
                    t('notifications.updateFailed', {
                        defaultValue: 'The notification could not be updated.',
                    }),
                );
            } finally {
                updatePendingChanges(
                    pendingChangesRef.current.filter(
                        (pending) => pending !== change,
                    ),
                );
            }
        };

        // Start the first write synchronously so document navigation can
        // carry it with fetch's keepalive. Only later writes wait their turn.
        writesRef.current =
            pendingChangesRef.current.length === 1
                ? write()
                : writesRef.current.then(write);
    };

    return {
        ...feed,
        items: pendingChanges
            .filter((change) => change.id !== null)
            .reduce(applyReadChange, feed.items),
        isMutating: pendingChanges.length > 0,
        loadPage: (page: number) => {
            if (!loadRequestRef.current) {
                void loadPage(page);
            }
        },
        onReadChange,
    };
}
