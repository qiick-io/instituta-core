import type { InertiaLinkProps } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon | null;
    isActive?: boolean;
    /** A count shown next to the item (open items to review); hidden when zero. */
    badgeCount?: number;
    /** Reserved sidebar badge while deferred review counts are still unknown. */
    isBadgeCountPending?: boolean;
    /** The path whose pages keep the item active, when it differs from `href` (Settings: `/settings`). */
    activePrefix?: string;
};
