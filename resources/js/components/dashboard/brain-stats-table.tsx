import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { CardTableScroll } from '@/components/layout/card-table-scroll';
import { FieldHelp } from '@/components/ui/field-help';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';

export type StatsColumn<Row> = {
    label: string;
    cell: (row: Row) => ReactNode;
    /** Text columns are left aligned and may be truncated. */
    isText?: boolean;
    /** One-line definition shown in the header help. */
    help?: ReactNode;
};

/** Exact values in a card: the first column names the row, the numbers are right aligned. */
export function BrainStatsTable<Row>({
    label,
    columns,
    rows,
    rowKey,
}: {
    /** Names the scroll region, usually the card's title. */
    label: string;
    columns: StatsColumn<Row>[];
    rows: Row[];
    rowKey: (row: Row) => string;
}) {
    const { t } = useTranslation();

    return (
        <CardTableScroll className="max-h-80" label={label}>
            <Table>
                <TableHeader>
                    <TableRow>
                        {columns.map((column) => (
                            <TableHead
                                key={column.label}
                                className={cn(!column.isText && 'text-right')}
                            >
                                <span
                                    className={cn(
                                        'inline-flex items-center gap-0.5',
                                        !column.isText && 'justify-end',
                                    )}
                                >
                                    {column.label}
                                    {column.help ? (
                                        <FieldHelp
                                            label={t('dashboard.stats.about', {
                                                title: column.label,
                                            })}
                                        >
                                            {column.help}
                                        </FieldHelp>
                                    ) : null}
                                </span>
                            </TableHead>
                        ))}
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.map((row) => (
                        <TableRow key={rowKey(row)}>
                            {columns.map((column) => (
                                <TableCell
                                    key={column.label}
                                    className={
                                        column.isText
                                            ? 'max-w-64 truncate'
                                            : 'text-right tabular-nums'
                                    }
                                >
                                    {column.cell(row)}
                                </TableCell>
                            ))}
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </CardTableScroll>
    );
}
