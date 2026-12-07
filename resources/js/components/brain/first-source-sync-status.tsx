import { usePoll } from '@inertiajs/react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Spinner } from '@/components/ui/spinner';

export type FirstSourceSync = {
    name: string;
    status: 'idle' | 'syncing' | 'ok' | 'failed';
};

const SYNC_STATUS_POLL_INTERVAL_MS = 3000;

/** Refreshes the Explorer tree until the new source finishes its first import. */
export function FirstSourceSyncStatus({ sync }: { sync: FirstSourceSync }) {
    const { t } = useTranslation();
    const isPending = sync.status === 'idle' || sync.status === 'syncing';
    const { start, stop } = usePoll(
        SYNC_STATUS_POLL_INTERVAL_MS,
        { only: ['firstSync', 'hasSources', 'nodes', 'total'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (isPending) {
            start();
        }

        return stop;
    }, [isPending, start, stop]);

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
