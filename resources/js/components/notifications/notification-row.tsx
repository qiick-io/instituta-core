import { Link } from '@inertiajs/react';
import {
    ArrowUpRight,
    Check,
    ChevronRight,
    Download,
    MailOpen,
} from 'lucide-react';
import type { MouseEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { HeaderIconButton } from '@/components/admin/header-icon-button';
import {
    Item,
    ItemContent,
    ItemDescription,
    ItemMedia,
    ItemTitle,
} from '@/components/ui/item';
import { formatDateTime, formatRelativeTime } from '@/lib/format';
import type { DateTimePreferences } from '@/lib/format';
import type { NotificationItem } from '@/lib/notifications-api';
import { cn } from '@/lib/utils';

const TONE_CLASSES = {
    success: 'bg-success/15 text-success',
    destructive: 'bg-destructive/15 text-destructive',
    warning: 'bg-warning/15 text-warning',
    info: 'bg-info/15 text-info',
};

/** The link covers the item. The sibling read action sits above it. */
const STRETCHED_LINK =
    'inline-flex min-w-0 scroll-mt-7 items-center gap-1 after:absolute after:inset-0 after:rounded-md focus-visible:outline-none';

/**
 * Payload links may navigate only to same-origin http(s) paths. External
 * origins are refused so a mapper cannot turn the drawer into an open redirect.
 */
function notificationDestination(link?: string | null): URL | null {
    if (!globalThis.location || !link?.trim()) {
        return null;
    }

    try {
        const destination = new URL(link, window.location.href);

        return (destination.protocol === 'https:' ||
            destination.protocol === 'http:') &&
            destination.origin === window.location.origin
            ? destination
            : null;
    } catch {
        return null;
    }
}

/** An outlined feed item with distinct navigation and read-state controls. */
export function NotificationRow({
    notification,
    now,
    timeZone,
    dateTimePreferences,
    isMutating,
    canMarkUnread,
    onNavigate,
    onToggleRead,
}: {
    notification: NotificationItem;
    now: number;
    timeZone?: string | null;
    dateTimePreferences?: DateTimePreferences;
    isMutating: boolean;
    canMarkUnread: boolean;
    onNavigate: () => void;
    onToggleRead: () => void;
}) {
    const { t, i18n } = useTranslation();
    const { link, icon: Icon, tone, time, isRead } = notification;
    const title = notification.title || t('notifications.untitled');
    const absoluteTime = formatDateTime(
        time,
        undefined,
        i18n.language,
        timeZone,
        dateTimePreferences,
    );
    const destination = notificationDestination(link);
    const isDocumentLink =
        notification.isDocumentLink || notification.isDownload;
    const NavigationIcon = isDocumentLink
        ? notification.isDownload
            ? Download
            : ArrowUpRight
        : ChevronRight;
    const ReadIcon = isRead ? MailOpen : Check;
    const readLabel = isRead
        ? t('notifications.markUnread')
        : t('notifications.markRead');

    const handleClick = (event: MouseEvent<Element>) => {
        if (
            !(
                event.metaKey ||
                event.ctrlKey ||
                event.shiftKey ||
                event.altKey ||
                event.defaultPrevented
            )
        ) {
            onNavigate();
        }
    };

    const linkedTitle = (
        <>
            <span className="min-w-0 wrap-anywhere">{title}</span>
            <NavigationIcon
                className="size-4 shrink-0 text-muted-foreground"
                aria-hidden="true"
            />
        </>
    );

    let titleContent = <span className="min-w-0 wrap-anywhere">{title}</span>;

    if (destination && link) {
        if (isDocumentLink) {
            titleContent = (
                <a
                    href={link}
                    download={notification.isDownload || undefined}
                    className={STRETCHED_LINK}
                    onClick={handleClick}
                >
                    {linkedTitle}
                </a>
            );
        } else {
            titleContent = (
                <Link
                    href={link}
                    className={STRETCHED_LINK}
                    onClick={handleClick}
                >
                    {linkedTitle}
                </Link>
            );
        }
    }

    return (
        <Item
            role="listitem"
            variant="outline"
            size="sm"
            className={cn(
                'relative flex-nowrap items-start gap-3 p-3 has-[a:focus-visible]:border-ring has-[a:focus-visible]:ring-[3px] has-[a:focus-visible]:ring-ring/50',
                destination && 'hover:bg-accent/50',
            )}
            data-unread={!isRead || undefined}
            data-test="notifications-item"
        >
            {Icon && (
                <ItemMedia
                    variant="icon"
                    className={tone && TONE_CLASSES[tone]}
                >
                    <Icon aria-hidden="true" />
                </ItemMedia>
            )}
            <ItemContent className="min-w-0">
                <ItemTitle className="max-w-full">
                    {!isRead && (
                        <>
                            <span
                                className="size-2 shrink-0 rounded-full bg-primary"
                                aria-hidden="true"
                            />
                            <span className="sr-only">
                                {t('notifications.unread', {
                                    defaultValue: 'Unread',
                                })}
                            </span>
                        </>
                    )}
                    {titleContent}
                </ItemTitle>
                {notification.body && (
                    <ItemDescription className="wrap-anywhere">
                        {notification.body}
                    </ItemDescription>
                )}
                {absoluteTime && (
                    <time
                        dateTime={time}
                        className="relative z-10 self-start text-xs text-muted-foreground"
                    >
                        {formatRelativeTime(time, i18n.language, now)}
                        <span className="sr-only">{`, ${absoluteTime}`}</span>
                    </time>
                )}
            </ItemContent>
            {(!isRead || canMarkUnread) && (
                <HeaderIconButton
                    type="button"
                    label={readLabel}
                    size="icon-sm"
                    className={cn(
                        'relative z-10 scroll-mt-7',
                        isMutating && 'pointer-events-none opacity-50',
                    )}
                    aria-disabled={isMutating || undefined}
                    onClick={() => {
                        if (isMutating) {
                            return;
                        }

                        onToggleRead();
                    }}
                    data-test={
                        isRead
                            ? 'notifications-mark-unread'
                            : 'notifications-mark-read'
                    }
                >
                    <ReadIcon aria-hidden="true" />
                </HeaderIconButton>
            )}
        </Item>
    );
}
