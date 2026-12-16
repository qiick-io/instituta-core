import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { flashToastFromEventDetail } from '@/lib/flash-delivery';
import { toast } from '@/lib/toast';

/**
 * Surfaces Inertia `flash.toast` payloads through `@/lib/toast`.
 *
 * Each `router.on('flash')` delivery announces once, so two operations with
 * the same copy both toast and a remount cannot replay a spent delivery
 * (docs/notifications.md FB1). Routine Settings saves keep their inline Saved
 * signal and do not use this consumer.
 */
export function FlashToasts() {
    useEffect(() => {
        return router.on('flash', (event) => {
            const flashToast = flashToastFromEventDetail(
                (event as CustomEvent).detail,
            );

            if (!flashToast) {
                return;
            }

            toast[flashToast.type](flashToast.message);
        });
    }, []);

    return null;
}
