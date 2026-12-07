import { usePoll } from '@inertiajs/react';
import { useEffect } from 'react';

const SYNC_STATUS_POLL_INTERVAL_MS = 3000;

export function isSourceSyncActive(status: string): boolean {
    return ['queued', 'syncing', 'restarting'].includes(status);
}

/** Refresh sync state while visible work can still change. */
export function useSourceSyncPoll(isActive: boolean, statusProps: string[]) {
    const { start, stop } = usePoll(
        SYNC_STATUS_POLL_INTERVAL_MS,
        { only: statusProps },
        { autoStart: false },
    );

    useEffect(() => {
        if (!isActive) {
            return;
        }

        const updatePolling = () => {
            if (document.hidden) {
                stop();
            } else {
                start();
            }
        };

        updatePolling();
        document.addEventListener('visibilitychange', updatePolling);

        return () => {
            document.removeEventListener('visibilitychange', updatePolling);
            stop();
        };
    }, [isActive, start, stop]);
}
