import { useTranslation } from 'react-i18next';
import type { LessonOutcomeReport } from '@/components/dashboard/brain-stats';
import { formatDateTime } from '@/lib/format';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Button } from '@/components/ui/button';
import { Link } from '@inertiajs/react';
import explorerRoutes from '@/routes/explorer';

const NOT_HELPED_OUTCOMES = new Set([
    'not_helped',
    'repeated',
    'new_mistake',
]);

type OutcomeFilter = 'helped' | 'applied' | 'not_helped';

/** Opens recent outcome reports when a non-zero recall count is clicked. */
export function LessonImpactOutcomeCell({
    count,
    filter,
    reports,
}: {
    count: number;
    filter: OutcomeFilter;
    reports: LessonOutcomeReport[];
}) {
    const { t } = useTranslation();

    if (count === 0) {
        return <span className="tabular-nums">0</span>;
    }

    const filtered = reports.filter((report) =>
        filter === 'not_helped'
            ? NOT_HELPED_OUTCOMES.has(report.outcome)
            : report.outcome === filter,
    );

    return (
        <Popover>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    variant="link"
                    className="h-auto p-0 font-normal tabular-nums"
                >
                    {count}
                </Button>
            </PopoverTrigger>
            <PopoverContent
                align="end"
                className="w-sm max-w-md space-y-3 p-3"
            >
                <p className="text-sm font-medium">
                    {t('dashboard.value.outcomeReportsTitle')}
                </p>
                {filtered.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('dashboard.value.outcomeReportsEmpty')}
                    </p>
                ) : (
                    <ul className="max-h-64 space-y-3 overflow-y-auto text-sm">
                        {filtered.map((report) => (
                            <li
                                key={`${report.recorded_on}-${report.outcome}-${report.task_stable_key ?? 'session'}`}
                                className="space-y-1 border-b border-border pb-2 last:border-0 last:pb-0"
                            >
                                <p className="text-muted-foreground">
                                    {formatDateTime(report.recorded_on, {
                                        dateStyle: 'medium',
                                    })}{' '}
                                    ·{' '}
                                    {t(
                                        `brain.proposals.lesson.activities.${report.activity_type}`,
                                        {
                                            defaultValue: report.activity_type,
                                        },
                                    )}
                                </p>
                                <p>
                                    {t(
                                        `dashboard.value.outcomeKind.${report.outcome}`,
                                        {
                                            defaultValue: report.outcome,
                                        },
                                    )}
                                </p>
                                <p className="text-muted-foreground">
                                    {report.reason ??
                                        t(
                                            'dashboard.value.outcomeNoReason',
                                        )}
                                </p>
                                {report.task_stable_key ? (
                                    <Link
                                        href={explorerRoutes.show.url(
                                            report.task_stable_key,
                                        )}
                                        className="font-medium underline underline-offset-4"
                                    >
                                        {report.task_title ??
                                            report.task_stable_key}
                                    </Link>
                                ) : (
                                    <span className="text-muted-foreground">
                                        {t(
                                            'dashboard.value.outcomeNoTaskRecord',
                                        )}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </PopoverContent>
        </Popover>
    );
}