import {
    CountBadgeSkeleton,
    countBadgeShellClassName,
} from '@/components/count-badge-skeleton';
import { Badge } from '@/components/ui/badge';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';

type ReviewTabCountBadgeProps = {
    count: number;
    isCountPlaceholder: boolean;
};

/**
 * Count pill on a review view tab. Always reserves badge width so deferred
 * Inertia counts do not shift the tab row when they arrive.
 */
export function ReviewTabCountBadge({
    count,
    isCountPlaceholder,
}: ReviewTabCountBadgeProps) {
    if (isCountPlaceholder) {
        return (
            <CountBadgeSkeleton
                data-test="review-tab-count-badge-skeleton"
                decorative
            />
        );
    }

    if (count <= 0) {
        return null;
    }

    return (
        <Badge
            data-test="review-tab-count-badge"
            variant="secondary"
            className={cn(countBadgeShellClassName.secondary)}
        >
            <span className="relative inline-flex min-w-[2ch] justify-center">
                <span className="invisible select-none" aria-hidden>
                    99
                </span>
                <span className="absolute inset-0 flex items-center justify-center">
                    {formatNumber(count)}
                </span>
            </span>
        </Badge>
    );
}
