import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Spinner } from '@/components/ui/spinner';
import {
    isSourceSyncActive,
    useSourceSyncPoll,
} from '@/hooks/use-source-sync-poll';

export type FirstSourceSync = {
    name: string;
    status: 'idle' | 'queued' | 'syncing' | 'restarting' | 'ok' | 'failed';
};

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
    const isPending = sync.status === 'idle' || isSourceSyncActive(sync.status);
    const isSuccessful = sync.status === 'ok';
    useSourceSyncPoll(isPending, ['firstSync', 'hasSources']);

    useEffect(() => {
        if (wasPending.current && isSuccessful) {
            router.reload({ only: contentProps });
        }
        wasPending.current = isPending;
    }, [contentProps, isPending, isSuccessful]);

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
