import { CountBadgeSkeleton } from '@/components/count-badge-skeleton';
import { Badge } from '@/components/ui/badge';
import { formatNumber } from '@/lib/format';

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
            <CountBadgeSkeleton data-test="review-tab-count-badge-skeleton" />
        );
    }

    return (
        <Badge
            data-test="review-tab-count-badge"
            variant="secondary"
            className="min-w-5 rounded-full px-1.5 tabular-nums"
        >
            {formatNumber(count)}
        </Badge>
    );
}
