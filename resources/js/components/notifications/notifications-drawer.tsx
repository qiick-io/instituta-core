import { BellOff, CheckCheck } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { PageLoadState } from '@/components/admin/page-load-state';
import { NotificationRow } from '@/components/notifications/notification-row';
import { useNotificationsFeed } from '@/components/notifications/use-notifications-feed';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { ItemGroup } from '@/components/ui/item';
import { ScrollArea } from '@/components/ui/scroll-area';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { Spinner } from '@/components/ui/spinner';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { resolveAccountTimeZone } from '@/lib/format';
import type { DateTimePreferences } from '@/lib/format';
import type { NotificationsSource } from '@/lib/notifications-api';

type NotificationsDrawerProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** A SheetTrigger, optionally wrapped in its sidebar menu. */
    trigger?: ReactNode;
    source: NotificationsSource;
    unreadCount?: number;
    onUnreadCountChange: (count: number) => void;
    onPendingUnreadDeltaChange?: (delta: number) => void;
    /** Bumped by the bell when a notification arrives live. */
    reloadToken?: number;
    /** Account IANA zone from auth.user.timezone, with a browser fallback. */
    timeZone?: string | null;
    dateTimePreferences?: DateTimePreferences;
};

const DAY_IN_MILLISECONDS = 86_400_000;
const MINUTE_IN_MILLISECONDS = 60_000;

/** Project a calendar day onto UTC solely to compare days across DST changes. */
function calendarDay(formatter: Intl.DateTimeFormat, instant: number): number {
    if (!Number.isFinite(instant)) {
        return Number.NaN;
    }

    const parts = formatter.formatToParts(instant);
    const year = parts.find((part) => part.type === 'year')?.value;
    const month = parts.find((part) => part.type === 'month')?.value;
    const day = parts.find((part) => part.type === 'day')?.value;

    return Date.parse(`${year?.padStart(4, '0')}-${month}-${day}T00:00:00Z`);
}

/** Compact feedback for a finished empty query, with a way out of Unread. */
function NotificationsEmptyState({
    isUnreadFilter,
    onShowAll,
}: {
    isUnreadFilter: boolean;
    onShowAll: () => void;
}) {
    const { t } = useTranslation();

    return (
        <Empty className="gap-3 border p-4 md:p-4">
            <EmptyHeader>
                <EmptyMedia
                    variant="icon"
                    className="bg-primary/10 text-primary"
                >
                    <BellOff aria-hidden="true" />
                </EmptyMedia>
                <EmptyTitle>
                    {isUnreadFilter
                        ? t('notifications.emptyUnread', {
                              defaultValue: 'No unread notifications',
                          })
                        : t('notifications.emptyTitle', {
                              defaultValue: 'You’re all caught up',
                          })}
                </EmptyTitle>
                {!isUnreadFilter && (
                    <EmptyDescription>
                        {t('notifications.empty')}
                    </EmptyDescription>
                )}
            </EmptyHeader>
            {isUnreadFilter && (
                <EmptyContent>
                    <Button type="button" variant="ghost" onClick={onShowAll}>
                        {t('notifications.showAll', {
                            defaultValue: 'Show all',
                        })}
                    </Button>
                </EmptyContent>
            )}
        </Empty>
    );
}

