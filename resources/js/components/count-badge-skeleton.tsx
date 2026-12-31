import { useTranslation } from 'react-i18next';
import { cn } from '@/lib/utils';

type CountBadgeSkeletonProps = {
    className?: string;
    'data-test'?: string;
    /** When true, the parent already exposes status; hide this from assistive tech. */
    decorative?: boolean;
};

/**
 * Fixed-width pill shown while a deferred count is still unknown. Pulses unless
 * the user prefers reduced motion.
 */
export function CountBadgeSkeleton({
    className,
    'data-test': dataTest,
    decorative = false,
}: CountBadgeSkeletonProps) {
    const { t } = useTranslation();

    return (
        <span
            data-test={dataTest}
            className={cn(
                'inline-block h-5 min-w-5 shrink-0 animate-pulse rounded-full bg-muted motion-reduce:animate-none',
                className,
            )}
            {...(decorative
                ? { 'aria-hidden': true as const }
                : {
                      role: 'status' as const,
                      'aria-busy': true as const,
                      'aria-label': t('a11y.loading'),
                  })}
        />
    );
}
