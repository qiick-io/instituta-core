import { announce } from '@/lib/live-announcer';
import { toast } from '@/lib/toast';

export type FocusFirstInvalidOptions = {
    /** Limit the search to a form, drawer body or other root. Defaults to `document`. */
    root?: ParentNode | null;
    /**
     * Short translated summary announced assertively and shown as a toast
     * (for example "Fix the highlighted fields"). Omit to skip the summary.
     * Prefer toast.message over toast.error so Sonner does not steal focus.
     */
    summary?: string;
};

const FOCUSABLE_INSIDE_FIELD =
    'input:not([type="hidden"]):not([disabled]), textarea:not([disabled]), select:not([disabled]), button:not([disabled]), [tabindex]:not([tabindex="-1"])';

/**
 * Whether the element can take keyboard focus without being disabled or hidden.
 * Avoids layout APIs (`getClientRects`) so unit tests in jsdom stay honest.
 */
function canReceiveFocus(element: HTMLElement): boolean {
    if (
        element.matches(':disabled') ||
        element.getAttribute('aria-disabled') === 'true' ||
        element.hasAttribute('hidden') ||
        element.getAttribute('aria-hidden') === 'true'
    ) {
        return false;
    }

    if (typeof window.getComputedStyle === 'function') {
        const style = window.getComputedStyle(element);

        if (style.display === 'none' || style.visibility === 'hidden') {
            return false;
        }
    }

    return true;
}

/**
 * First invalid control in document order: `aria-invalid="true"`, else the first
 * focusable control inside a `[data-invalid]` Field.
 */
export function findFirstInvalidField(
    root: ParentNode = document,
): HTMLElement | null {
    for (const candidate of root.querySelectorAll<HTMLElement>(
        '[aria-invalid="true"]',
    )) {
        if (canReceiveFocus(candidate)) {
            return candidate;
        }
    }

    for (const field of root.querySelectorAll<HTMLElement>('[data-invalid]')) {
        const control = field.querySelector<HTMLElement>(FOCUSABLE_INSIDE_FIELD);

        if (control && canReceiveFocus(control)) {
            return control;
        }
    }

    return null;
}

/**
 * Scrolls the first invalid field into view, moves focus to it, and optionally
 * announces a short summary (WCAG 3.3.1). Call after the DOM shows the errors
 * (after paint; use {@link scheduleFocusFirstInvalidField} from `onError`).
 */
export function focusFirstInvalidField(
    options: FocusFirstInvalidOptions = {},
): HTMLElement | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const root = options.root ?? document;
    const target = findFirstInvalidField(root);

    if (!target) {
        return null;
    }

    target.scrollIntoView({ block: 'center', inline: 'nearest' });

    const summary = options.summary?.trim() ?? '';

    if (summary !== '') {
        // Announce first (assertive live region). Toast is visual only here —
        // toast.error also announces, so skip that path and keep focus on the field.
        announce(summary, { politeness: 'assertive' });
        toast.message(summary, {
            position: 'top-center',
            duration: 4000,
        });
    }

    target.focus({ preventScroll: true });

    return target;
}

/**
 * Runs {@link focusFirstInvalidField} after the next paints so Inertia `onError`
 * and a closing step-up dialog have committed `aria-invalid` into the DOM.
 */
export function scheduleFocusFirstInvalidField(
    options: FocusFirstInvalidOptions = {},
): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.requestAnimationFrame(() => {
        window.requestAnimationFrame(() => {
            focusFirstInvalidField(options);
            // Overlay return-focus can land after the first paint; retry once.
            window.setTimeout(() => {
                focusFirstInvalidField(options);
            }, 100);
        });
    });
}
