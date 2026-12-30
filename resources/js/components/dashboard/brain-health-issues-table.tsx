import { Link } from '@inertiajs/react';
import { HeartPulse } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import type { DashboardHealthIssue } from '@/components/dashboard/dashboard-types';
import { Badge } from '@/components/ui/badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import explorerRoutes from '@/routes/explorer';

/**
 * Dashboard brain health (#231): issues from the last syncs with suggested fixes.
 * One table at every width inside `CardTableScroll`; the shared `Table` scroll
 * region scrolls horizontally on phones (app-ui list-page / dashboard standards).
 */
export function BrainHealthIssuesTable({
    issues,
}: {
    issues: DashboardHealthIssue[];
}) {
    const { t } = useTranslation();

    if (issues.length === 0) {
        return (
            <PageEmptyState
                icon={HeartPulse}
                title={t('dashboard.healthEmptyTitle')}
                description={t('dashboard.healthEmptyDescription')}
                compact
                className="border-0"
            />
        );
    }

    return (
        <Table
            className="w-full min-w-[40rem]"
            data-testid="brain-health-issues-table"
        >
            <TableHeader>
                <TableRow>
                    <TableHead className="w-[8.5rem]">
                        {t('dashboard.colSeverity')}
                    </TableHead>
                    <TableHead className="min-w-[14rem]">
                        {t('dashboard.colIssue')}
                    </TableHead>
                    <TableHead className="min-w-[14rem]">
                        {t('dashboard.colFix')}
                    </TableHead>
                </TableRow>
            </TableHeader>
            <TableBody className="[&_td]:align-top [&_td]:whitespace-normal">
                {issues.map((issue, index) => (
                    <TableRow key={`${issue.code}-${issue.path}-${index}`}>
                        <TableCell className="align-top">
                            <IssueBadge issue={issue} />
                        </TableCell>
                        <TableCell className="min-w-[14rem]">
                            <IssuePath issue={issue} />
                            <p className="text-sm wrap-anywhere">
                                {issue.message}
                            </p>
                        </TableCell>
                        <TableCell className="min-w-[14rem] text-sm wrap-anywhere text-muted-foreground">
                            {issue.suggested_fix}
                        </TableCell>
                    </TableRow>
                ))}
            </TableBody>
        </Table>
    );
}

function IssueBadge({ issue }: { issue: DashboardHealthIssue }) {
    const { t } = useTranslation();

    return (
        <Badge
            variant={issue.severity === 'error' ? 'destructive' : 'warning'}
            className="max-w-full whitespace-normal"
        >
            {t(`dashboard.health.${issue.code}`, {
                defaultValue: issue.code,
            })}
        </Badge>
    );
}

function IssuePath({ issue }: { issue: DashboardHealthIssue }) {
    const pathClassName = 'font-mono text-xs wrap-anywhere text-foreground';

    if (issue.stable_key === null) {
        return (
            <div
                className={pathClassName}
                data-testid="brain-health-issue-path"
            >
                {issue.path}
            </div>
        );
    }

    return (
        <Link
            href={explorerRoutes.show.url(issue.stable_key)}
            className={`block underline-offset-4 hover:underline ${pathClassName}`}
            data-testid="brain-health-issue-path"
        >
            {issue.path}
        </Link>
    );
}
