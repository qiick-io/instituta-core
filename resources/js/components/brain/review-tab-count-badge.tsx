import { Badge } from '@/components/ui/badge';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';

type ReviewTabCountBadgeProps = {
    count: number;
    isCountPending: boolean;
};

/**
 * Count pill on a review view tab. Always reserves badge width so deferred
 * Inertia counts do not shift the tab row when they arrive.
 */
export function ReviewTabCountBadge({
    count,
    isCountPending,
}: ReviewTabCountBadgeProps) {
    return (
        <Badge
            data-test="review-tab-count-badge"
            variant="secondary"
            className={cn(
                'min-w-5 rounded-full px-1.5 tabular-nums',
                isCountPending && 'text-muted-foreground',
            )}
            aria-busy={isCountPending || undefined}
        >
            {isCountPending ? formatNumber(0) : formatNumber(count)}
        </Badge>
    );
}
