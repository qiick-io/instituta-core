import type { FlashToast } from '@/types/ui';

/**
 * Reads the toast payload from an Inertia flash event detail.
 *
 * Returns null when the delivery has no toast so callers skip announcement.
 */
export function flashToastFromEventDetail(detail: unknown): FlashToast | null {
    if (detail === null || typeof detail !== 'object') {
        return null;
    }

    const flash = (detail as { flash?: unknown }).flash;

    if (flash === null || typeof flash !== 'object') {
        return null;
    }

    const flashToast = (flash as { toast?: unknown }).toast;

    if (flashToast === null || typeof flashToast !== 'object') {
        return null;
    }

    const type = (flashToast as { type?: unknown }).type;
    const message = (flashToast as { message?: unknown }).message;

    if (
        (type !== 'success' &&
            type !== 'info' &&
            type !== 'warning' &&
            type !== 'error') ||
        typeof message !== 'string' ||
        message.length === 0
    ) {
        return null;
    }

    return { type, message };
}
