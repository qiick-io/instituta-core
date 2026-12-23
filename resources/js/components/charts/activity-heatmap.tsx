import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { FocusEvent, KeyboardEvent, MouseEvent, ReactNode } from 'react';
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

/**
 * What the arrow keys stop at in a row: 'toggle' for its button, 'label' for its name, 'total',
 * or a date. A cell is remembered by date, so the stop survives weeks and another period.
 */
type HeatmapPosition = { rowKey: string; stop: string };

const isDate = (stop: string) => /^\d/.test(stop);

/** The stop itself when the row still has it, otherwise the nearest one: exactly one always exists. */
function nearestStop(
    row: ActivityHeatmapRow,
    stop: string,
    days: string[],
): string {
    if (isDate(stop)) {
        return days.find((day) => day >= stop) ?? days.at(-1) ?? 'total';
    }

    if (stop === 'total') {
        return stop;
    }

    const hasToggle = !!row.children?.length;

    return hasToggle && (stop === 'toggle' || !row.href) ? 'toggle' : 'label';
}

/** Marks a stop for the arrow keys; only one stop of the grid is in the Tab order. */
type StopProps = {
    'data-row': string;
    'data-stop': string;
    tabIndex: 0 | -1;
};

/** The card between the ring and the cell keeps focus visible on the darkest step too. */
const CELL_FOCUS_CLASS =
    'outline-none focus-visible:relative focus-visible:z-10 focus-visible:ring-2 focus-visible:ring-foreground focus-visible:ring-offset-1 focus-visible:ring-offset-card';

/** At least 3:1 against the card and against an empty or unmeasured cell. */
const CELL_OUTLINE_CLASS =
    'rounded-xs border border-muted-foreground forced-color-adjust-none';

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

/**
 * Moves focus like a grid: left and right through every stop of a row, up and down within a
 * column, Home and End to the ends of the row, with Ctrl to the ends of the grid.
 */
function moveHeatmapFocus(event: KeyboardEvent<HTMLTableElement>) {
    // Alt and the arrows belong to the browser's history.
    if (event.altKey || event.metaKey || event.shiftKey) {
        return;
    }

    const rows = [...event.currentTarget.tBodies[0]!.rows].map((row) => [
        ...row.querySelectorAll<HTMLElement>('[data-stop]'),
    ]);
    const current = (event.target as HTMLElement).closest<HTMLElement>(
        '[data-stop]',
    );
    const rowIndex = rows.findIndex((stops) => stops.includes(current!));
    const stops = rows[rowIndex];

    if (!current || !stops) {
        return;
    }

    const stopIndex = stops.indexOf(current);
    // Rows differ only before the first day: a button, a link, both or a plain name.
    const inSameColumn = (row: HTMLElement[] | undefined) =>
        row?.[Math.max(0, row.length - stops.length + stopIndex)];
    const isGridEnd = event.ctrlKey;
    const targets: Record<string, HTMLElement | undefined> = {
        Home: (isGridEnd ? rows[0] : stops)?.[0],
        End: (isGridEnd ? rows.at(-1) : stops)?.at(-1),
        ...(isGridEnd
            ? {}
            : {
                  ArrowLeft: stops[stopIndex - 1],
                  ArrowRight: stops[stopIndex + 1],
                  ArrowUp: inSameColumn(rows[rowIndex - 1]),
                  ArrowDown: inSameColumn(rows[rowIndex + 1]),
              }),
    };

    if (!(event.key in targets)) {
        return;
    }

    // At an edge the key still belongs to the grid, so the page does not scroll.
    event.preventDefault();
    targets[event.key]?.focus();
}

