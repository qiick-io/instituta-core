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
    isCountSuppressed: boolean;
};

/**
 * Count pill on a review view tab. Skeleton reserves two-digit width while
 * deferred counts load; resolved badges grow naturally for longer totals.
 */
export function ReviewTabCountBadge({
    count,
    isCountPlaceholder,
    isCountSuppressed,
}: ReviewTabCountBadgeProps) {
    if (isCountSuppressed) {
        return null;
    }

    if (isCountPlaceholder) {
        return (
            <CountBadgeSkeleton
                data-test="review-tab-count-badge-skeleton"
                decorative
            />
        );
    }

    return (
        <Badge
            data-test="review-tab-count-badge"
            variant="secondary"
            className={cn(countBadgeShellClassName.secondary)}
        >
            {formatNumber(count)}
        </Badge>
    );
}
