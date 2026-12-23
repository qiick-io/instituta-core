import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { KeyboardEvent, ReactNode } from 'react';
import { formatNumber } from '@/lib/format';
import { cn } from '@/lib/utils';

/** One row: an area, an item or a section. A parent already includes its children. */
export type ActivityHeatmapRow = {
    /** Unique in the whole heatmap, nested rows included. */
    key: string;
    label: string;
    /** One count per entry of `days`, or null for a day that was not measured. */
    values: (number | null)[];
    /** Always visible at the end of the row. */
    total: number;
    /** Under the total: the change since the previous period, for example. */
    note?: ReactNode;
    /** Makes the label a link to the thing counted. */
    href?: string;
    children?: ActivityHeatmapRow[];
};

const STEP_COUNT = 5;
const DAYS_PER_WEEK = 7;
const DAY_CELL_WIDTH = 24;
/** Room kept for the row labels and totals before a cell becomes too narrow for one day. */
const LABEL_AND_TOTAL_WIDTH = 176;

/** Literal class names so Tailwind sees every step. Zero stays an outlined, empty cell. */
const STEP_BACKGROUND = [
    'bg-card',
    'bg-chart-1/20',
    'bg-chart-1/40',
    'bg-chart-1/60',
    'bg-chart-1/80',
    'bg-chart-1',
];

/**
 * The highest count of each colour step, on a logarithmic scale, so one busy row does not
 * wash out the others. A small maximum gives fewer steps: 0 marks an unused one.
 */
export function heatmapStepLimits(maximum: number): number[] {
    const limits = Array.from({ length: STEP_COUNT }, (_, stepIndex) =>
        stepIndex === STEP_COUNT - 1
            ? maximum
            : Math.round((maximum + 1) ** ((stepIndex + 1) / STEP_COUNT) - 1),
    );

    return limits.map((limit, stepIndex) =>
        limit < (limits[stepIndex + 1] ?? Infinity) ? limit : 0,
    );
}

/** Sums days into weeks from the most recent day back, so only the first week can be short. */
export function groupHeatmapDays(
    values: (number | null)[],
    daysPerCell: number,
): (number | null)[] {
    const firstLength = values.length % daysPerCell || daysPerCell;

    return Array.from(
        { length: Math.ceil(values.length / daysPerCell) },
        (_, cellIndex) => {
            const end = firstLength + cellIndex * daysPerCell;
            const measured = values
                .slice(Math.max(0, end - daysPerCell), end)
                .filter((value) => value !== null);

            return measured.length === 0
                ? null
                : measured.reduce((sum, value) => sum + value, 0);
        },
    );
}

function flattenRows(
    rows: ActivityHeatmapRow[],
    isOpen: (key: string) => boolean,
    depth = 0,
): { row: ActivityHeatmapRow; depth: number }[] {
    return rows.flatMap((row) => [
        { row, depth },
        ...(row.children && isOpen(row.key)
            ? flattenRows(row.children, isOpen, depth + 1)
            : []),
    ]);
}

/** The disclosure button of a row with children, then its name, linked when it has a page. */
function HeatmapRowLabel({
    row,
    depth,
    isOpen,
    toggleLabel,
    onToggle,
}: {
    row: ActivityHeatmapRow;
    depth: number;
    isOpen: boolean;
    toggleLabel: string;
    onToggle: () => void;
}) {
    return (
        <span
            className="flex min-w-0 items-center gap-1"
            style={{
                paddingInlineStart: `${depth * 0.75}rem`,
            }}
        >
            {row.children?.length ? (
                <button
                    type="button"
                    aria-expanded={isOpen}
                    aria-label={toggleLabel}
                    onClick={onToggle}
                    className="flex size-6 shrink-0 items-center justify-center rounded-sm outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                >
                    <ChevronRight
                        aria-hidden="true"
                        className={cn('size-3.5', isOpen && 'rotate-90')}
                    />
                </button>
            ) : (
                <span className="size-6 shrink-0" />
            )}
            {row.href ? (
                <Link
                    href={row.href}
                    title={row.label}
                    className="truncate rounded-sm outline-none hover:underline focus-visible:ring-2 focus-visible:ring-ring"
                >
                    {row.label}
                </Link>
            ) : (
                <span title={row.label} className="truncate">
                    {row.label}
                </span>
            )}
        </span>
    );
}

/** The range of counts behind each colour step. */
function HeatmapScale({
    label,
    stepLimits,
}: {
    label: string;
    stepLimits: number[];
}) {
    return (
        <ul
            aria-label={label}
            className="flex flex-wrap gap-x-3 gap-y-1 tabular-nums"
        >
            {[0, ...stepLimits].map((limit, step) => {
                if (step > 0 && limit === 0) {
                    return null;
                }

                const lowest =
                    step === 0
                        ? 0
                        : Math.max(0, ...stepLimits.slice(0, step - 1)) + 1;

                return (
                    <li key={step} className="flex items-center gap-1">
                        <span
                            className={cn(
                                'size-3 rounded-xs border border-input forced-color-adjust-none',
                                STEP_BACKGROUND[step],
                            )}
                        />
                        {lowest === limit
                            ? formatNumber(limit)
                            : `${formatNumber(lowest)}–${formatNumber(limit)}`}
                    </li>
                );
            })}
        </ul>
    );
}

