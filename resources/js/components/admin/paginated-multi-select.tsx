import { Check, ChevronsUpDown, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import type { UIEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { getInitials } from '@/components/admin/user-avatar';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
    CommandSeparator,
} from '@/components/ui/command';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { Spinner } from '@/components/ui/spinner';
import { avatarToneClass } from '@/lib/avatar-tone';
import type { RecordId } from '@/lib/record-id';
import { cn } from '@/lib/utils';

/** One option: a record id and its label; the name parts and email are for user rows. */
export type PickerOption = {
    id: RecordId;
    label: string;
    first_name?: string;
    last_name?: string | null;
    email?: string;
};

/** The Laravel paginator page the picker reads (`paginate()` JSON or a resource collection with `meta`). */
type PickerPage = {
    data: PickerOption[];
    current_page: number;
    last_page: number;
    next_cursor?: string | null;
};

/** Field chrome shared with the qiick inputs: 3px focus ring, primary border while open. */
const FIELD_FOCUS_RING =
    'focus-visible:border-ring focus-visible:ring-3 focus-visible:ring-ring/30';
const FIELD_OPEN_BORDER =
    'aria-expanded:border-ring data-[state=open]:border-ring';

/** Display name from name parts, as `UserAvatar` and `UserInfo` show it. */
function formatUserDisplayName(
    firstName: string,
    lastName?: string | null,
): string {
    return [firstName, lastName].filter(Boolean).join(' ').trim();
}

export type PaginatedMultiSelectProps = {
    value?: RecordId[];
    onChange?: (value: RecordId[]) => void;
    fetchUrl: string;
    placeholder?: string;
    disabled?: boolean;
    multiple?: boolean;
    /** Pre-loaded labels for selected IDs (edit mode) */
    initialOptions?: PickerOption[];
    perPage?: number;
    className?: string;
    /** Avatar + name / email below for user options */
    showUserDetails?: boolean;
    /**
     * Accessible name of the trigger. A `combobox` takes no name from its content, so it falls
     * back to the placeholder; pass the field label when the picker has no visible label.
     */
    'aria-label'?: string;
};

function mapResponse(data: unknown): PickerPage {
    const payload = data as {
        data: Array<{
            id: RecordId;
            name?: string;
            label?: string;
            first_name?: string;
            last_name?: string | null;
            email?: string;
        }>;
        current_page?: number;
        last_page?: number;
        next_cursor?: string | null;
        meta?: { current_page?: number; last_page?: number };
    };

    const currentPage = payload.current_page ?? payload.meta?.current_page ?? 1;
    const lastPage = payload.last_page ?? payload.meta?.last_page ?? 1;

    return {
        current_page: currentPage,
        last_page: lastPage,
        next_cursor: payload.next_cursor,
        data: payload.data.map((row) => {
            const firstName = row.first_name ?? '';
            const lastName = row.last_name ?? null;
            const email = row.email;
            const displayName =
                formatUserDisplayName(firstName, lastName) ||
                row.name ||
                email ||
                String(row.id);

            return {
                id: row.id,
                label:
                    row.label ??
                    (email ? `${displayName} (${email})` : displayName),
                first_name: firstName || undefined,
                last_name: lastName,
                email,
            };
        }),
    };
}

function optionDisplayName(option: PickerOption): string {
    if (option.first_name) {
        return (
            formatUserDisplayName(option.first_name, option.last_name) ||
            option.label
        );
    }

    return option.label;
}

/**
 * Server-searched picker on the shadcn combobox pattern: Popover + Command
 * (`shouldFilter={false}`, the server filters), Badge chips in the trigger.
 * Search is debounced (300 ms); the list loads the next page when scrolled
 * near its end. `multiple={false}` keeps at most one id: the single-select
 * picker. `fetchUrl` answers `?search=&page=&per_page=` with a Laravel
 * paginator of `{ id, label | name | first_name + last_name, email? }` rows.
 * Ids are `RecordId`s: UUID strings and legacy numbers both work, and a value
 * is selected by strict equality, so `'7'` and `7` stay different records.
 * @param {*} props - Component props.
 * @returns {JSX.Element}
 */
export function PaginatedMultiSelect({
    value = [],
    onChange,
    fetchUrl,
    placeholder,
    disabled = false,
    multiple = true,
    initialOptions = [],
    perPage = 20,
    className,
    showUserDetails = false,
    'aria-label': ariaLabel,
}: PaginatedMultiSelectProps) {
    const { t } = useTranslation();
    const accessibleName = ariaLabel ?? placeholder ?? t('picker.placeholder');
    const [open, setOpen] = useState(false);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [options, setOptions] = useState<PickerOption[]>(initialOptions);
    const [page, setPage] = useState(1);
    const [nextCursor, setNextCursor] = useState<string | null>(null);
    const [hasMore, setHasMore] = useState(true);
    const [loading, setLoading] = useState(false);
    const fetchingRef = useRef(false);

    useEffect(() => {
        const timer = setTimeout(() => {
            setDebouncedSearch(search);
            setPage(1);
        }, 300);

        return () => clearTimeout(timer);
    }, [search]);

    const selectedLabels = useMemo(() => {
        const map = new Map(options.map((o) => [o.id, o]));

        for (const opt of initialOptions) {
            map.set(opt.id, opt);
        }

        return value.map((id) => {
            const option = map.get(id);

            return option ? optionDisplayName(option) : `#${id}`;
        });
    }, [value, options, initialOptions]);

    const fetchPage = useCallback(
        async (targetPage: number, reset: boolean, cursor?: string) => {
            if (fetchingRef.current) {
                return;
            }

            fetchingRef.current = true;
            setLoading(true);

            try {
                const params = new URLSearchParams({
                    page: String(targetPage),
                    per_page: String(perPage),
                });

                if (cursor) {
                    params.set('cursor', cursor);
                }

                if (debouncedSearch) {
                    params.set('search', debouncedSearch);
                }

                const separator = fetchUrl.includes('?') ? '&' : '?';
                const response = await fetch(
                    `${fetchUrl}${separator}${params.toString()}`,
                    {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        credentials: 'same-origin',
                    },
                );

                if (!response.ok) {
                    return;
                }

                const raw: unknown = await response.json();
                const json = mapResponse(raw);

                setOptions((prev) =>
                    reset ? json.data : [...prev, ...json.data],
                );
                setHasMore(
                    json.next_cursor === undefined
                        ? json.current_page < json.last_page
                        : json.next_cursor !== null,
                );
                setNextCursor(json.next_cursor ?? null);
                setPage(json.current_page);
            } catch {
                // leave options as-is; loading cleared in finally
            } finally {
                fetchingRef.current = false;
                setLoading(false);
            }
        },
        [debouncedSearch, fetchUrl, perPage],
    );

    useEffect(() => {
        if (!open) {
            return;
        }

        void fetchPage(1, true);
    }, [open, debouncedSearch, fetchPage]);

    const toggle = (id: RecordId): void => {
        if (!multiple) {
            onChange?.(value.includes(id) ? [] : [id]);

            return;
        }

        const next = value.includes(id)
            ? value.filter((selectedId) => selectedId !== id)
            : [...value, id];
        onChange?.(next);
    };

    const handleListScroll = (event: UIEvent<HTMLDivElement>): void => {
        const list = event.currentTarget;

        if (loading || !hasMore) {
            return;
        }

        if (list.scrollTop + list.clientHeight >= list.scrollHeight - 24) {
            void fetchPage(page + 1, false, nextCursor ?? undefined);
        }
    };

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    role="combobox"
                    aria-expanded={open}
                    aria-label={accessibleName}
                    disabled={disabled}
                    className={cn(
                        'w-full justify-between font-normal focus-visible:ring-offset-0',
                        FIELD_FOCUS_RING,
                        FIELD_OPEN_BORDER,
                        multiple
                            ? 'h-auto min-h-control'
                            : 'h-control overflow-hidden',
                        className,
                    )}
                >
                    <span className="flex flex-1 flex-wrap gap-1 text-left">
                        {value.length === 0 ? (
                            <span className="text-muted-foreground">
                                {placeholder ?? t('picker.placeholder')}
                            </span>
                        ) : (
                            selectedLabels.map((label, index) => (
                                <Badge
                                    key={`${value[index]}-${label}`}
                                    variant="secondary"
                                    className="font-normal"
                                >
                                    {label}
                                </Badge>
                            ))
                        )}
                    </span>
                    <ChevronsUpDown className="ml-2 size-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent
                className="w-(--radix-popover-trigger-width) p-0"
                align="start"
                aria-label={accessibleName}
            >
                <Command shouldFilter={false}>
                    <CommandInput
                        value={search}
                        onValueChange={setSearch}
                        placeholder={t('picker.search')}
                        aria-label={t('a11y.search')}
                    />
                    <CommandList onScroll={handleListScroll}>
                        {!loading && (
                            <CommandEmpty>{t('picker.noResults')}</CommandEmpty>
                        )}
                        {options.length > 0 && (
                            <CommandGroup>
                                {options.map((option) => {
                                    const isSelected = value.includes(
                                        option.id,
                                    );
                                    const name = optionDisplayName(option);

                                    return (
                                        <CommandItem
                                            key={option.id}
                                            value={String(option.id)}
                                            onSelect={() => toggle(option.id)}
                                            data-checked={isSelected}
                                        >
                                            {multiple && (
                                                <span
                                                    aria-hidden
                                                    className={cn(
                                                        'flex size-4 shrink-0 items-center justify-center rounded-[4px] border border-input',
                                                        isSelected &&
                                                            'border-primary bg-primary text-primary-foreground',
                                                    )}
                                                >
                                                    {isSelected && (
                                                        <Check className="size-3.5 text-primary-foreground" />
                                                    )}
                                                </span>
                                            )}
                                            {showUserDetails ? (
                                                <>
                                                    <Avatar className="size-8">
                                                        <AvatarFallback
                                                            className={cn(
                                                                avatarToneClass(
                                                                    option.id,
                                                                ),
                                                                'text-xs font-medium',
                                                            )}
                                                        >
                                                            {getInitials(
                                                                name,
                                                                option.email,
                                                            )}
                                                        </AvatarFallback>
                                                    </Avatar>
                                                    <span className="min-w-0 flex-1">
                                                        <span className="block truncate font-medium">
                                                            {name}
                                                        </span>
                                                        {option.email ? (
                                                            <span className="block truncate text-xs text-muted-foreground">
                                                                {option.email}
                                                            </span>
                                                        ) : null}
                                                    </span>
                                                </>
                                            ) : (
                                                <span className="flex-1 truncate">
                                                    {option.label}
                                                </span>
                                            )}
                                            {!multiple && (
                                                <Check
                                                    className={cn(
                                                        'ml-auto text-primary',
                                                        !isSelected &&
                                                            'opacity-0',
                                                    )}
                                                />
                                            )}
                                        </CommandItem>
                                    );
                                })}
                            </CommandGroup>
                        )}
                        {loading && (
                            <div className="flex items-center justify-center gap-2 py-3 text-sm text-muted-foreground">
                                <Spinner aria-hidden />
                                {t('picker.loading')}
                            </div>
                        )}
                        {value.length > 0 && (
                            <>
                                <CommandSeparator />
                                <CommandGroup>
                                    <CommandItem
                                        value="__clear-selection__"
                                        onSelect={() => onChange?.([])}
                                        className="justify-center text-center"
                                    >
                                        <X />
                                        {t('picker.clearSelection')}
                                    </CommandItem>
                                </CommandGroup>
                            </>
                        )}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}
