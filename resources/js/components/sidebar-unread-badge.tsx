import { useTranslation } from 'react-i18next';
import { CountBadgeSkeleton } from '@/components/count-badge-skeleton';
import { Badge } from '@/components/ui/badge';
import { SidebarMenuBadge } from '@/components/ui/sidebar';
import { cn } from '@/lib/utils';

type SidebarUnreadBadgeProps = {
    count: number;
    isCountPlaceholder?: boolean;
    className?: string;
    'data-test'?: string;
    /**
     * When true, the badge is decorative (parent already announces the count).
     * Default: meaningful status with an accessible unread label.
     */
    decorative?: boolean;
};

/** The badge text: the count, capped at "99+". */
export function formatUnreadCount(count: number): string {
    if (count <= 0) {
        return '';
    }

    return count > 99 ? '99+' : String(count);
}

/**
 * Unread count pill for sidebar nav items (chat, notifications).
 * Uses shadcn SidebarMenuBadge + Badge; keep as a sibling of SidebarMenuButton.
 */
export function SidebarUnreadBadge({
    count,
    isCountPlaceholder = false,
    className,
    'data-test': dataTest,
    decorative = false,
}: SidebarUnreadBadgeProps) {
    const { t } = useTranslation();

    if (count <= 0 && !isCountPlaceholder) {
        return null;
    }

    if (isCountPlaceholder) {
        return (
            <SidebarMenuBadge
                data-test={dataTest}
                className={cn(
                    'top-1/2 right-2 -translate-y-1/2 p-0 group-data-[collapsible=icon]:-top-1 group-data-[collapsible=icon]:-right-1 group-data-[collapsible=icon]:flex group-data-[collapsible=icon]:translate-y-0 peer-data-[size=default]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=default]/menu-button:-top-1 peer-data-[size=lg]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=lg]/menu-button:-top-1 peer-data-[size=sm]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=sm]/menu-button:-top-1',
                    className,
                )}
            >
                <CountBadgeSkeleton decorative={decorative} />
            </SidebarMenuBadge>
        );
    }

    return (
        <SidebarMenuBadge
            data-test={dataTest}
            className={cn(
                'top-1/2 right-2 -translate-y-1/2 p-0 group-data-[collapsible=icon]:-top-1 group-data-[collapsible=icon]:-right-1 group-data-[collapsible=icon]:flex group-data-[collapsible=icon]:translate-y-0 peer-data-[size=default]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=default]/menu-button:-top-1 peer-data-[size=lg]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=lg]/menu-button:-top-1 peer-data-[size=sm]/menu-button:top-1/2 group-data-[collapsible=icon]:peer-data-[size=sm]/menu-button:-top-1',
                className,
            )}
            {...(decorative
                ? { 'aria-hidden': true as const }
                : {
                      role: 'status' as const,
                      'aria-label': t('a11y.unreadCount', { count }),
                  })}
        >
            <Badge
                variant="destructive"
                className="h-5 min-w-5 rounded-full px-1 text-xs leading-none font-semibold tabular-nums"
            >
                {formatUnreadCount(count)}
            </Badge>
        </SidebarMenuBadge>
    );
}
