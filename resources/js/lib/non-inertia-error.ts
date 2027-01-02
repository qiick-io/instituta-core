import type { HttpExceptionResponse } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import i18n from '@/lib/i18n';
import { toast } from '@/lib/toast';

/** True for a response Inertia cannot render as a page, such as a proxy error or a plain-text 503. */
export function isNonInertiaResponse(response: HttpExceptionResponse): boolean {
    return !Object.keys(response.headers).some(
        (name) => name.toLowerCase() === 'x-inertia',
    );
}

/**
 * Inertia shows a non-Inertia response in a modal that fills the window with a raw error page.
 * Show a toast with a reload instead. Development keeps the modal for the framework's debug page.
 */
export function installNonInertiaErrorToast(): void {
    if (import.meta.env.DEV) {
        return;
    }

    router.on('httpException', (event) => {
        if (!isNonInertiaResponse(event.detail.response)) {
            return;
        }

        event.preventDefault();
        toast.error(i18n.t('errors.unexpectedResponse'), {
            action: {
                label: i18n.t('errors.tryAgain'),
                onClick: () => window.location.reload(),
            },
        });
    });
}
