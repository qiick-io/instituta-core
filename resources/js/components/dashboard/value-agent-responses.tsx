import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { formatDay } from '@/components/dashboard/brain-stats';
import { StatsCard } from '@/components/dashboard/brain-stats-page';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { formatNumber } from '@/lib/format';

export type AgentResponses = {
    days: {
        day: string;
        tool: string;
        calls: number;
        p50_estimated_tokens: number;
        p95_estimated_tokens: number;
        repeated_share: number | null;
        omitted_share: number | null;
    }[];
    release_markers: { day: string; release: string }[];
};

/** Daily response sizes for a single tool, with its sample and deployment dates visible. */
export function ValueAgentResponses({
    responses,
}: {
    responses: AgentResponses | null;
}) {
    const { t } = useTranslation();
    const [selectedTool, setSelectedTool] = useState('');
    const tools = [...new Set(responses?.days.map(({ tool }) => tool))].sort();
    const tool = tools.includes(selectedTool) ? selectedTool : tools[0];
    const rows = responses?.days.filter((entry) => entry.tool === tool) ?? [];
    const formatShare = (share: number | null) =>
        share === null
            ? t('dashboard.stats.notMeasured')
            : formatNumber(share / 100, {
                  style: 'percent',
                  maximumFractionDigits: 1,
              });

    return (
        <StatsCard
            title={t('dashboard.value.agentResponses.title')}
            help={t('dashboard.value.agentResponses.help')}
        >
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t(
                        responses === null
                            ? 'dashboard.value.limitedTitle'
                            : 'dashboard.stats.emptyTitle',
                    )}
                </p>
            ) : (
                <div className="space-y-3">
                    <Select value={tool} onValueChange={setSelectedTool}>
                        <SelectTrigger
                            aria-label={t(
                                'dashboard.value.agentResponses.tool',
                            )}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {tools.map((name) => (
                                <SelectItem key={name} value={name}>
                                    {name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {responses?.release_markers.length ? (
                        <div className="text-sm">
                            <p className="font-medium">
                                {t('dashboard.value.agentResponses.releases')}
                            </p>
                            <ul className="flex flex-wrap gap-x-4 text-muted-foreground">
                                {responses.release_markers.map((marker) => (
                                    <li key={`${marker.day}/${marker.release}`}>
                                        {t(
                                            'dashboard.value.agentResponses.marker',
                                            {
                                                date: formatDay(marker.day),
                                                release: marker.release,
                                            },
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                    <Table
                        aria-label={t('dashboard.value.agentResponses.title')}
                    >
                        <TableHeader>
                            <TableRow>
                                <TableHead>
                                    {t('dashboard.stats.date')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('dashboard.value.agentResponses.calls')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('dashboard.value.agentResponses.p50')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('dashboard.value.agentResponses.p95')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'dashboard.value.agentResponses.repeated',
                                    )}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t(
                                        'dashboard.value.agentResponses.omitted',
                                    )}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {[...rows].reverse().map((entry) => (
                                <TableRow key={entry.day}>
                                    <TableCell>
                                        {formatDay(entry.day)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(entry.calls)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(
                                            entry.p50_estimated_tokens,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatNumber(
                                            entry.p95_estimated_tokens,
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatShare(entry.repeated_share)}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {formatShare(entry.omitted_share)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </StatsCard>
    );
}
