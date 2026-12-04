import { useRef } from 'react';

/** Keeps Radix trigger focus working and covers overlays opened by external controls or shortcuts. */
export function useOverlayFocusReturn(
    onOpen?: (event: Event) => void,
    onClose?: (event: Event) => void,
) {
    const openerRef = useRef<HTMLElement | null>(null);

    return {
        onOpenAutoFocus(event: Event): void {
            const activeElement = document.activeElement;
            openerRef.current =
                activeElement instanceof HTMLElement &&
                activeElement !== document.body &&
                activeElement !== document.documentElement
                    ? activeElement
                    : null;
            onOpen?.(event);
        },
        onCloseAutoFocus(event: Event): void {
            onClose?.(event);
            const opener = openerRef.current;
            openerRef.current = null;

            if (event.defaultPrevented) {
                return;
            }

            // Allow Radix to restore its own trigger first. Menu items can unmount on close.
            queueMicrotask(() => {
                const hasLostFocus = () =>
                    document.activeElement === document.body ||
                    document.activeElement === document.documentElement ||
                    document.activeElement === null;

                if (!hasLostFocus()) {
                    return;
                }

                if (opener?.isConnected) {
                    opener.focus({ preventScroll: true });
                }

                if (hasLostFocus()) {
                    document
                        .getElementById('main-content')
                        ?.focus({ preventScroll: true });
                }
            });
        },
    };
}
