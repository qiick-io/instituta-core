import { useCallback, useEffect, useRef, useState } from 'react';

/** Default list-search debounce (FilterBar / admin tables). */
export const LIST_SEARCH_DEBOUNCE_MILLISECONDS = 300;

/** Minimum typed characters before a list search hits the server. */
export const LIST_SEARCH_MIN_LENGTH = 2;

type UseDebouncedSearchOptions = {
    /** Debounce delay in milliseconds (default 300). */
    debounceMilliseconds?: number;
    /** Characters required before committing a non-empty query (default 2). */
    minLength?: number;
    /**
     * Search already in the URL (or props). Seeds the field and skips commits
     * until the user edits, so a restored query is not overwritten. When this
     * value changes (Back / Inertia), pending debounce work is cancelled even
     * when the displayed draft already equals the restored query, so a timer
     * cannot overwrite the restored history entry (for example its `page`).
     */
    initialSearch?: string;
};

type DebouncedSearchCommit = (search: string, signal: AbortSignal) => void;

/**
 * Debounced list search for FilterBar and similar controls: commit to the server
 * after 300 ms once the query has at least two characters; clearing the field
 * resets the committed value immediately. Values shorter than the minimum stay
 * local and do not fire `onCommit`.
 *
 * Each commit receives a fresh `AbortSignal`. The previous signal is aborted when
 * the typed value changes again, when clearing, on unmount, and when
 * `initialSearch` changes (Back) — pass it to `useFilterBarVisit` (or fetch) so
 * the in-flight visit is cancelled.
 *
 * @param onCommit - Called with the value that should reach the URL / server
 * @param options - Optional debounce, minimum length and URL-seeded initial value
 * @returns The live input value and its setter for the search field
 */
export function useDebouncedSearch(
    onCommit: DebouncedSearchCommit,
    options: UseDebouncedSearchOptions = {},
): {
    search: string;
    setSearch: (value: string) => void;
} {
    const debounceMilliseconds =
        options.debounceMilliseconds ?? LIST_SEARCH_DEBOUNCE_MILLISECONDS;
    const minLength = options.minLength ?? LIST_SEARCH_MIN_LENGTH;
    const initialSearch = options.initialSearch ?? '';
    const [search, setSearchState] = useState(initialSearch);
    const onCommitRef = useRef(onCommit);
    const abortControllerRef = useRef<AbortController | null>(null);
    const debounceTimeoutIdRef = useRef<number | null>(null);
    const hasEditedRef = useRef(false);
    const initialSearchRef = useRef(initialSearch);

    useEffect(() => {
        onCommitRef.current = onCommit;
    }, [onCommit]);

    useEffect(() => {
        if (initialSearch === initialSearchRef.current) {
            return;
        }

        // Back / Inertia restored a query: drop the draft flag and cancel any
        // pending debounce even when the displayed value already matches the
        // restored text (React would otherwise leave the timer running).
        initialSearchRef.current = initialSearch;
        hasEditedRef.current = false;

        if (debounceTimeoutIdRef.current !== null) {
            window.clearTimeout(debounceTimeoutIdRef.current);
            debounceTimeoutIdRef.current = null;
        }

        abortControllerRef.current?.abort();
        abortControllerRef.current = null;

        setSearchState(initialSearch);
    }, [initialSearch]);

    const setSearch = useCallback((value: string) => {
        hasEditedRef.current = true;
        setSearchState(value);
    }, []);

    useEffect(() => {
        abortControllerRef.current?.abort();
        const abortController = new AbortController();
        abortControllerRef.current = abortController;

        if (debounceTimeoutIdRef.current !== null) {
            window.clearTimeout(debounceTimeoutIdRef.current);
            debounceTimeoutIdRef.current = null;
        }

        if (!hasEditedRef.current) {
            return () => {
                abortController.abort();
            };
        }

        const trimmedSearch = search.trim();

        if (trimmedSearch === '') {
            onCommitRef.current('', abortController.signal);

            return () => {
                abortController.abort();
            };
        }

        if (trimmedSearch.length < minLength) {
            return () => {
                abortController.abort();
            };
        }

        const timeoutId = window.setTimeout(() => {
            debounceTimeoutIdRef.current = null;
            onCommitRef.current(trimmedSearch, abortController.signal);
        }, debounceMilliseconds);
        debounceTimeoutIdRef.current = timeoutId;

        return () => {
            window.clearTimeout(timeoutId);

            if (debounceTimeoutIdRef.current === timeoutId) {
                debounceTimeoutIdRef.current = null;
            }

            abortController.abort();
        };
    }, [search, debounceMilliseconds, minLength]);

    return { search, setSearch };
}
