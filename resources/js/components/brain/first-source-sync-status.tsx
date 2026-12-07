import { router, usePoll } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Spinner } from '@/components/ui/spinner';

export type FirstSourceSync = {
    name: string;
    status: 'idle' | 'syncing' | 'ok' | 'failed';
};

const SYNC_STATUS_POLL_INTERVAL_MS = 3000;

/** Polls first-sync status and refreshes the brain view once its new content is ready. */
export function FirstSourceSyncStatus({
    sync,
    contentProps,
}: {
    sync: FirstSourceSync;
    contentProps: string[];
}) {
    const { t } = useTranslation();
    const wasPending = useRef(false);
    const isPending = sync.status === 'idle' || sync.status === 'syncing';
    const isSuccessful = sync.status === 'ok';
    const { start, stop } = usePoll(
        SYNC_STATUS_POLL_INTERVAL_MS,
        { only: ['firstSync', 'hasSources'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (isPending) {
            start();
        } else if (wasPending.current && isSuccessful) {
            router.reload({ only: contentProps });
        }
        wasPending.current = isPending;

        return stop;
    }, [contentProps, isPending, isSuccessful, start, stop]);

    return (
        <div
            className="mb-4 flex flex-wrap items-center gap-2 text-sm"
            role="status"
        >
            <span className="min-w-0 wrap-anywhere">{sync.name}</span>
            <Badge
                variant={sync.status === 'failed' ? 'destructive' : 'secondary'}
            >
                {isPending ? <Spinner aria-hidden="true" /> : null}
                {t(`brain.sources.firstSync.${sync.status}`)}
            </Badge>
        </div>
    );
}
