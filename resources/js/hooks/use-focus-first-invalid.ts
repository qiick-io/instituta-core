import { useEffect, useRef } from 'react';
import type { RefObject } from 'react';
import {
    focusFirstInvalidField,
    type FocusFirstInvalidOptions,
} from '@/lib/focus-first-invalid';

type UseFocusFirstInvalidOptions = {
    /** Limit the search to a form or drawer body. */
    rootRef?: RefObject<HTMLElement | null>;
    /** Translated summary for the toast / live region (for example `t('a11y.fixHighlightedFields')`). */
    summary?: string;
    /** When false, the effect does nothing. Defaults to true. */
    isEnabled?: boolean;
};

/**
 * After server (or client) validation errors appear on the form, scrolls to the
 * first invalid field, focuses it and announces a short summary (WCAG 3.3.1).
 * Covers plain submits and the case where a step-up dialog closed before the
 * errors painted. Prefer this over calling focus from Inertia `onError` alone.
 */
export function useFocusFirstInvalid(
    errors: Record<string, unknown> | undefined,
    options: UseFocusFirstInvalidOptions = {},
): void {
    const { rootRef, summary, isEnabled = true } = options;
    const previousSignatureRef = useRef<string>('');

    useEffect(() => {
        if (!isEnabled || errors === undefined) {
            return;
        }

        const keys = Object.keys(errors).filter(
            (key) => errors[key] !== undefined && errors[key] !== null && errors[key] !== '',
        );

        if (keys.length === 0) {
            previousSignatureRef.current = '';

            return;
        }

        const signature = keys
            .slice()
            .sort()
            .map((key) => `${key}:${String(errors[key])}`)
            .join('|');

        if (signature === previousSignatureRef.current) {
            return;
        }

        previousSignatureRef.current = signature;

        const focusOptions: FocusFirstInvalidOptions = {
            root: rootRef?.current ?? undefined,
            summary,
        };

        // Wait for paint so aria-invalid exists after a closing overlay.
        // A step-up dialog's return-focus runs on close; retry once so we win.
        let innerFrame = 0;
        let retryTimeout = 0;
        const outerFrame = window.requestAnimationFrame(() => {
            innerFrame = window.requestAnimationFrame(() => {
                focusFirstInvalidField(focusOptions);
                retryTimeout = window.setTimeout(() => {
                    focusFirstInvalidField(focusOptions);
                }, 100);
            });
        });

        return () => {
            window.cancelAnimationFrame(outerFrame);
            window.cancelAnimationFrame(innerFrame);
            window.clearTimeout(retryTimeout);
        };
    }, [errors, isEnabled, rootRef, summary]);
}
