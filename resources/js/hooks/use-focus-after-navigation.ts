import { router } from '@inertiajs/react';
import { useEffect } from 'react';

/**
 * Restores lost focus after an Inertia navigation. A focused control survives
 * same-page updates, and preventScroll preserves Inertia's history position.
 *
 * @see https://github.com/qiick-io/excubia-app/blob/develop/resources/js/hooks/use-focus-after-navigation.ts
 */
export function useFocusAfterNavigation(): void {
    useEffect(
        () =>
            router.on('navigate', () => {
                window.requestAnimationFrame(() => {
                    const activeElement = document.activeElement;

                    if (
                        activeElement === null ||
                        activeElement === document.body ||
                        activeElement === document.documentElement
                    ) {
                        document
                            .getElementById('main-content')
                            ?.focus({ preventScroll: true });
                    }
                });
            }),
        [],
    );
}