/** The disclosure button of a row with children, then its name, linked when it has a page. */
function HeatmapRowLabel({
    row,
    depth,
    isOpen,
    toggleLabel,
    onToggle,
    stopProps,
}: {
    row: ActivityHeatmapRow;
    depth: number;
    isOpen: boolean;
    toggleLabel: string;
    onToggle: () => void;
    stopProps: (stop: string) => StopProps;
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
                    {...stopProps('toggle')}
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
                    {...stopProps('label')}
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
                                'size-3',
                                CELL_OUTLINE_CLASS,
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
 * table is too narrow for them, so the page never scrolls sideways. The grid is one Tab
 * stop: the arrow keys reach every button, link, cell and total. The line under the table states the count of the current one, so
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
    const [tabStop, setTabStop] = useState<HeatmapPosition | null>(null);
    const [reading, setReading] = useState<HeatmapPosition | null>(null);
    const hasFocusRef = useRef(false);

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
    /** The position of the last day in a cell; only the first cell can be shorter. */
    const lastDayOf = (cellIndex: number) =>
        days.length - 1 - (cellCount - 1 - cellIndex) * daysPerCell;
    const cellOf = (day: number) =>
        cellCount - 1 - Math.floor((days.length - 1 - day) / daysPerCell);
    const periodLabels = Array.from({ length: cellCount }, (_, cellIndex) =>
        formatPeriod(
            days[Math.max(0, lastDayOf(cellIndex) - daysPerCell + 1)]!,
            days[lastDayOf(cellIndex)]!,
        ),
    );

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
    // The remembered row can disappear when its parent closes or the data changes.
    const currentRow =
        visibleRows.find(({ row }) => row.key === tabStop?.rowKey)?.row ??
        visibleRows[0]?.row;
    const currentStop =
        currentRow && nearestStop(currentRow, tabStop?.stop ?? 'toggle', days);
    const cellOfDate = (date: string) => cellOf(days.indexOf(date));
    const isCurrentStop = (rowKey: string, stop: string) =>
        currentStop !== undefined &&
        rowKey === currentRow?.key &&
        (isDate(stop) && isDate(currentStop)
            ? cellOfDate(stop) === cellOfDate(currentStop)
            : stop === currentStop);
    const stopPropsOf =
        (rowKey: string) =>
        (stop: string): StopProps => ({
            'data-row': rowKey,
            'data-stop': stop,
            tabIndex: isCurrentStop(rowKey, stop) ? 0 : -1,
        });

    // Another width or period can replace the focused cell, which would drop focus to the page.
    useLayoutEffect(() => {
        const table = tableRef.current;

        if (hasFocusRef.current && !table?.contains(document.activeElement)) {
            table?.querySelector<HTMLElement>('tbody [tabindex="0"]')?.focus();
        }
    });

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

    const readStop = (
        event: FocusEvent<HTMLElement> | MouseEvent<HTMLElement>,
    ): HeatmapPosition | null => {
        const { row, stop } =
            (event.target as HTMLElement).closest<HTMLElement>('[data-stop]')
                ?.dataset ?? {};

        return row === undefined || stop === undefined
            ? null
            : { rowKey: row, stop };
    };

    return (
        <div className={cn('flex min-w-0 flex-col gap-3', className)}>
            <table
                ref={tableRef}
                role="grid"
                aria-readonly="true"
                onKeyDown={moveHeatmapFocus}
                onFocus={(event) => {
                    hasFocusRef.current = true;
                    const position = readStop(event);
                    setReading(position);

                    // A week keeps the date that led to it, so its days bring back the same one.
                    if (
                        position &&
                        !isCurrentStop(position.rowKey, position.stop)
                    ) {
                        setTabStop(position);
                    }
                }}
                onBlur={() => {
                    hasFocusRef.current = false;
                    setReading(null);
                }}
                onMouseOver={(event) => setReading(readStop(event))}
                onMouseLeave={() => setReading(null)}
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
                <tbody>
                    {visibleRows.map(({ row, depth }) => {
                        const isOpen = openKeys.includes(row.key);
                        const stopProps = stopPropsOf(row.key);

                        return (
                            <tr key={row.key}>
                                <th
                                    // Without a button or a link the name itself is the stop.
                                    {...(row.children?.length || row.href
                                        ? {}
                                        : stopProps('label'))}
                                    scope="row"
                                    role="rowheader"
                                    className={cn(
                                        'rounded-xs text-left font-normal',
                                        CELL_FOCUS_CLASS,
                                    )}
                                >
                                    <HeatmapRowLabel
                                        row={row}
                                        depth={depth}
                                        isOpen={isOpen}
                                        stopProps={stopProps}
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
                                            {...stopProps(
                                                days[lastDayOf(cellIndex)]!,
                                            )}
                                            role="gridcell"
                                            aria-label={describe(
                                                row,
                                                cellIndex,
                                            )}
                                            className={cn(
                                                // Forced colours would erase the steps, which are the data.
                                                'h-6',
                                                CELL_OUTLINE_CLASS,
                                                CELL_FOCUS_CLASS,
                                                value === null
                                                    ? 'border-dashed bg-muted'
                                                    : STEP_BACKGROUND[
                                                          stepOf(value)
                                                      ],
                                            )}
                                        />
                                    ))}
                                <td
                                    {...stopProps('total')}
                                    role="gridcell"
                                    className={cn(
                                        'rounded-xs pl-1 text-right tabular-nums',
                                        CELL_FOCUS_CLASS,
                                    )}
                                >
                                    <span className="sr-only">
                                        {`${row.label}, ${totalHeader},`}
                                    </span>{' '}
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
                    {readingRow && reading && days.includes(reading.stop)
                        ? describe(readingRow, cellOfDate(reading.stop))
                        : labels.hint}
                </p>
                <HeatmapScale label={labels.scale} stepLimits={stepLimits} />
            </div>
        </div>
    );
}
