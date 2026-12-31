import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

type CountBadgeSkeletonProps = {
    variant?: 'secondary' | 'destructive';
    className?: string;
    'data-test'?: string;
    /** When true, the parent already exposes status; hide this shell from assistive tech. */
    decorative?: boolean;
};

const countBadgeShellClassName: Record<
    NonNullable<CountBadgeSkeletonProps['variant']>,
    string
> = {
    secondary: 'min-w-5 rounded-full px-1.5 tabular-nums text-xs leading-none',
    destructive:
        'h-5 min-w-5 rounded-full px-1 text-xs leading-none font-semibold tabular-nums',
};

/**
 * Fixed-size count pill placeholder while a deferred total is still unknown.
 * Mirrors the registry count badges (two-digit min width) without showing a
 * misleading zero.
 */
export function CountBadgeSkeleton({
    variant = 'secondary',
    className,
    'data-test': dataTest,
    decorative = false,
}: CountBadgeSkeletonProps) {
    const { t } = useTranslation();

    return (
        <Badge
            data-test={dataTest}
            variant={variant}
            className={cn(countBadgeShellClassName[variant], className)}
            {...(decorative
                ? { 'aria-hidden': true as const }
                : {
                      role: 'status' as const,
                      'aria-busy': true as const,
                      'aria-label': t('a11y.loading'),
                  })}
        >
            <span className="relative inline-flex min-w-[2ch] justify-center">
                <span className="invisible select-none" aria-hidden>
                    99
                </span>
                <span
                    className="absolute inset-0 animate-pulse rounded-full bg-muted motion-reduce:animate-none"
                    aria-hidden
                />
            </span>
        </Badge>
    );
}

export { countBadgeShellClassName };