/**
 * How often each thing was used over time: a real table whose cells carry the count as one
 * of five steps of `--chart-1`. Rows open to their children. Days become weeks when the
 * table is too narrow for them, so the page never scrolls sideways. The arrow keys move
 * between cells, and the line under the table states the count of the current one, so
 * colour is never the only reading. Not animated.
 */
export function ActivityHeatmap({
    title,
    days,
    rows,
    rowHeader,
    totalHeader,
    formatPeriod,
    formatValue,
    labels,
    className,
}: {
    /** The table's accessible name ("Served, last 30 days"). */
    title: string;
    /** Consecutive days, oldest first ("2026-12-14"). */
    days: string[];
    rows: ActivityHeatmapRow[];
    rowHeader: string;
    totalHeader: string;
    /** One day when both dates are equal, otherwise a range ("14 Dec", "8–14 Dec"). */
    formatPeriod: (from: string, to: string) => string;
    /** A count with its unit ("23 served"). */
    formatValue: (value: number) => string;
    labels: {
        /** Accessible name of the colour legend ("Colour scale"). */
        scale: string;
        /** A cell without data ("Not measured"). */
        notMeasured: string;
        /** Shown until a cell is pointed at or focused ("Point at a cell to read it"). */
        hint: string;
        /** Accessible name of the button that opens a row ("Show details of Billing"). */
        toggle: (rowLabel: string) => string;
    };
    className?: string;
}) {
    const tableRef = useRef<HTMLTableElement>(null);
    const [width, setWidth] = useState<number | null>(null);
    const [openKeys, setOpenKeys] = useState<string[]>([]);
    const [tabStop, setTabStop] = useState({ rowKey: '', cellIndex: 0 });
    const [reading, setReading] = useState<{
        rowKey: string;
        cellIndex: number;
    } | null>(null);

    useLayoutEffect(() => {
        const container = tableRef.current?.parentElement;

        if (!container) {
            return;
        }

        const measure = () => setWidth(container.clientWidth);
        const observer = new ResizeObserver(measure);
        measure();
        observer.observe(container);

        return () => observer.disconnect();
    }, []);

    // A width of 0 means not laid out yet, for example in a hidden tab.
    const isNarrow =
        !!width && width < LABEL_AND_TOTAL_WIDTH + days.length * DAY_CELL_WIDTH;
    const daysPerCell = isNarrow ? DAYS_PER_WEEK : 1;
    const cellCount = Math.ceil(days.length / daysPerCell);
    const firstLength = days.length % daysPerCell || daysPerCell;
    const periodLabels = Array.from({ length: cellCount }, (_, cellIndex) => {
        const end = firstLength + cellIndex * daysPerCell;

        return formatPeriod(
            days[Math.max(0, end - daysPerCell)]!,
            days[end - 1]!,
        );
    });

    const cellsByKey = new Map(
        flattenRows(rows, () => true).map(({ row }) => [
            row.key,
            groupHeatmapDays(row.values, daysPerCell),
        ]),
    );
    const maximum = [...cellsByKey.values()].reduce(
        (highest, cells) =>
            cells.reduce<number>(
                (rowHighest, value) => Math.max(rowHighest, value ?? 0),
                highest,
            ),
        0,
    );
    const stepLimits = heatmapStepLimits(maximum);
    const stepOf = (value: number) =>
        value === 0 ? 0 : stepLimits.findIndex((limit) => value <= limit) + 1;

    const visibleRows = flattenRows(rows, (key) => openKeys.includes(key));
    const lastCellIndex = cellCount - 1;
    // The remembered cell can disappear when a row closes or days become weeks.
    const tabStopKey = visibleRows.some(({ row }) => row.key === tabStop.rowKey)
        ? tabStop.rowKey
        : visibleRows[0]?.row.key;
    const tabStopIndex = Math.min(tabStop.cellIndex, lastCellIndex);

    const describe = (row: ActivityHeatmapRow, cellIndex: number) => {
        const value = cellsByKey.get(row.key)?.[cellIndex] ?? null;

        return [
            row.label,
            periodLabels[cellIndex],
            value === null ? labels.notMeasured : formatValue(value),
        ].join(', ');
    };
    const readingRow = visibleRows.find(
        ({ row }) => row.key === reading?.rowKey,
    )?.row;

    const moveFocus = (
        event: KeyboardEvent<HTMLTableCellElement>,
        rowIndex: number,
        cellIndex: number,
    ) => {
        const target = {
            ArrowLeft: [rowIndex, cellIndex - 1],
            ArrowRight: [rowIndex, cellIndex + 1],
            ArrowUp: [rowIndex - 1, cellIndex],
            ArrowDown: [rowIndex + 1, cellIndex],
            Home: [rowIndex, 0],
            End: [rowIndex, lastCellIndex],
        }[event.key];

        // Alt and the arrows belong to the browser's history.
        if (!target || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        event.preventDefault();
        tableRef.current
            ?.querySelector<HTMLElement>(`[data-cell="${target.join(':')}"]`)
            ?.focus();
    };

    return (
        <div className={cn('flex min-w-0 flex-col gap-3', className)}>
            <table
                ref={tableRef}
                role="grid"
                aria-label={title}
                className="w-full table-fixed border-separate border-spacing-0.5 text-xs"
            >
                <colgroup>
                    <col className={isNarrow ? 'w-28' : 'w-1/4'} />
                    {periodLabels.map((periodLabel) => (
                        <col key={periodLabel} />
                    ))}
                    <col className="w-16" />
                </colgroup>
                <thead className="text-muted-foreground">
                    <tr>
                        <th scope="col" className="text-left font-medium">
                            {rowHeader}
                        </th>
                        {periodLabels.map((periodLabel, cellIndex) => (
                            <th
                                key={periodLabel}
                                scope="col"
                                className="relative h-5 font-normal"
                            >
                                <span className="sr-only">{periodLabel}</span>
                                {/* Only the first and last day are printed: every date would overlap its neighbours. */}
                                {cellIndex === 0 ? (
                                    <span
                                        aria-hidden="true"
                                        className="absolute top-0 left-0 whitespace-nowrap"
                                    >
                                        {formatPeriod(days[0]!, days[0]!)}
                                    </span>
                                ) : null}
                                {cellIndex === lastCellIndex &&
                                days.length > 1 ? (
                                    <span
                                        aria-hidden="true"
                                        className="absolute top-0 right-0 whitespace-nowrap"
                                    >
                                        {formatPeriod(
                                            days.at(-1)!,
                                            days.at(-1)!,
                                        )}
                                    </span>
                                ) : null}
                            </th>
                        ))}
                        <th scope="col" className="text-right font-medium">
                            {totalHeader}
                        </th>
                    </tr>
                </thead>
                <tbody onMouseLeave={() => setReading(null)}>
                    {visibleRows.map(({ row, depth }, rowIndex) => {
                        const isOpen = openKeys.includes(row.key);

                        return (
                            <tr key={row.key}>
                                <th
                                    scope="row"
                                    className="text-left font-normal"
                                >
                                    <HeatmapRowLabel
                                        row={row}
                                        depth={depth}
                                        isOpen={isOpen}
                                        toggleLabel={labels.toggle(row.label)}
                                        onToggle={() =>
                                            setOpenKeys((current) =>
                                                isOpen
                                                    ? current.filter(
                                                          (key) =>
                                                              key !== row.key,
                                                      )
                                                    : [...current, row.key],
                                            )
                                        }
                                    />
                                </th>
                                {cellsByKey
                                    .get(row.key)
                                    ?.map((value, cellIndex) => (
                                        <td
                                            key={periodLabels[cellIndex]}
                                            role="gridcell"
                                            data-cell={`${rowIndex}:${cellIndex}`}
                                            tabIndex={
                                                row.key === tabStopKey &&
                                                cellIndex === tabStopIndex
                                                    ? 0
                                                    : -1
                                            }
                                            aria-label={describe(
                                                row,
                                                cellIndex,
                                            )}
                                            onKeyDown={(event) =>
                                                moveFocus(
                                                    event,
                                                    rowIndex,
                                                    cellIndex,
                                                )
                                            }
                                            onFocus={() => {
                                                const cell = {
                                                    rowKey: row.key,
                                                    cellIndex,
                                                };
                                                setTabStop(cell);
                                                setReading(cell);
                                            }}
                                            onBlur={() => setReading(null)}
                                            onMouseEnter={() =>
                                                setReading({
                                                    rowKey: row.key,
                                                    cellIndex,
                                                })
                                            }
                                            className={cn(
                                                // Forced colours would erase the steps, which are the data.
                                                'h-6 rounded-xs border border-input forced-color-adjust-none outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                                value === null
                                                    ? 'border-dashed bg-muted'
                                                    : STEP_BACKGROUND[
                                                          stepOf(value)
                                                      ],
                                            )}
                                        />
                                    ))}
                                <td className="pl-1 text-right tabular-nums">
                                    <span className="font-medium">
                                        {formatNumber(row.total)}
                                    </span>
                                    {row.note ? (
                                        <span className="block text-muted-foreground">
                                            {row.note}
                                        </span>
                                    ) : null}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 text-xs text-muted-foreground">
                {/* The focused cell is already read by its own name. */}
                <p aria-hidden="true" className="min-w-0 break-words">
                    {reading && readingRow
                        ? describe(
                              readingRow,
                              Math.min(reading.cellIndex, lastCellIndex),
                          )
                        : labels.hint}
                </p>
                <HeatmapScale label={labels.scale} stepLimits={stepLimits} />
            </div>
        </div>
    );
}
