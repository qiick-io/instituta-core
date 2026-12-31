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

/** Opens recent outcome reports when a non-zero recall count is clicked. */
export function LessonImpactOutcomeCell({
    count,
    reports,
}: {
    count: number;
    reports: LessonOutcomeReport[];
}) {
    const { t } = useTranslation();

    if (count === 0) {
        return <span className="tabular-nums">0</span>;
    }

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
                {reports.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('dashboard.value.outcomeReportsEmpty')}
                    </p>
                ) : (
                    <ul className="max-h-64 space-y-3 overflow-y-auto text-sm">
                        {reports.map((report) => (
                            <li
                                key={report.id}
                                className="space-y-1 border-b border-border pb-2 last:border-0 last:pb-0"
                            >
                                <p className="text-muted-foreground">
                                    {formatDateTime(
                                        `${report.recorded_on}T12:00:00.000Z`,
                                        {
                                            year: 'numeric',
                                            month: 'short',
                                            day: 'numeric',
                                            timeZone: 'UTC',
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