/** Notification history grouped by the account's day, with recoverable page loads. */
export function NotificationsDrawer({
    open,
    onOpenChange,
    trigger,
    source,
    unreadCount,
    onUnreadCountChange,
    onPendingUnreadDeltaChange,
    reloadToken = 0,
    timeZone,
    dateTimePreferences,
}: NotificationsDrawerProps) {
    const { t } = useTranslation();
    const [filter, setFilter] = useState('all');
    const [now, setNow] = useState(Date.now);
    const resultsRef = useRef<HTMLDivElement>(null);
    const hasLoadFocusRef = useRef(false);
    const {
        items,
        nextPage,
        loadingPage,
        failedPage,
        isMutating,
        loadPage,
        onReadChange,
    } = useNotificationsFeed({
        source,
        isOpen: open,
        reloadToken,
        onUnreadCountChange,
        onPendingUnreadDeltaChange,
    });
    const isUnreadFilter = filter === 'unread';
    const filteredItems = isUnreadFilter
        ? items.filter((item) => !item.isRead)
        : items;
    const hasUnread =
        unreadCount === undefined
            ? items.some((item) => !item.isRead)
            : unreadCount > 0;
    const isLoading = loadingPage !== null;
    const canLoadMore =
        nextPage !== null && (!isUnreadFilter || unreadCount !== 0);
    const shouldShowEmpty =
        !isLoading && failedPage === null && filteredItems.length === 0;
    const isEmptyUnread = isUnreadFilter && !canLoadMore;
    const dayFormatter = new Intl.DateTimeFormat('en', {
        calendar: 'iso8601',
        numberingSystem: 'latn',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        timeZone: resolveAccountTimeZone(timeZone),
    });
    const today = calendarDay(dayFormatter, now);
    const yesterday = today - DAY_IN_MILLISECONDS;
    const groups = Object.groupBy(filteredItems, (item) => {
        const day = calendarDay(dayFormatter, Date.parse(item.time));

        if (day >= today) {
            return 'today';
        }

        return day === yesterday ? 'yesterday' : 'earlier';
    });
    const sections = [
        {
            key: 'today',
            label: t('notifications.today', { defaultValue: 'Today' }),
        },
        {
            key: 'yesterday',
            label: t('notifications.yesterday', { defaultValue: 'Yesterday' }),
        },
        {
            key: 'earlier',
            label: t('notifications.earlier', { defaultValue: 'Earlier' }),
        },
    ] as const;

    useEffect(() => {
        if (!open) {
            return;
        }

        const refreshClock = () => setNow(Date.now());
        const openTimer = window.setTimeout(refreshClock);
        const minuteTimer = window.setInterval(
            refreshClock,
            MINUTE_IN_MILLISECONDS,
        );

        return () => {
            window.clearTimeout(openTimer);
            window.clearInterval(minuteTimer);
        };
    }, [open]);

    useEffect(() => {
        if (
            open &&
            !isLoading &&
            failedPage === null &&
            hasLoadFocusRef.current
        ) {
            hasLoadFocusRef.current = false;

            if (document.activeElement === document.body) {
                resultsRef.current?.focus();
            }
        }
    }, [open, isLoading, failedPage]);

    const requestPage = (page: number) => {
        hasLoadFocusRef.current = true;
        loadPage(page);
    };

    const renderFailure = (page: number) => (
        <PageLoadState
            state={loadingPage === page ? 'retrying' : 'error'}
            description={t('notifications.loadFailed')}
            onRetry={() => requestPage(page)}
        />
    );

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            {trigger}
            <SheetContent side="right" className="w-full sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>{t('notifications.title')}</SheetTitle>
                    <SheetDescription>
                        {t('notifications.description')}
                    </SheetDescription>
                </SheetHeader>

                <div className="flex flex-wrap items-center justify-between gap-2 px-4 pb-2">
                    <ToggleGroup
                        type="single"
                        size="sm"
                        variant="outline"
                        value={filter}
                        onValueChange={(value) => {
                            if (value) {
                                setFilter(value);
                            }
                        }}
                        aria-label={t('notifications.filter', {
                            defaultValue: 'Filter notifications',
                        })}
                    >
                        <ToggleGroupItem value="all">
                            {t('notifications.all', { defaultValue: 'All' })}
                        </ToggleGroupItem>
                        <ToggleGroupItem value="unread">
                            {t('notifications.unread', {
                                defaultValue: 'Unread',
                            })}
                        </ToggleGroupItem>
                    </ToggleGroup>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        disabled={isMutating || isLoading || !hasUnread}
                        onClick={() => onReadChange(null, true)}
                        data-test="notifications-mark-all-read"
                    >
                        <CheckCheck aria-hidden="true" />
                        {t('notifications.markAllRead')}
                    </Button>
                </div>

                <ScrollArea className="min-h-0 flex-1">
                    <div
                        ref={resultsRef}
                        tabIndex={-1}
                        role="region"
                        aria-label={t('notifications.title')}
                        aria-busy={isLoading}
                        className="space-y-3 px-4 pb-4 focus-visible:-outline-offset-2 focus-visible:outline-ring"
                    >
                        {loadingPage === 1 &&
                            failedPage !== 1 &&
                            (items.length === 0 ? (
                                <PageLoadState state="loading" layout="list" />
                            ) : (
                                <Spinner
                                    aria-label={t('notifications.loading')}
                                    className="mx-auto"
                                />
                            ))}
                        {failedPage === 1 && renderFailure(1)}

                        {shouldShowEmpty &&
                            (!isUnreadFilter || isEmptyUnread) && (
                                <NotificationsEmptyState
                                    isUnreadFilter={isEmptyUnread}
                                    onShowAll={() => {
                                        resultsRef.current?.focus();
                                        setFilter('all');
                                    }}
                                />
                            )}

                        {sections.map(({ key, label }) => {
                            const sectionItems = groups[key];

                            if (!sectionItems?.length) {
                                return null;
                            }

                            return (
                                <section key={key} aria-label={label}>
                                    <h3 className="sticky top-0 z-20 bg-background py-1 text-xs font-medium text-muted-foreground">
                                        {label}
                                    </h3>
                                    <ItemGroup className="gap-2">
                                        {sectionItems.map((item) => (
                                            <NotificationRow
                                                key={item.id}
                                                notification={item}
                                                now={now}
                                                timeZone={timeZone}
                                                dateTimePreferences={
                                                    dateTimePreferences
                                                }
                                                isMutating={isMutating}
                                                canMarkUnread={
                                                    source.markUnread !==
                                                    undefined
                                                }
                                                onNavigate={() => {
                                                    if (!item.isRead) {
                                                        onReadChange(
                                                            item.id,
                                                            true,
                                                        );
                                                    }

                                                    onOpenChange(false);
                                                }}
                                                onToggleRead={() => {
                                                    if (
                                                        isUnreadFilter ||
                                                        !source.markUnread
                                                    ) {
                                                        resultsRef.current?.focus();
                                                    }

                                                    onReadChange(
                                                        item.id,
                                                        !item.isRead,
                                                    );
                                                }}
                                            />
                                        ))}
                                    </ItemGroup>
                                </section>
                            );
                        })}

                        {shouldShowEmpty && isUnreadFilter && canLoadMore && (
                            <p className="text-sm text-muted-foreground">
                                {t('notifications.unreadPageEmpty', {
                                    defaultValue:
                                        'Load more to look for older unread notifications.',
                                })}
                            </p>
                        )}
                        {failedPage !== null &&
                            failedPage > 1 &&
                            renderFailure(failedPage)}
                        {canLoadMore && failedPage === null && (
                            <div className="flex justify-center">
                                <Button
                                    type="button"
                                    variant="outline"
                                    aria-disabled={isLoading || undefined}
                                    onClick={() => {
                                        if (!isLoading) {
                                            requestPage(nextPage);
                                        }
                                    }}
                                >
                                    {isLoading && (
                                        <Spinner aria-hidden="true" />
                                    )}
                                    {t('notifications.loadMore', {
                                        defaultValue: 'Load more',
                                    })}
                                </Button>
                            </div>
                        )}
                    </div>
                </ScrollArea>
            </SheetContent>
        </Sheet>
    );
}
